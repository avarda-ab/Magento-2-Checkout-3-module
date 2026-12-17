<?php
/**
 * @copyright Copyright © Avarda. All rights reserved.
 * @package   Avarda_Checkout3
 */

declare(strict_types=1);

namespace Avarda\Checkout3\Test\Unit\Plugin\Checkout;

use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Lock\LockManagerInterface;
use Avarda\Checkout3\Api\AvardaOrderRepositoryInterface;
use Avarda\Checkout3\Api\Data\PaymentDetailsInterface;
use Avarda\Checkout3\Api\PaymentQueueRepositoryInterface;
use Avarda\Checkout3\Api\QuotePaymentManagementInterface;
use Avarda\Checkout3\Helper\PaymentData;
use Avarda\Checkout3\Helper\PaymentMethod;
use Avarda\Checkout3\Helper\PurchaseState;
use Avarda\Checkout3\Model\OrderPlacementState;
use Avarda\Checkout3\Model\Ui\ConfigProviderBase;
use Avarda\Checkout3\Plugin\Checkout\GuestPlaceOrderPlugin;
use Avarda\Checkout3\Test\Unit\QuoteStub;
use Magento\Checkout\Api\GuestPaymentInformationManagementInterface;
use Magento\Framework\Exception\PaymentException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\Data\PaymentInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\AddressFactory;
use Magento\Quote\Model\Quote\Payment;
use Magento\Quote\Model\QuoteIdMask;
use Magento\Quote\Model\QuoteIdMaskFactory;
use Magento\Sales\Api\OrderRepositoryInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

class GuestPlaceOrderPluginTest extends TestCase
{
    protected OrderPlacementState $orderPlacementState;

    protected CartRepositoryInterface|MockObject $cartRepositoryMock;

    protected QuotePaymentManagementInterface|MockObject $quotePaymentManagementMock;

    protected PaymentData|MockObject $paymentDataHelperMock;

    protected AddressFactory|MockObject $addressFactoryMock;

    protected LockManagerInterface|MockObject $lockManagerMock;

    protected GuestPlaceOrderPlugin $plugin;

    protected function setUp(): void
    {
        $this->orderPlacementState = new OrderPlacementState();
        $this->cartRepositoryMock = $this->createMock(CartRepositoryInterface::class);
        $this->quotePaymentManagementMock = $this->createMock(QuotePaymentManagementInterface::class);
        $this->paymentDataHelperMock = $this->getMockBuilder(PaymentData::class)
            ->onlyMethods(['getState', 'getPurchaseTotal', 'forgetPurchaseTotal'])
            ->getMock();
        $this->addressFactoryMock = $this->createMock(AddressFactory::class);
        $this->lockManagerMock = $this->createMock(LockManagerInterface::class);

        $quoteIdMask = $this->getMockBuilder(QuoteIdMask::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['load'])
            ->getMock();
        $quoteIdMask->method('load')->with('masked-11', 'masked_id')->willReturnSelf();
        $quoteIdMask->setData('quote_id', 11);
        $quoteIdMaskFactory = $this->createMock(QuoteIdMaskFactory::class);
        $quoteIdMaskFactory->method('create')->willReturn($quoteIdMask);

        $this->plugin = new GuestPlaceOrderPlugin(
            $this->cartRepositoryMock,
            $quoteIdMaskFactory,
            $this->createMock(AvardaOrderRepositoryInterface::class),
            $this->paymentDataHelperMock,
            $this->createMock(OrderRepositoryInterface::class),
            $this->addressFactoryMock,
            $this->quotePaymentManagementMock,
            $this->createMock(PurchaseState::class),
            $this->createMock(PaymentQueueRepositoryInterface::class),
            $this->orderPlacementState,
            $this->createMock(LoggerInterface::class),
            $this->lockManagerMock,
            $this->createMock(SearchCriteriaBuilder::class),
        );
    }

