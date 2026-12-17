<?php
/**
 * @copyright Copyright © Avarda. All rights reserved.
 * @package   Avarda_Checkout3
 */

declare(strict_types=1);

namespace Avarda\Checkout3\Test\Unit\Model;

use Avarda\Checkout3\Api\Data\PaymentQueueInterface;
use Avarda\Checkout3\Api\Data\PaymentQueueInterfaceFactory;
use Avarda\Checkout3\Api\ItemManagementInterface;
use Avarda\Checkout3\Api\ItemStorageInterface;
use Avarda\Checkout3\Api\OrphanPurchaseResolverInterface;
use Avarda\Checkout3\Api\PaymentQueueRepositoryInterface;
use Avarda\Checkout3\Exception\PurchaseUnverifiedException;
use Avarda\Checkout3\Gateway\Response\PurchaseTotalHandler;
use Avarda\Checkout3\Model\AlternativeApi;
use Avarda\Checkout3\Helper\PaymentData;
use Avarda\Checkout3\Helper\PaymentMethod;
use Avarda\Checkout3\Helper\PurchaseState;
use Avarda\Checkout3\Model\QuoteLock;
use Avarda\Checkout3\Model\QuotePaymentManagement;
use Avarda\Checkout3\Test\Unit\QuoteStub;
use Magento\Framework\DataObject;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\PaymentException;
use Magento\Framework\Message\ManagerInterface;
use Magento\Payment\Gateway\Command\CommandPoolInterface;
use Magento\Payment\Gateway\CommandInterface;
use Magento\Payment\Gateway\Data\PaymentDataObjectFactoryInterface;
use Magento\Payment\Gateway\Data\PaymentDataObjectInterface;
use Magento\Payment\Gateway\Http\ClientException;
use Magento\Payment\Model\InfoInterface;
use Magento\Payment\Model\MethodInterface;
use Magento\Quote\Api\CartManagementInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\AddressFactory;
use Magento\Quote\Model\Quote\Payment;
use Magento\Quote\Model\ResourceModel\Quote as QuoteResource;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Email\Sender\OrderSender;
use Magento\Sales\Model\Order\Status\History;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\ResourceModel\Order\Status\Collection as StatusCollection;
use Magento\Sales\Model\ResourceModel\Order\Status\CollectionFactory;
use Magento\Sales\Model\Spi\OrderResourceInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

class QuotePaymentManagementTest extends TestCase
{
    public const MISMATCH_COMMENT = 'Avarda payment confirmation was refused: the total of purchase purchase-1 (%s)'
        . ' does not match the order total (60.00 EUR).';

    public const OVERPAYMENT_COMMENT = 'Avarda purchase purchase-1 total (%s) is higher than the order total'
        . ' (60.00 EUR). The order was accepted as paid.';

    public const UNVERIFIED_COMMENT = 'Avarda payment confirmation was refused: Avarda did not report the total or'
        . ' currency of purchase purchase-1, so it could not be verified against the order total.';

    protected QuotePaymentManagement $quotePaymentManagement;

    protected PaymentData|MockObject $paymentDataHelperMock;

    protected PurchaseState|MockObject $purchaseStateHelperMock;

    protected CommandPoolInterface|MockObject $commandPoolMock;

    protected PaymentDataObjectFactoryInterface|MockObject $paymentDataObjectFactoryMock;

    protected CartRepositoryInterface|MockObject $quoteRepositoryMock;

    protected PaymentQueueInterfaceFactory|MockObject $paymentQueueFactoryMock;

    protected PaymentQueueRepositoryInterface|MockObject $paymentQueueRepositoryMock;

    protected OrderSender|MockObject $orderSenderMock;

    protected OrderRepositoryInterface|MockObject $orderRepositoryMock;

    protected OrderFactory|MockObject $orderFactoryMock;

    protected CollectionFactory|MockObject $statusCollectionFactoryMock;

    protected LoggerInterface|MockObject $loggerMock;

    protected array $constructorArguments;

