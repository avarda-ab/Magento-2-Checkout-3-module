<?php
/**
 * @copyright Copyright © Avarda. All rights reserved.
 * @package   Avarda_Checkout3
 */

declare(strict_types=1);

namespace Avarda\Checkout3\Test\Unit\Plugin\Magento\Quote\Api;

use Avarda\Checkout3\Api\AvardaOrderRepositoryInterface;
use Avarda\Checkout3\Api\Data\PaymentDetailsInterface;
use Avarda\Checkout3\Api\PaymentQueueRepositoryInterface;
use Avarda\Checkout3\Api\QuotePaymentManagementInterface;
use Avarda\Checkout3\Helper\PaymentData;
use Avarda\Checkout3\Helper\PaymentMethod;
use Avarda\Checkout3\Helper\PurchaseState;
use Avarda\Checkout3\Model\AvardaOrder;
use Avarda\Checkout3\Model\OrderPlacementState;
use Avarda\Checkout3\Model\Ui\ConfigProviderBase;
use Avarda\Checkout3\Plugin\Checkout\PlaceOrderPlugin;
use Avarda\Checkout3\Plugin\Magento\Quote\Api\CartManagementPlugin;
use Avarda\Checkout3\Test\Unit\QuoteStub;
use Magento\Checkout\Api\PaymentInformationManagementInterface;
use Magento\Framework\Api\SearchCriteria;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Exception\PaymentException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Quote\Api\CartManagementInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\Data\PaymentInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Quote\Model\Quote\AddressFactory;
use Magento\Quote\Model\Quote\Payment;
use Magento\Sales\Api\Data\OrderSearchResultInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class CartManagementPluginTest extends TestCase
{
    protected OrderPlacementState $orderPlacementState;
    protected CartRepositoryInterface|MockObject $cartRepositoryMock;
    protected AvardaOrderRepositoryInterface|MockObject $avardaOrderRepositoryMock;
    protected QuotePaymentManagementInterface|MockObject $quotePaymentManagementMock;
    protected PaymentData|MockObject $paymentDataHelperMock;
    protected LockManagerInterface|MockObject $lockManagerMock;
    protected OrderRepositoryInterface|MockObject $orderRepositoryMock;
    protected SearchCriteriaBuilder|MockObject $searchCriteriaBuilderMock;
    protected AddressFactory|MockObject $addressFactoryMock;
    protected array $constructorArguments;
    protected CartManagementPlugin $plugin;

    public function setUp(): void
    {
        $this->orderPlacementState = new OrderPlacementState();
        $this->cartRepositoryMock = $this->createMock(CartRepositoryInterface::class);
        $this->avardaOrderRepositoryMock = $this->createMock(AvardaOrderRepositoryInterface::class);
        $this->quotePaymentManagementMock = $this->createMock(QuotePaymentManagementInterface::class);
        $this->paymentDataHelperMock = $this->getMockBuilder(PaymentData::class)
            ->onlyMethods(['getState', 'getPurchaseTotal', 'forgetPurchaseTotal'])
            ->getMock();
        $this->lockManagerMock = $this->createMock(LockManagerInterface::class);
        $this->orderRepositoryMock = $this->createMock(OrderRepositoryInterface::class);
        $this->searchCriteriaBuilderMock = $this->createMock(SearchCriteriaBuilder::class);
        $this->searchCriteriaBuilderMock->method('addFilter')->willReturnSelf();
        $this->searchCriteriaBuilderMock->method('create')->willReturn($this->createMock(SearchCriteria::class));
        $searchResult = $this->createMock(OrderSearchResultInterface::class);
        $searchResult->method('getItems')->willReturn([]);
        $this->orderRepositoryMock->method('getList')->willReturn($searchResult);
        $this->addressFactoryMock = $this->createMock(AddressFactory::class);
        $this->addressFactoryMock->method('create')->willReturnCallback(fn () => $this->createMock(Address::class));

        $this->constructorArguments = [
            $this->avardaOrderRepositoryMock,
            $this->paymentDataHelperMock,
            $this->addressFactoryMock,
            $this->quotePaymentManagementMock,
            $this->createMock(PurchaseState::class),
            $this->createMock(PaymentQueueRepositoryInterface::class),
            $this->orderPlacementState,
            $this->createMock(LoggerInterface::class),
            $this->lockManagerMock,
            $this->orderRepositoryMock,
            $this->searchCriteriaBuilderMock,
        ];

        $this->plugin = new CartManagementPlugin(
            $this->cartRepositoryMock,
            $this->avardaOrderRepositoryMock,
            $this->createMock(AddressFactory::class),
            $this->quotePaymentManagementMock,
            $this->paymentDataHelperMock,
            $this->createMock(PurchaseState::class),
            $this->createMock(PaymentQueueRepositoryInterface::class),
            $this->orderPlacementState,
            $this->createMock(LoggerInterface::class),
            $this->lockManagerMock,
            $this->orderRepositoryMock,
            $this->searchCriteriaBuilderMock,
        );
    }

    public function createQuote(?string $method, float $grandTotal, array $additionalInformation): Quote|MockObject
    {
        $payment = $this->createMock(Payment::class);
        $payment->method('getMethod')->willReturn($method);
        $payment->method('getAdditionalInformation')->willReturnCallback(
            fn (?string $key = null) => $key === null ? $additionalInformation : $additionalInformation[$key] ?? null
        );

        $quote = $this->getMockBuilder(QuoteStub::class)
            ->disableOriginalConstructor()
            ->onlyMethods([
                'getPayment',
                'collectTotals',
                'setTotalsCollectedFlag',
                'getId',
                'getGrandTotal',
                'isVirtual',
                'getShippingAddress',
                'setShippingAddress',
            ])
            ->getMock();
        $quote->method('getShippingAddress')->willReturn($this->createMock(Address::class));
        $quote->method('getPayment')->willReturn($payment);
        $quote->method('getId')->willReturn(11);
        $quote->method('getGrandTotal')->willReturn($grandTotal);
        $quote->method('isVirtual')->willReturn(true);
        $quote->method('collectTotals')->willReturnSelf();

        return $quote;
    }

    public function createAvardaQuote(float $grandTotal, ?float $syncedTotal = null): Quote|MockObject
    {
        return $this->createQuote(ConfigProviderBase::CODE, $grandTotal, [
            PaymentDetailsInterface::PURCHASE_DATA => ['purchaseId' => 'purchase-1'],
            PaymentData::SYNCED_TOTAL => $syncedTotal ?? $grandTotal,
        ]);
    }

    public function createPaymentMethod(?string $method, ?array $additionalData = null): PaymentInterface|MockObject
    {
        $paymentMethod = $this->createMock(PaymentInterface::class);
        $paymentMethod->method('getMethod')->willReturn($method);
        $paymentMethod->method('getAdditionalData')->willReturn($additionalData);

        return $paymentMethod;
    }

    public function expectNoAvardaCheck(): void
    {
        $this->quotePaymentManagementMock->expects($this->never())->method($this->anything());
        $this->lockManagerMock->expects($this->never())->method('lock');
        $this->avardaOrderRepositoryMock->expects($this->never())->method('save');
    }

    public function testPurchaseOfSmallerAmountIsRefusedOnTheOrderRoute(): void
    {
        $quote = $this->createAvardaQuote(60.00);
        $this->cartRepositoryMock->method('getActive')->with(11)->willReturn($quote);
        $this->paymentDataHelperMock->method('getPurchaseTotal')->willReturn(10.00);
        $this->quotePaymentManagementMock->expects($this->once())->method('updatePurchaseStatus')->with($quote);
        $this->quotePaymentManagementMock->expects($this->never())->method('updateItems');
        $this->avardaOrderRepositoryMock->expects($this->never())->method('save');

        try {
            $this->plugin->aroundPlaceOrder(
                $this->createMock(CartManagementInterface::class),
                fn () => $this->fail('Order was placed'),
                11
            );
            $this->fail('Placement was not refused');
        } catch (PaymentException $e) {
            $this->assertSame(
                'Your order total has changed. Please refresh the page and complete your payment again.',
                $e->getMessage()
            );
            $this->assertFalse($this->orderPlacementState->isPlacingOrder());
        }
    }

    public function testCartThatMovedAwayFromTheSyncedTotalIsRefusedOnTheOrderRoute(): void
    {
        $quote = $this->createAvardaQuote(60.00, 10.00);
        $this->cartRepositoryMock->method('getActive')->with(11)->willReturn($quote);
        $this->paymentDataHelperMock->method('getPurchaseTotal')->willReturn(null);

        $this->expectException(PaymentException::class);
        $this->plugin->aroundPlaceOrder(
            $this->createMock(CartManagementInterface::class),
            fn () => $this->fail('Order was placed'),
            11
        );
    }

    public function testCartWithoutPurchaseIsRefusedOnTheOrderRoute(): void
    {
        $quote = $this->createQuote(ConfigProviderBase::CODE, 60.00, []);
        $this->cartRepositoryMock->method('getActive')->with(11)->willReturn($quote);

        $this->expectExceptionMessage('Validation error, please refresh page and try again');
        $this->plugin->aroundPlaceOrder(
            $this->createMock(CartManagementInterface::class),
            fn () => $this->fail('Order was placed'),
            11
        );
    }

    public function testPurchaseCoveringTheCartIsPlacedOnTheOrderRoute(): void
    {
        $quote = $this->createAvardaQuote(60.00);
        $this->cartRepositoryMock->method('getActive')->with(11)->willReturn($quote);
        $this->paymentDataHelperMock->method('getPurchaseTotal')->willReturn(60.00);
        $this->quotePaymentManagementMock->expects($this->once())->method('updatePurchaseStatus')->with($quote);
        $this->quotePaymentManagementMock->expects($this->once())->method('updateItems')->with($quote);
        $this->lockManagerMock->expects($this->once())->method('lock')->with('purchase-1')->willReturn(true);
        $this->lockManagerMock->expects($this->once())->method('unlock')->with('purchase-1');
        $this->avardaOrderRepositoryMock->method('getByPurchaseId')->willReturn($this->createMock(AvardaOrder::class));
        $this->avardaOrderRepositoryMock->expects($this->once())->method('save')->with('purchase-1', 501);

        $result = $this->plugin->aroundPlaceOrder(
            $this->createMock(CartManagementInterface::class),
            function () {
                $this->assertTrue($this->orderPlacementState->isPlacingOrder());

                return 501;
            },
            11
        );

        $this->assertSame(501, $result);
        $this->assertFalse($this->orderPlacementState->isPlacingOrder());
        $this->assertFalse($this->orderPlacementState->isVerified(11));
    }

    public function testMethodPassedWithTheOrderRequestIsChecked(): void
    {
        $quote = $this->createQuote('checkmo', 60.00, [
            PaymentDetailsInterface::PURCHASE_DATA => ['purchaseId' => 'purchase-1'],
        ]);
        $this->cartRepositoryMock->method('getActive')->with(11)->willReturn($quote);
        $this->paymentDataHelperMock->method('getPurchaseTotal')->willReturn(10.00);

        $this->expectException(PaymentException::class);
        $this->plugin->aroundPlaceOrder(
            $this->createMock(CartManagementInterface::class),
            fn () => $this->fail('Order was placed'),
            11,
            $this->createPaymentMethod(PaymentMethod::$codes[PaymentMethod::CARD])
        );
    }

    /**
     * @dataProvider otherPlacementProvider
     */
    #[DataProvider('otherPlacementProvider')]
    public function testCartOfAnotherPaymentMethodIsLeftAlone(?string $quoteMethod, ?string $requestMethod): void
    {
        $quote = $this->createQuote($quoteMethod, 60.00, [
            PaymentDetailsInterface::PURCHASE_DATA => ['purchaseId' => 'purchase-1'],
        ]);
        $this->cartRepositoryMock->method('getActive')->with(11)->willReturn($quote);
        $this->expectNoAvardaCheck();
        $paymentMethod = $requestMethod === null ? null : $this->createPaymentMethod($requestMethod);

        $this->assertSame(501, $this->plugin->aroundPlaceOrder(
            $this->createMock(CartManagementInterface::class),
            function ($cartId, $passedPaymentMethod) use ($paymentMethod) {
                $this->assertSame(11, $cartId);
                $this->assertSame($paymentMethod, $passedPaymentMethod);

                return 501;
            },
            11,
            $paymentMethod
        ));
        $this->assertFalse($this->orderPlacementState->isPlacingOrder());
    }

    public static function otherPlacementProvider(): array
    {
        return [
            'another payment module' => ['checkmo', null],
            'free' => ['free', null],
            'no method' => [null, null],
            'only the prefix of the Avarda methods' => ['avarda_checkout3', null],
            'request switches an Avarda cart to another payment module' => [ConfigProviderBase::CODE, 'checkmo'],
            'request without a method keeps the method of the cart' => ['checkmo', ''],
        ];
    }

    public function testCartThatIsNotActiveIsLeftToThePlacement(): void
    {
        $this->cartRepositoryMock->method('getActive')->willThrowException(new NoSuchEntityException());
        $this->expectNoAvardaCheck();

        $this->expectException(NoSuchEntityException::class);
        $this->plugin->aroundPlaceOrder(
            $this->createMock(CartManagementInterface::class),
            fn () => throw new NoSuchEntityException(),
            11
        );
    }

    public function testPaymentInformationPlacementIsNotCheckedAgain(): void
    {
        $quote = $this->createAvardaQuote(60.00);
        $this->cartRepositoryMock->method('getActive')->with(11)->willReturn($quote);
        $this->cartRepositoryMock->method('get')->with(11)->willReturn($quote);
        $this->paymentDataHelperMock->method('getPurchaseTotal')->willReturn(60.00);
        $this->quotePaymentManagementMock->expects($this->once())->method('updatePurchaseStatus')->with($quote);
        $this->quotePaymentManagementMock->expects($this->once())->method('updateItems')->with($quote);
        $this->lockManagerMock->expects($this->once())->method('lock')->with('purchase-1')->willReturn(true);
        $this->avardaOrderRepositoryMock->expects($this->never())->method('save');

        $paymentInformationPlugin = new PlaceOrderPlugin($this->cartRepositoryMock, ...$this->constructorArguments);
        $subject = $this->createMock(PaymentInformationManagementInterface::class);
        $address = [
            'firstName' => 'Matti',
            'lastName' => 'Meikäläinen',
            'address1' => 'Esimerkkikatu 1',
            'address2' => '',
            'city' => 'Helsinki',
            'zip' => '00100',
            'country' => 'FI',
        ];
        $paymentMethod = $this->createPaymentMethod(ConfigProviderBase::CODE, [
            'avarda' => json_encode([
                'purchaseId' => 'purchase-1',
                'mode' => 'B2C',
                'deliveryAddress' => $address,
                'invoicingAddress' => $address,
            ]),
        ]);

        $paymentInformationPlugin->beforeSavePaymentInformationAndPlaceOrder($subject, 11, $paymentMethod);
        $result = $paymentInformationPlugin->aroundSavePaymentInformationAndPlaceOrder(
            $subject,
            fn () => $this->plugin->aroundPlaceOrder(
                $this->createMock(CartManagementInterface::class),
                fn () => 501,
                '11'
            ),
            11,
            $paymentMethod
        );

        $this->assertSame(501, $result);
        $this->assertFalse($this->orderPlacementState->isVerified(11));
    }

    public function testOrderRoutePlacementAfterAPaymentInformationPlacementIsChecked(): void
    {
        $this->orderPlacementState->placeVerified(11, fn () => 501);
        $quote = $this->createAvardaQuote(60.00);
        $this->cartRepositoryMock->method('getActive')->with(11)->willReturn($quote);
        $this->paymentDataHelperMock->method('getPurchaseTotal')->willReturn(10.00);
        $this->quotePaymentManagementMock->expects($this->once())->method('updatePurchaseStatus')->with($quote);

        $this->expectException(PaymentException::class);
        $this->plugin->aroundPlaceOrder(
            $this->createMock(CartManagementInterface::class),
            fn () => $this->fail('Order was placed'),
            11
        );
    }
}