    protected function createQuote(float $grandTotal, array $additionalInformation): Quote|MockObject
    {
        $payment = $this->createMock(Payment::class);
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
            ])
            ->getMock();
        $quote->method('getPayment')->willReturn($payment);
        $quote->method('getId')->willReturn(11);
        $quote->method('getGrandTotal')->willReturn($grandTotal);
        $quote->method('isVirtual')->willReturn(true);
        $quote->method('collectTotals')->willReturnCallback(function () use ($quote) {
            $this->assertTrue($this->orderPlacementState->isPlacingOrder());

            return $quote;
        });

        return $quote;
    }

    protected function createPaymentMethod(?string $method, ?array $additionalData): PaymentInterface|MockObject
    {
        $paymentMethod = $this->createMock(PaymentInterface::class);
        $paymentMethod->method('getMethod')->willReturn($method);
        $paymentMethod->method('getAdditionalData')->willReturn($additionalData);

        return $paymentMethod;
    }

    public function testPlacementStateIsStoppedWhenPlacementIsRefused(): void
    {
        $quote = $this->createQuote(21.07, [PaymentDetailsInterface::PURCHASE_DATA => ['purchaseId' => 'purchase-1']]);
        $this->cartRepositoryMock->method('get')->with(11)->willReturn($quote);
        $this->paymentDataHelperMock->method('getPurchaseTotal')->willReturn(23.97);

        try {
            $this->plugin->beforeSavePaymentInformationAndPlaceOrder(
                $this->createMock(GuestPaymentInformationManagementInterface::class),
                'masked-11',
                'customer@example.com',
                $this->createPaymentMethod(null, ['avarda' => '{"purchaseId":"purchase-1"}'])
            );
            $this->fail('Placement was not refused');
        } catch (PaymentException $e) {
            $this->assertFalse($this->orderPlacementState->isPlacingOrder());
        }
    }

    /**
     * @dataProvider avardaPlacementProvider
     */
    #[DataProvider('avardaPlacementProvider')]
    public function testPurchaseOfSmallerAmountIsRefusedWithoutAvardaFormData(
        string $method,
        ?array $additionalData,
    ): void {
        $quote = $this->createQuote(60.00, [PaymentDetailsInterface::PURCHASE_DATA => ['purchaseId' => 'purchase-1']]);
        $this->cartRepositoryMock->method('get')->with(11)->willReturn($quote);
        $this->paymentDataHelperMock->method('getPurchaseTotal')->willReturn(10.00);

        $this->quotePaymentManagementMock->expects($this->once())->method('updatePurchaseStatus')->with($quote);
        $this->quotePaymentManagementMock->expects($this->never())->method('updateItems');

        try {
            $this->plugin->beforeSavePaymentInformationAndPlaceOrder(
                $this->createMock(GuestPaymentInformationManagementInterface::class),
                'masked-11',
                'customer@example.com',
                $this->createPaymentMethod($method, $additionalData)
            );
            $this->fail('Placement was not refused');
        } catch (PaymentException $e) {
            $this->assertFalse($this->orderPlacementState->isPlacingOrder());
        }
    }

    public static function avardaPlacementProvider(): array
    {
        return [
            'method the checkout places its orders with' => [ConfigProviderBase::CODE, null],
            'method of a completed purchase' => [PaymentMethod::$codes[PaymentMethod::CARD], null],
            'Avarda method with other additional data' => [ConfigProviderBase::CODE, ['other' => '1']],
        ];
    }

    public function testPurchaseCoveringTheCartIsAcceptedWithoutAvardaFormData(): void
    {
        $quote = $this->createQuote(60.00, [
            PaymentDetailsInterface::PURCHASE_DATA => ['purchaseId' => 'purchase-1'],
            PaymentData::SYNCED_TOTAL => 60.00,
        ]);
        $this->cartRepositoryMock->method('get')->with(11)->willReturn($quote);
        $this->paymentDataHelperMock->method('getPurchaseTotal')->willReturn(60.00);

        $this->quotePaymentManagementMock->expects($this->once())->method('updatePurchaseStatus')->with($quote);
        $this->quotePaymentManagementMock->expects($this->once())->method('updateItems')->with($quote);
        $this->addressFactoryMock->expects($this->never())->method('create');
        $paymentMethod = $this->createPaymentMethod(ConfigProviderBase::CODE, null);

        $this->assertSame(
            ['masked-11', 'customer@example.com', $paymentMethod, null],
            $this->plugin->beforeSavePaymentInformationAndPlaceOrder(
                $this->createMock(GuestPaymentInformationManagementInterface::class),
                'masked-11',
                'customer@example.com',
                $paymentMethod
            )
        );
    }

    public function testCartWithoutPurchaseIsRefusedWithoutAvardaFormData(): void
    {
        $quote = $this->createQuote(60.00, []);
        $this->cartRepositoryMock->method('get')->with(11)->willReturn($quote);

        $this->quotePaymentManagementMock->expects($this->never())->method('updateItems');

        $this->expectExceptionMessage('Validation error, please refresh page and try again');
        $this->plugin->beforeSavePaymentInformationAndPlaceOrder(
            $this->createMock(GuestPaymentInformationManagementInterface::class),
            'masked-11',
            'customer@example.com',
            $this->createPaymentMethod(ConfigProviderBase::CODE, null)
        );
    }

    /**
     * @dataProvider otherPlacementProvider
     */
    #[DataProvider('otherPlacementProvider')]
    public function testPlacementWithAnotherPaymentMethodIsLeftAlone(?string $method, ?array $additionalData): void
    {
        $this->cartRepositoryMock->expects($this->never())->method('get');
        $this->quotePaymentManagementMock->expects($this->never())->method($this->anything());
        $this->lockManagerMock->expects($this->never())->method('lock');
        $paymentMethod = $this->createPaymentMethod($method, $additionalData);

        $this->assertNull($this->plugin->beforeSavePaymentInformationAndPlaceOrder(
            $this->createMock(GuestPaymentInformationManagementInterface::class),
            'masked-11',
            'customer@example.com',
            $paymentMethod
        ));
        $this->assertSame(501, $this->plugin->aroundSavePaymentInformationAndPlaceOrder(
            $this->createMock(GuestPaymentInformationManagementInterface::class),
            fn () => 501,
            'masked-11',
            'customer@example.com',
            $paymentMethod
        ));
    }

    public static function otherPlacementProvider(): array
    {
        return [
            'another payment module' => ['checkmo', null],
            'another payment module with additional data' => ['checkmo', ['other' => '1']],
            'free' => ['free', null],
            'only the prefix of the Avarda methods' => ['avarda_checkout3', null],
            'no method' => [null, null],
        ];
    }

    public function testPlacementWithoutAvardaFormDataIsReservedForThePurchase(): void
    {
        $quote = $this->createQuote(60.00, [PaymentDetailsInterface::PURCHASE_DATA => ['purchaseId' => 'purchase-1']]);
        $this->cartRepositoryMock->method('get')->with(11)->willReturn($quote);
        $this->lockManagerMock->expects($this->once())->method('lock')->with('purchase-1')->willReturn(false);

        $this->expectException(PaymentException::class);
        $this->plugin->aroundSavePaymentInformationAndPlaceOrder(
            $this->createMock(GuestPaymentInformationManagementInterface::class),
            fn () => $this->fail('Order was placed'),
            'masked-11',
            'customer@example.com',
            $this->createPaymentMethod(ConfigProviderBase::CODE, null)
        );
    }

    public function testPlacementStateIsStoppedWhenPlacingTheOrderThrows(): void
    {
        $quote = $this->createQuote(60.00, []);
        $this->cartRepositoryMock->method('get')->with(11)->willReturn($quote);
        $this->orderPlacementState->start();

        try {
            $this->plugin->aroundSavePaymentInformationAndPlaceOrder(
                $this->createMock(GuestPaymentInformationManagementInterface::class),
                function (): never {
                    throw new RuntimeException('Placement failed');
                },
                'masked-11',
                'customer@example.com',
                $this->createPaymentMethod(ConfigProviderBase::CODE, null)
            );
            $this->fail('Placement did not throw');
        } catch (RuntimeException $e) {
            $this->assertFalse($this->orderPlacementState->isPlacingOrder());
        }
    }
}