    public function setUp(): void
    {
        $this->paymentDataHelperMock = $this->createMock(PaymentData::class);
        $this->purchaseStateHelperMock = $this->createMock(PurchaseState::class);
        $this->commandPoolMock = $this->createMock(CommandPoolInterface::class);
        $this->paymentDataObjectFactoryMock = $this->createMock(PaymentDataObjectFactoryInterface::class);
        $this->quoteRepositoryMock = $this->createMock(CartRepositoryInterface::class);
        $this->paymentQueueFactoryMock = $this->createMock(PaymentQueueInterfaceFactory::class);
        $this->paymentQueueRepositoryMock = $this->createMock(PaymentQueueRepositoryInterface::class);
        $this->orderSenderMock = $this->createMock(OrderSender::class);
        $this->orderRepositoryMock = $this->createMock(OrderRepositoryInterface::class);
        $this->orderFactoryMock = $this->createMock(OrderFactory::class);
        $this->statusCollectionFactoryMock = $this->createMock(CollectionFactory::class);
        $this->loggerMock = $this->createMock(LoggerInterface::class);

        $this->constructorArguments = [
            $this->createMock(ItemManagementInterface::class),
            $this->createMock(ItemStorageInterface::class),
            $this->paymentDataHelperMock,
            $this->purchaseStateHelperMock,
            $this->createMock(AlternativeApi::class),
            $this->commandPoolMock,
            $this->paymentDataObjectFactoryMock,
            $this->quoteRepositoryMock,
            $this->paymentQueueRepositoryMock,
            $this->paymentQueueFactoryMock,
            $this->createMock(CartManagementInterface::class),
            $this->orderSenderMock,
            $this->orderRepositoryMock,
            $this->statusCollectionFactoryMock,
            $this->createMock(OrderResourceInterface::class),
            $this->orderFactoryMock,
            $this->createMock(AddressFactory::class),
            $this->createMock(ManagerInterface::class),
            $this->createMock(QuoteLock::class),
            $this->createMock(OrphanPurchaseResolverInterface::class),
            $this->loggerMock,
        ];
        $this->quotePaymentManagement = new QuotePaymentManagement(...$this->constructorArguments);
    }

    /**
     * @param string[] $methods
     */
    public function createManagementMock(array $methods): QuotePaymentManagement|MockObject
    {
        return $this->getMockBuilder(QuotePaymentManagement::class)
            ->setConstructorArgs($this->constructorArguments)
            ->onlyMethods($methods)
            ->getMock();
    }

