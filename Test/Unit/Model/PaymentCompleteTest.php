<?php
/**
 * @copyright Copyright © Avarda. All rights reserved.
 * @package   Avarda_Checkout3
 */

declare(strict_types=1);

namespace Avarda\Checkout3\Test\Unit\Model;

use Avarda\Checkout3\Api\AvardaOrderRepositoryInterface;
use Avarda\Checkout3\Api\OrphanPurchaseResolverInterface;
use Avarda\Checkout3\Exception\PurchaseUnverifiedException;
use Avarda\Checkout3\Helper\PaymentData;
use Avarda\Checkout3\Helper\PaymentMethod;
use Avarda\Checkout3\Helper\PurchaseState;
use Avarda\Checkout3\Model\AvardaOrder;
use Avarda\Checkout3\Model\PaymentComplete;
use Avarda\Checkout3\Model\QuotePaymentManagement;
use Exception;
use Magento\Framework\Exception\PaymentException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Payment\Gateway\Http\ClientException;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class PaymentCompleteTest extends TestCase
{
    protected QuotePaymentManagement|MockObject $quotePaymentManagementMock;

    protected OrphanPurchaseResolverInterface|MockObject $orphanPurchaseResolverMock;

    protected LockManagerInterface|MockObject $lockManagerMock;

    protected PaymentComplete $paymentComplete;

    protected Order|MockObject $orderMock;

    protected function setUp(): void
    {
        $this->quotePaymentManagementMock = $this->createMock(QuotePaymentManagement::class);
        $this->orphanPurchaseResolverMock = $this->createMock(OrphanPurchaseResolverInterface::class);
        $this->lockManagerMock = $this->createMock(LockManagerInterface::class);
        $this->lockManagerMock->method('isLocked')->willReturn(false);
        $this->lockManagerMock->method('lock')->willReturn(true);

        $payment = $this->getMockBuilder(Payment::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getMethod'])
            ->getMock();
        $payment->method('getMethod')->willReturn(PaymentMethod::$codes[PaymentMethod::CARD]);
        $payment->setAdditionalInformation([
            'purchase_data' => ['purchaseId' => 'purchase-1'],
            PaymentData::STATE => PurchaseState::COMPLETED,
        ]);
        $this->orderMock = $this->createMock(Order::class);
        $this->orderMock->method('getPayment')->willReturn($payment);

        $mapping = $this->createMock(AvardaOrder::class);
        $mapping->method('getOrderId')->willReturn('500');
        $avardaOrderRepository = $this->createMock(AvardaOrderRepositoryInterface::class);
        $avardaOrderRepository->method('getByPurchaseId')->with('purchase-1')->willReturn($mapping);
        $orderRepository = $this->createMock(OrderRepositoryInterface::class);
        $orderRepository->method('get')->with('500')->willReturn($this->orderMock);

        $this->paymentComplete = new PaymentComplete(
            $this->quotePaymentManagementMock,
            $avardaOrderRepository,
            $orderRepository,
            $this->createMock(LoggerInterface::class),
            $this->lockManagerMock,
            $this->orphanPurchaseResolverMock,
            new PaymentData(),
            new PurchaseState(),
        );
    }

    public function testFinalizedOrderIsConfirmed(): void
    {
        $this->quotePaymentManagementMock->expects($this->once())->method('finalizeOrder')->with($this->orderMock);
        $this->lockManagerMock->expects($this->once())->method('unlock')->with('purchase-1');

        $this->assertSame('OK', $this->paymentComplete->execute('purchase-1'));
    }

    /**
     * @dataProvider refusalProvider
     */
    #[DataProvider('refusalProvider')]
    public function testOrderThatWasNotFinalizedIsNotConfirmed(Exception $exception): void
    {
        $this->quotePaymentManagementMock->method('finalizeOrder')->willThrowException($exception);
        $this->orphanPurchaseResolverMock->expects($this->never())->method('rebindToNewerPurchase');
        $this->lockManagerMock->expects($this->once())->method('unlock')->with('purchase-1');

        $this->assertSame('', $this->paymentComplete->execute('purchase-1'));
    }

    public static function refusalProvider(): array
    {
        return [
            'purchase that does not cover the order' => [
                new PaymentException(__('Order total does not match the completed Avarda purchase.')),
            ],
            'purchase without a total or currency' => [
                new PurchaseUnverifiedException(__('The total of the Avarda purchase could not be verified.')),
            ],
            'failed status call' => [new ClientException(__('Avarda server error'))],
        ];
    }
}
