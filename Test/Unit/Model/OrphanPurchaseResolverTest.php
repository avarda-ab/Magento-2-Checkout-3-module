<?php
/**
 * @copyright Copyright © Avarda. All rights reserved.
 * @package   Avarda_Checkout3
 */

declare(strict_types=1);

namespace Avarda\Checkout3\Test\Unit\Model;

use Avarda\Checkout3\Api\AvardaOrderRepositoryInterface;
use Avarda\Checkout3\Api\Data\PaymentQueueInterface;
use Avarda\Checkout3\Api\OrphanPurchaseResolverInterface;
use Avarda\Checkout3\Api\PaymentQueueRepositoryInterface;
use Avarda\Checkout3\Gateway\Response\PurchaseTotalHandler;
use Avarda\Checkout3\Helper\PaymentData;
use Avarda\Checkout3\Helper\PurchaseState;
use Avarda\Checkout3\Model\AvardaOrder;
use Avarda\Checkout3\Model\OrphanPurchaseResolver;
use Avarda\Checkout3\Model\ResourceModel\PaymentQueue\CollectionFactory as PaymentQueueCollectionFactory;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Payment\Gateway\Command\CommandPoolInterface;
use Magento\Payment\Gateway\CommandInterface;
use Magento\Payment\Gateway\Data\PaymentDataObjectFactoryInterface;
use Magento\Payment\Gateway\Data\PaymentDataObjectInterface;
use Magento\Payment\Model\InfoInterface;
use Magento\Sales\Api\OrderPaymentRepositoryInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class OrphanPurchaseResolverTest extends TestCase
{
    protected AvardaOrderRepositoryInterface|MockObject $avardaOrderRepositoryMock;
    protected OrderPaymentRepositoryInterface|MockObject $orderPaymentRepositoryMock;
    protected CommandPoolInterface|MockObject $commandPoolMock;
    protected PaymentDataObjectFactoryInterface|MockObject $paymentDataObjectFactoryMock;
    protected LockManagerInterface|MockObject $lockManagerMock;
    protected LoggerInterface|MockObject $loggerMock;
    protected OrphanPurchaseResolver $resolver;

    public function setUp(): void
    {
        $this->avardaOrderRepositoryMock = $this->createMock(AvardaOrderRepositoryInterface::class);
        $this->orderPaymentRepositoryMock = $this->createMock(OrderPaymentRepositoryInterface::class);
        $this->commandPoolMock = $this->createMock(CommandPoolInterface::class);
        $this->paymentDataObjectFactoryMock = $this->createMock(PaymentDataObjectFactoryInterface::class);
        $this->lockManagerMock = $this->createMock(LockManagerInterface::class);
        $this->loggerMock = $this->createMock(LoggerInterface::class);

        $this->lockManagerMock->method('lock')->willReturn(true);
        $this->avardaOrderRepositoryMock->method('getByPurchaseId')->willReturn($this->createMock(AvardaOrder::class));
        $this->avardaOrderRepositoryMock->method('getByOrderId')->willReturn($this->createMock(AvardaOrder::class));
        $this->paymentDataObjectFactoryMock->method('create')->willReturnCallback(
            fn (InfoInterface $payment) => $this->createConfiguredMock(
                PaymentDataObjectInterface::class,
                ['getPayment' => $payment]
            )
        );

        $this->resolver = new OrphanPurchaseResolver(
            $this->createMock(PaymentQueueRepositoryInterface::class),
            $this->createMock(PaymentQueueCollectionFactory::class),
            $this->avardaOrderRepositoryMock,
            $this->createMock(OrderRepositoryInterface::class),
            $this->orderPaymentRepositoryMock,
            $this->createMock(SearchCriteriaBuilder::class),
            new PaymentData(),
            new PurchaseState(),
            $this->commandPoolMock,
            $this->paymentDataObjectFactoryMock,
            $this->lockManagerMock,
            $this->loggerMock,
        );
    }

    public function createPendingOrder(): Order|MockObject
    {
        $payment = $this->getMockBuilder(Order\Payment::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getMethod'])
            ->getMock();
        $payment->method('getMethod')->willReturn('avarda_checkout3_checkout');
        $payment->setAdditionalInformation(['purchase_data' => ['purchaseId' => 'purchase-1']]);

        $order = $this->getMockBuilder(Order::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getPayment', 'getEntityId', 'getIncrementId', 'getGrandTotal', 'getOrderCurrencyCode'])
            ->getMock();
        $order->method('getPayment')->willReturn($payment);
        $order->method('getEntityId')->willReturn(500);
        $order->method('getIncrementId')->willReturn('000000500');
        $order->method('getGrandTotal')->willReturn(60.00);
        $order->method('getOrderCurrencyCode')->willReturn('EUR');

        return $order;
    }

    public function prepareCompletedPurchase(float $total, string $currency): void
    {
        $command = $this->createMock(CommandInterface::class);
        $command->method('execute')->willReturnCallback(function (array $subject) use ($total, $currency) {
            $subject['payment']->getPayment()->setAdditionalInformation(PaymentData::STATE, PurchaseState::COMPLETED);
            (new PurchaseTotalHandler())->handle(
                $subject,
                ['totalPrice' => $total, 'checkoutSite' => ['currencyCode' => $currency]]
            );
        });
        $this->commandPoolMock->method('get')->with('avarda_get_purchase_status')->willReturn($command);
    }

    public function createNewerPurchase(): PaymentQueueInterface|MockObject
    {
        return $this->createConfiguredMock(PaymentQueueInterface::class, [
            'getPurchaseId' => 'purchase-2',
            'getJwt' => 'jwt-2',
            'getExpires' => time() + 3600,
        ]);
    }

    /**
     * @dataProvider matchingPurchaseProvider
     */
    #[DataProvider('matchingPurchaseProvider')]
    public function testOrderIsReboundToPurchaseWithMatchingTotal(float $total): void
    {
        $order = $this->createPendingOrder();
        $this->prepareCompletedPurchase($total, 'EUR');
        $this->orderPaymentRepositoryMock->expects($this->once())->method('save')->with($order->getPayment());
        $this->avardaOrderRepositoryMock->expects($this->once())->method('save')->with('purchase-2', '500');
        $this->loggerMock->expects($this->never())->method('error');

        $this->assertSame(
            OrphanPurchaseResolverInterface::RESULT_REBOUND,
            $this->resolver->tryPurchase($order, $this->createNewerPurchase())
        );
        $this->assertSame('purchase-2', $order->getPayment()->getAdditionalInformation('purchase_data')['purchaseId']);
        $this->assertNull($order->getPayment()->getAdditionalInformation(PaymentData::PURCHASE_TOTAL));
    }

    public static function matchingPurchaseProvider(): array
    {
        return [
            'exact total' => [60.00],
            'one cent above' => [60.01],
            'one cent below' => [59.99],
        ];
    }

    /**
     * @dataProvider uncoveredPurchaseProvider
     */
    #[DataProvider('uncoveredPurchaseProvider')]
    public function testOrderIsNotReboundToPurchaseThatDoesNotCoverIt(float $total, string $currency): void
    {
        $order = $this->createPendingOrder();
        $this->prepareCompletedPurchase($total, $currency);
        $this->orderPaymentRepositoryMock->expects($this->never())->method('save');
        $this->avardaOrderRepositoryMock->expects($this->never())->method('save');
        $this->loggerMock->expects($this->once())->method('error');

        $this->assertSame(
            OrphanPurchaseResolverInterface::RESULT_NEWER_PENDING,
            $this->resolver->tryPurchase($order, $this->createNewerPurchase())
        );
        $this->assertSame('purchase-1', $order->getPayment()->getAdditionalInformation('purchase_data')['purchaseId']);
    }

    public static function uncoveredPurchaseProvider(): array
    {
        return [
            'purchase completed for a smaller amount' => [10.00, 'EUR'],
            'overpaid newer purchase' => [75.50, 'EUR'],
            'two cents above' => [60.02, 'EUR'],
            'larger purchase in another currency' => [99.00, 'SEK'],
        ];
    }
}