    public function createQuote(Payment|MockObject $payment, float $grandTotal): Quote|MockObject
    {
        $quote = $this->getMockBuilder(QuoteStub::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getPayment', 'getGrandTotal'])
            ->getMock();
        $quote->method('getPayment')->willReturn($payment);
        $quote->method('getGrandTotal')->willReturn($grandTotal);

        return $quote;
    }

    public function testFinalizeOrderRejectsNonZeroOrderOnZeroAmountPurchase(): void
    {
        $this->purchaseStateHelperMock->method('isComplete')->willReturn(true);

        $payment = $this->createMock(Order\Payment::class);
        $payment->method('getMethod')->willReturn(PaymentMethod::$codes[PaymentMethod::ZERO_AMOUNT]);

        $order = $this->getMockBuilder(Order::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getPayment', 'getBaseGrandTotal'])
            ->getMock();
        $order->method('getPayment')->willReturn($payment);
        $order->method('getBaseGrandTotal')->willReturn(20.00);
        $this->commandPoolMock->expects($this->never())->method('get');

        $this->expectException(PaymentException::class);
        $this->expectExceptionMessage('Order total does not match the completed zero-amount Avarda purchase.');
        $this->quotePaymentManagement->finalizeOrder($order);
    }

    /**
     * The helpers run for real, so the comparison is exercised against the response Avarda returns.
     */
    public function createFinalizeManagement(): QuotePaymentManagement
    {
        $statusCollection = $this->createMock(StatusCollection::class);
        $statusCollection->method('joinStates')->willReturnSelf();
        $statusCollection->method('addAttributeToFilter')->willReturnSelf();
        $statusCollection->method('getFirstItem')->willReturn(new DataObject(['state' => Order::STATE_PROCESSING]));
        $this->statusCollectionFactoryMock->method('create')->willReturn($statusCollection);

        $arguments = $this->constructorArguments;
        $arguments[2] = new PaymentData();
        $arguments[3] = new PurchaseState();

        return new QuotePaymentManagement(...$arguments);
    }

    public function createOrderPayment(string $method, string $state): Order\Payment|MockObject
    {
        $methodInstance = $this->createMock(MethodInterface::class);
        $methodInstance->method('getConfigData')->with('order_status')->willReturn('processing');

        $payment = $this->getMockBuilder(Order\Payment::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getMethod', 'getMethodInstance', 'addTransaction'])
            ->getMock();
        $payment->method('getMethod')->willReturn($method);
        $payment->method('getMethodInstance')->willReturn($methodInstance);
        $payment->setAdditionalInformation([
            'purchase_data' => ['purchaseId' => 'purchase-1'],
            PaymentData::STATE => $state,
        ]);

        return $payment;
    }

    /**
     * @param History[] $statusHistories
     */
    public function createOrder(
        Order\Payment|MockObject $payment,
        float $grandTotal,
        array $statusHistories = [],
        string $state = Order::STATE_PENDING_PAYMENT,
    ): Order|MockObject {
        $order = $this->getMockBuilder(Order::class)
            ->disableOriginalConstructor()
            ->onlyMethods([
                'getPayment',
                'getId',
                'getIncrementId',
                'getGrandTotal',
                'getBaseGrandTotal',
                'getTotalDue',
                'getBaseTotalDue',
                'getOrderCurrencyCode',
                'getState',
                'setState',
                'setStatus',
                'getStatusHistories',
                'addCommentToStatusHistory',
            ])
            ->getMock();
        $order->method('getPayment')->willReturn($payment);
        $order->method('getId')->willReturn(500);
        $order->method('getIncrementId')->willReturn('000000500');
        $order->method('getGrandTotal')->willReturn($grandTotal);
        $order->method('getBaseGrandTotal')->willReturn($grandTotal);
        $order->method('getTotalDue')->willReturn($grandTotal);
        $order->method('getBaseTotalDue')->willReturn($grandTotal);
        $order->method('getOrderCurrencyCode')->willReturn('EUR');
        $order->method('getState')->willReturn($state);
        $order->method('getStatusHistories')->willReturn($statusHistories);

        return $order;
    }

    public function createCompletedCardOrder(
        float $grandTotal,
        array $statusHistories = [],
        string $state = Order::STATE_PENDING_PAYMENT,
    ): Order|MockObject {
        return $this->createOrder(
            $this->createOrderPayment(PaymentMethod::$codes[PaymentMethod::CARD], PurchaseState::COMPLETED),
            $grandTotal,
            $statusHistories,
            $state
        );
    }

    /**
     * Stores the total the way the purchase status command does for the response Avarda returns.
     */
    public function preparePurchaseStatus(array $response): void
    {
        $this->paymentDataObjectFactoryMock->method('create')->willReturnCallback(
            fn (InfoInterface $payment) => $this->createConfiguredMock(
                PaymentDataObjectInterface::class,
                ['getPayment' => $payment]
            )
        );

        $command = $this->createMock(CommandInterface::class);
        $command->method('execute')->willReturnCallback(function (array $subject) use ($response) {
            (new PurchaseTotalHandler())->handle($subject, $response);
        });
        $this->commandPoolMock->expects($this->once())
            ->method('get')
            ->with('avarda_get_purchase_status')
            ->willReturn($command);
    }

    public function expectOrderIsAccepted(Order|MockObject $order): void
    {
        $paymentQueue = $this->createMock(PaymentQueueInterface::class);
        $paymentQueue->expects($this->once())->method('setIsProcessed')->with(1);
        $this->paymentQueueRepositoryMock->method('get')->with('purchase-1')->willReturn($paymentQueue);
        $this->orderFactoryMock->method('create')->willReturn($this->createMock(Order::class));

        $order->expects($this->once())->method('setState')->with(Order::STATE_PROCESSING);
        $order->expects($this->once())->method('addCommentToStatusHistory')->with('Payment has been accepted.');
        $this->orderRepositoryMock->expects($this->once())->method('save')->with($order);
        $this->orderSenderMock->expects($this->once())->method('send')->with($order);
        $this->loggerMock->expects($this->never())->method('critical');
    }

    public function expectOrderIsNotAccepted(Order|MockObject $order): void
    {
        $order->expects($this->never())->method('setState');
        $order->expects($this->never())->method('setStatus');
        $this->paymentQueueRepositoryMock->expects($this->never())->method('get');
        $this->paymentQueueRepositoryMock->expects($this->never())->method('save');
        $this->orderSenderMock->expects($this->never())->method('send');
    }

    public function expectRefusalIsRecordedOnce(Order|MockObject $order, string $comment): void
    {
        $order->expects($this->once())->method('addCommentToStatusHistory')->with($comment);
        $this->orderRepositoryMock->expects($this->once())->method('save')->with($order);
        $this->loggerMock->expects($this->once())->method('critical')->with('Avarda order 000000500: ' . $comment);
    }

    public function expectNothingIsRecorded(Order|MockObject $order): void
    {
        $order->expects($this->never())->method('addCommentToStatusHistory');
        $this->orderRepositoryMock->expects($this->never())->method('save');
        $this->loggerMock->expects($this->never())->method('critical');
    }

    /**
     * @dataProvider coveredOrderProvider
     */
    #[DataProvider('coveredOrderProvider')]
    public function testFinalizeOrderAcceptsPurchaseThatCoversTheOrder(float $purchaseTotal, float $grandTotal): void
    {
        $order = $this->createCompletedCardOrder($grandTotal);
        $this->preparePurchaseStatus([
            'totalPrice' => $purchaseTotal,
            'checkoutSite' => ['currencyCode' => 'EUR'],
        ]);
        $this->expectOrderIsAccepted($order);

        $this->createFinalizeManagement()->finalizeOrder($order);

        $payment = $order->getPayment();
        $this->assertSame($grandTotal, $payment->getAmountAuthorized());
        $this->assertNull($payment->getAdditionalInformation(PaymentData::PURCHASE_TOTAL));
        $this->assertNull($payment->getAdditionalInformation(PaymentData::PURCHASE_CURRENCY));
    }

    public static function coveredOrderProvider(): array
    {
        return [
            'same amount' => [60.00, 60.00],
            'stored order total rounds to the same cent' => [23.97, 23.9650],
            'stored order total rounds to the cent above the purchase' => [23.96, 23.9650],
            'stored order total rounds to the cent below the purchase' => [23.97, 23.9649],
        ];
    }

    public function testFinalizeOrderAcceptsZeroAmountPurchaseOfZeroOrder(): void
    {
        $payment = $this->createOrderPayment(
            PaymentMethod::$codes[PaymentMethod::ZERO_AMOUNT],
            PurchaseState::COMPLETED
        );
        $order = $this->createOrder($payment, 0.0);
        $this->preparePurchaseStatus(['totalPrice' => 0, 'checkoutSite' => ['currencyCode' => 'EUR']]);
        $this->expectOrderIsAccepted($order);

        $this->createFinalizeManagement()->finalizeOrder($order);
    }

    /**
     * @dataProvider uncoveredOrderProvider
     */
    #[DataProvider('uncoveredOrderProvider')]
    public function testFinalizeOrderRefusesPurchaseThatDoesNotCoverTheOrder(array $response, string $purchase): void
    {
        $order = $this->createCompletedCardOrder(60.00);
        $this->preparePurchaseStatus($response);
        $this->expectOrderIsNotAccepted($order);
        $this->expectRefusalIsRecordedOnce($order, sprintf(self::MISMATCH_COMMENT, $purchase));

        $this->expectException(PaymentException::class);
        $this->expectExceptionMessage('Order total does not match the completed Avarda purchase.');
        $this->createFinalizeManagement()->finalizeOrder($order);
    }

    public static function uncoveredOrderProvider(): array
    {
        return [
            'purchase completed for a smaller amount' => [
                ['totalPrice' => 10.00, 'checkoutSite' => ['currencyCode' => 'EUR']],
                '10.00 EUR',
            ],
            'purchase two cents smaller' => [
                ['totalPrice' => 59.98, 'checkoutSite' => ['currencyCode' => 'EUR']],
                '59.98 EUR',
            ],
            'purchase in another currency' => [
                ['totalPrice' => 60.00, 'checkoutSite' => ['currencyCode' => 'SEK']],
                '60.00 SEK',
            ],
            'larger purchase in another currency' => [
                ['totalPrice' => 99.00, 'checkoutSite' => ['currencyCode' => 'SEK']],
                '99.00 SEK',
            ],
        ];
    }

    /**
     * @dataProvider overpaidOrderProvider
     */
    #[DataProvider('overpaidOrderProvider')]
    public function testFinalizeOrderAcceptsOverpaidPurchaseWithComment(float $purchaseTotal, string $purchase): void
    {
        $order = $this->createCompletedCardOrder(60.00);
        $this->preparePurchaseStatus([
            'totalPrice' => $purchaseTotal,
            'checkoutSite' => ['currencyCode' => 'EUR'],
        ]);
        $comment = sprintf(self::OVERPAYMENT_COMMENT, $purchase);

        $paymentQueue = $this->createMock(PaymentQueueInterface::class);
        $paymentQueue->expects($this->once())->method('setIsProcessed')->with(1);
        $this->paymentQueueRepositoryMock->method('get')->with('purchase-1')->willReturn($paymentQueue);
        $this->orderFactoryMock->method('create')->willReturn($this->createMock(Order::class));
        $order->expects($this->once())->method('setState')->with(Order::STATE_PROCESSING);
        $comments = [];
        $order->expects($this->exactly(2))->method('addCommentToStatusHistory')->willReturnCallback(
            function ($historyComment) use (&$comments, $order) {
                $comments[] = (string)$historyComment;

                return $order;
            }
        );
        $this->orderRepositoryMock->expects($this->once())->method('save')->with($order);
        $this->orderSenderMock->expects($this->once())->method('send')->with($order);
        $this->loggerMock->expects($this->never())->method('critical');
        $this->loggerMock->expects($this->once())->method('warning')->with('Avarda order 000000500: ' . $comment);

        $this->createFinalizeManagement()->finalizeOrder($order);

        $this->assertSame(['Payment has been accepted.', $comment], $comments);
        $this->assertSame(60.00, $order->getPayment()->getAmountAuthorized());
        $this->assertNull($order->getPayment()->getAdditionalInformation(PaymentData::PURCHASE_TOTAL));
    }

    public static function overpaidOrderProvider(): array
    {
        return [
            'purchase two cents larger' => [60.02, '60.02 EUR'],
            'purchase completed for a larger amount' => [75.50, '75.50 EUR'],
        ];
    }

    public function testOverpaymentIsNotRecordedOnOrderThatIsNoLongerPending(): void
    {
        $order = $this->createCompletedCardOrder(60.00, [], Order::STATE_PROCESSING);
        $this->preparePurchaseStatus(['totalPrice' => 75.50, 'checkoutSite' => ['currencyCode' => 'EUR']]);
        $this->paymentQueueRepositoryMock->method('get')
            ->willReturn($this->createMock(PaymentQueueInterface::class));
        $this->orderFactoryMock->method('create')->willReturn($this->createMock(Order::class));
        $order->expects($this->never())->method('setState');
        $order->expects($this->never())->method('addCommentToStatusHistory');
        $this->loggerMock->expects($this->never())->method('warning');
        $this->loggerMock->expects($this->never())->method('critical');

        $this->createFinalizeManagement()->finalizeOrder($order);
    }

    /**
     * @dataProvider unverifiedPurchaseProvider
     */
    #[DataProvider('unverifiedPurchaseProvider')]
    public function testFinalizeOrderKeepsOrderWhosePurchaseCannotBeVerified(array $response): void
    {
        $order = $this->createCompletedCardOrder(60.00);
        $this->preparePurchaseStatus($response);
        $this->expectOrderIsNotAccepted($order);
        $this->expectRefusalIsRecordedOnce($order, self::UNVERIFIED_COMMENT);

        try {
            $this->createFinalizeManagement()->finalizeOrder($order);
            $this->fail('The order was accepted');
        } catch (PurchaseUnverifiedException $e) {
            $this->assertNotInstanceOf(PaymentException::class, $e);
            $this->assertSame('The total of the Avarda purchase could not be verified.', $e->getMessage());
        }
    }

    public static function unverifiedPurchaseProvider(): array
    {
        return [
            'purchase without a total' => [['checkoutSite' => ['currencyCode' => 'EUR']]],
            'purchase with an empty total' => [['totalPrice' => null, 'checkoutSite' => ['currencyCode' => 'EUR']]],
            'purchase without a currency' => [['totalPrice' => 60.00]],
            'purchase with an empty currency' => [['totalPrice' => 60.00, 'checkoutSite' => ['currencyCode' => '']]],
            'purchase without a total and a currency' => [[]],
        ];
    }

    /**
     * @dataProvider recordedRefusalProvider
     */
    #[DataProvider('recordedRefusalProvider')]
    public function testRefusalIsNotRecordedAgain(array $response, string $comment, string $exception): void
    {
        $history = $this->createMock(History::class);
        $history->method('getComment')->willReturn($comment);
        $order = $this->createCompletedCardOrder(60.00, [$history]);
        $this->preparePurchaseStatus($response);
        $this->expectOrderIsNotAccepted($order);
        $this->expectNothingIsRecorded($order);

        $this->expectException($exception);
        $this->createFinalizeManagement()->finalizeOrder($order);
    }

    public static function recordedRefusalProvider(): array
    {
        return [
            'purchase that does not cover the order' => [
                ['totalPrice' => 10.00, 'checkoutSite' => ['currencyCode' => 'EUR']],
                sprintf(self::MISMATCH_COMMENT, '10.00 EUR'),
                PaymentException::class,
            ],
            'purchase that cannot be verified' => [
                ['checkoutSite' => ['currencyCode' => 'EUR']],
                self::UNVERIFIED_COMMENT,
                PurchaseUnverifiedException::class,
            ],
        ];
    }

    /**
     * @dataProvider recordedRefusalProvider
     */
    #[DataProvider('recordedRefusalProvider')]
    public function testRefusalIsNotRecordedOnOrderThatIsNoLongerPending(
        array $response,
        string $comment,
        string $exception,
    ): void {
        $order = $this->createCompletedCardOrder(60.00, [], Order::STATE_PROCESSING);
        $this->preparePurchaseStatus($response);
        $this->expectOrderIsNotAccepted($order);
        $this->expectNothingIsRecorded($order);

        $this->expectException($exception);
        $this->createFinalizeManagement()->finalizeOrder($order);
    }

    public function testFailedPurchaseStatusCallIsNotHandledAsRefusal(): void
    {
        $order = $this->createCompletedCardOrder(60.00);
        $this->expectOrderIsNotAccepted($order);
        $this->expectNothingIsRecorded($order);

        $command = $this->createMock(CommandInterface::class);
        $command->method('execute')->willThrowException(new ClientException(__('Avarda server error')));
        $this->commandPoolMock->method('get')->with('avarda_get_purchase_status')->willReturn($command);

        $this->expectException(ClientException::class);
        $this->createFinalizeManagement()->finalizeOrder($order);
    }

    public function testFinalizeOrderDoesNotQueryThePurchaseBeforeItIsCompleted(): void
    {
        $payment = $this->createOrderPayment(
            PaymentMethod::$codes[PaymentMethod::CARD],
            PurchaseState::WAITING_FOR_BANK_ID
        );
        $order = $this->createOrder($payment, 60.00);
        $this->expectOrderIsNotAccepted($order);
        $this->expectNothingIsRecorded($order);
        $this->commandPoolMock->expects($this->never())->method('get');

        $this->expectException(PaymentException::class);
        $this->expectExceptionMessage('Payment status is not Completed');
        $this->createFinalizeManagement()->finalizeOrder($order);
    }

    public function testUpdateItemsRecordsSyncedTotal(): void
    {
        $payment = $this->createMock(Payment::class);
        $payment->expects($this->once())
            ->method('setAdditionalInformation')
            ->with(PaymentData::SYNCED_TOTAL, 23.95);

        $quote = $this->createQuote($payment, 23.95);

        $this->paymentDataObjectFactoryMock->method('create')
            ->with($payment)
            ->willReturn($this->createMock(PaymentDataObjectInterface::class));

        $command = $this->createMock(CommandInterface::class);
        $command->expects($this->once())->method('execute');
        $this->commandPoolMock->method('get')
            ->with('avarda_update_items')
            ->willReturn($command);

        $this->quotePaymentManagement->updateItems($quote);
    }

    public function testUpdateDeliveryAddressDoesNotRecordSyncedTotal(): void
    {
        $payment = $this->createMock(Payment::class);
        $payment->expects($this->never())->method('setAdditionalInformation');

        $quote = $this->createQuote($payment, 23.95);

        $this->paymentDataObjectFactoryMock->method('create')
            ->willReturn($this->createMock(PaymentDataObjectInterface::class));

        $command = $this->createMock(CommandInterface::class);
        $this->commandPoolMock->method('get')
            ->with('update_delivery_address')
            ->willReturn($command);

        $this->quotePaymentManagement->updateDeliveryAddress($quote);
    }

    public function testUpdatePurchaseStatusDoesNotRecordSyncedTotal(): void
    {
        $this->paymentDataHelperMock->method('isAvardaPayment')->willReturn(true);

        $payment = $this->createMock(Payment::class);
        $payment->expects($this->never())->method('setAdditionalInformation');

        $quote = $this->createQuote($payment, 23.95);

        $this->paymentDataObjectFactoryMock->method('create')
            ->with($payment)
            ->willReturn($this->createMock(PaymentDataObjectInterface::class));

        $command = $this->createMock(CommandInterface::class);
        $command->expects($this->once())->method('execute');
        $this->commandPoolMock->method('get')
            ->with('avarda_get_purchase_status')
            ->willReturn($command);

        $this->quotePaymentManagement->updatePurchaseStatus($quote);
    }

    public function testUpdatePurchaseStatusRejectsQuoteWithoutAvardaPayment(): void
    {
        $this->paymentDataHelperMock->method('isAvardaPayment')->willReturn(false);
        $this->commandPoolMock->expects($this->never())->method('get');

        $this->expectException(PaymentException::class);
        $this->quotePaymentManagement->updatePurchaseStatus(
            $this->createQuote($this->createMock(Payment::class), 23.95)
        );
    }

    public function createPurchaseQuote(Payment|MockObject $payment): Quote|MockObject
    {
        $quote = $this->getMockBuilder(QuoteStub::class)
            ->disableOriginalConstructor()
            ->onlyMethods([
                'getPayment',
                'getGrandTotal',
                'getId',
                'getStoreId',
                'getIsActive',
                'collectTotals',
                'reserveOrderId',
                'dataHasChangedFor',
                'getReservedOrderId',
                'getResource',
                'setBillingAddress',
                'save',
            ])
            ->getMock();
        $quote->method('getPayment')->willReturn($payment);
        $quote->method('getGrandTotal')->willReturn(23.95);
        $quote->method('getId')->willReturn(11);
        $quote->method('getStoreId')->willReturn(3);
        $quote->method('getIsActive')->willReturn(true);
        $quote->method('getReservedOrderId')->willReturn('000000123');
        $this->quoteRepositoryMock->method('get')->with(11)->willReturn($quote);

        return $quote;
    }

    public function prepareExistingPurchase(string $state): Quote|MockObject
    {
        $quote = $this->createPurchaseQuote($this->createMock(Payment::class));
        $this->paymentDataHelperMock->method('getPurchaseData')->willReturn([
            'purchaseId' => 'purchase-1',
            'jwt' => 'jwt-1',
            'storeId' => 3,
            'useAltApi' => false,
        ]);
        $this->paymentDataHelperMock->method('isAvardaPayment')->willReturn(true);
        $this->paymentDataHelperMock->method('getState')->willReturn($state);
        $this->commandPoolMock->method('get')->willReturn($this->createMock(CommandInterface::class));

        return $quote;
    }

    public function prepareInitialization(Payment|MockObject $payment): void
    {
        $this->paymentDataHelperMock->method('getPurchaseData')->willReturn([
            'purchaseId' => 'purchase-2',
            'jwt' => 'jwt-2',
            'expiredUtc' => '2026-11-23T12:00:00Z',
        ]);
        $this->paymentDataObjectFactoryMock->method('create')
            ->with($payment)
            ->willReturn($this->createMock(PaymentDataObjectInterface::class));
        $this->paymentQueueFactoryMock->method('create')
            ->willReturn($this->createMock(PaymentQueueInterface::class));
    }

    public function testCompletedAndDeadPurchasesAreRenewed(): void
    {
        $this->purchaseStateHelperMock->method('isComplete')
            ->willReturnCallback(fn (string $state) => $state === PurchaseState::COMPLETED);
        $this->purchaseStateHelperMock->method('isDead')
            ->willReturnCallback(fn (string $state) => $state === PurchaseState::TIMED_OUT);
        $quote = $this->createPurchaseQuote($this->createMock(Payment::class));

        $this->assertTrue($this->quotePaymentManagement->isRenewRequired($quote, [], PurchaseState::COMPLETED));
        $this->assertTrue($this->quotePaymentManagement->isRenewRequired($quote, [], PurchaseState::TIMED_OUT));
        $this->assertFalse($this->quotePaymentManagement->isRenewRequired($quote, [], PurchaseState::PERSONAL_INFO));
    }

    public function testPurchaseInCheckoutIsKept(): void
    {
        $this->prepareExistingPurchase(PurchaseState::PERSONAL_INFO);

        $purchaseData = $this->quotePaymentManagement->getPurchaseData(11);

        $this->assertSame('purchase-1', $purchaseData['purchaseId']);
    }

    public function testPurchaseIsRenewedWhenRenewIsRequired(): void
    {
        $quote = $this->prepareExistingPurchase(PurchaseState::PERSONAL_INFO);
        $management = $this->createManagementMock(['isRenewRequired', 'doInitializePurchase']);
        $management->expects($this->once())
            ->method('isRenewRequired')
            ->with($quote, $this->arrayHasKey('purchaseId'), PurchaseState::PERSONAL_INFO)
            ->willReturn(true);
        $management->expects($this->once())
            ->method('doInitializePurchase')
            ->with($quote)
            ->willReturn(['purchaseId' => 'purchase-2']);

        $this->assertSame(['purchaseId' => 'purchase-2'], $management->getPurchaseData(11));
    }

    public function testInitializedPurchaseSavesOnlyThePaymentAndTheReservedOrderId(): void
    {
        $payment = $this->createMock(Payment::class);
        $payment->expects($this->once())->method('save');
        $quote = $this->createPurchaseQuote($payment);
        $quote->method('dataHasChangedFor')->with('reserved_order_id')->willReturn(true);
        $quote->expects($this->never())->method('save');
        $this->prepareInitialization($payment);
        $this->commandPoolMock->method('get')
            ->with('avarda_initialize_payment')
            ->willReturn($this->createMock(CommandInterface::class));

        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects($this->once())
            ->method('update')
            ->with('quote', ['reserved_order_id' => '000000123'], ['entity_id = ?' => 11]);
        $resource = $this->createMock(QuoteResource::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getMainTable')->willReturn('quote');
        $resource->method('getIdFieldName')->willReturn('entity_id');
        $quote->method('getResource')->willReturn($resource);

        $purchaseData = $this->quotePaymentManagement->initializePurchase($quote);

        $this->assertSame('purchase-2', $purchaseData['purchaseId']);
        $this->assertSame(3, $purchaseData['storeId']);
    }

    public function testUnchangedReservedOrderIdIsNotWritten(): void
    {
        $payment = $this->createMock(Payment::class);
        $payment->expects($this->once())->method('save');
        $quote = $this->createPurchaseQuote($payment);
        $quote->method('dataHasChangedFor')->willReturn(false);
        $quote->expects($this->never())->method('getResource');

        $this->quotePaymentManagement->savePurchase($quote);
    }

    public function testFailedInitializationIsRetriedWithClearedAddressAndSavesTheQuote(): void
    {
        $payment = $this->createMock(Payment::class);
        $payment->expects($this->never())->method('save');
        $quote = $this->createPurchaseQuote($payment);
        $quote->expects($this->once())->method('save');
        $this->prepareInitialization($payment);
        $failure = new RuntimeException('Invalid address');
        $failingCommand = $this->createMock(CommandInterface::class);
        $failingCommand->method('execute')->willThrowException($failure);
        $this->commandPoolMock->method('get')->willReturn($failingCommand);

        $management = $this->createManagementMock(['initializeWithClearedAddress']);
        $management->expects($this->once())->method('initializeWithClearedAddress')->with($quote, $failure);

        $this->assertSame('purchase-2', $management->initializePurchase($quote)['purchaseId']);
    }

    public function testPluggedInitializationFailureKeepsTheAddress(): void
    {
        $quote = $this->createPurchaseQuote($this->createMock(Payment::class));
        $quote->expects($this->never())->method('setBillingAddress');
        $quote->expects($this->never())->method('save');
        $failingCommand = $this->createMock(CommandInterface::class);
        $failingCommand->method('execute')->willThrowException(new RuntimeException('Invalid address'));
        $this->commandPoolMock->method('get')->willReturn($failingCommand);

        $management = $this->createManagementMock(['initializeWithClearedAddress']);
        $management->method('initializeWithClearedAddress')
            ->willThrowException(new LocalizedException(__('Please check your address.')));

        $this->expectException(LocalizedException::class);
        $management->initializePurchase($quote);
    }
}
