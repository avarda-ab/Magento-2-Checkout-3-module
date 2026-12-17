<?php
/**
 * @copyright Copyright © Avarda. All rights reserved.
 * @package   Avarda_Checkout3
 */

declare(strict_types=1);

namespace Avarda\Checkout3\Test\Unit\Model;

use Avarda\Checkout3\Api\OrphanPurchaseResolverInterface;
use Avarda\Checkout3\Exception\PurchaseUnverifiedException;
use Avarda\Checkout3\Helper\PaymentData;
use Avarda\Checkout3\Helper\PaymentMethod;
use Avarda\Checkout3\Helper\PurchaseState;
use Avarda\Checkout3\Model\PendingOrderCancellationGuard;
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

class PendingOrderCancellationGuardTest extends TestCase
{
    protected QuotePaymentManagement|MockObject $quotePaymentManagementMock;

    protected OrphanPurchaseResolverInterface|MockObject $orphanPurchaseResolverMock;

    protected LockManagerInterface|MockObject $lockManagerMock;

    protected PendingOrderCancellationGuard $guard;

    protected Order|MockObject $orderMock;

    protected int $cancellations = 0;

    protected function setUp(): void
    {
        $this->quotePaymentManagementMock = $this->createMock(QuotePaymentManagement::class);
        $this->orphanPurchaseResolverMock = $this->createMock(OrphanPurchaseResolverInterface::class);
        $this->lockManagerMock = $this->createMock(LockManagerInterface::class);
        $this->lockManagerMock->method('lock')->with('purchase-1', 0)->willReturn(true);

        $this->guard = new PendingOrderCancellationGuard(
            $this->quotePaymentManagementMock,
            $this->orphanPurchaseResolverMock,
            $this->createMock(OrderRepositoryInterface::class),
            new PaymentData(),
            new PurchaseState(),
            $this->lockManagerMock,
            $this->createMock(LoggerInterface::class),
        );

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
    }

    protected function cancel(): void
    {
        $this->cancellations++;
    }

    public function testOrderOfCoveringPurchaseIsFinalizedInsteadOfCancelled(): void
    {
        $this->quotePaymentManagementMock->expects($this->once())->method('finalizeOrder')->with($this->orderMock);
        $this->lockManagerMock->expects($this->once())->method('unlock')->with('purchase-1');

        $this->guard->cancelUnlessPaid($this->orderMock, $this->cancel(...));

        $this->assertSame(0, $this->cancellations);
    }

    public function testOrderOfPurchaseThatDoesNotCoverItIsCancelledAsUnpaid(): void
    {
        $this->quotePaymentManagementMock->method('finalizeOrder')->willThrowException(
            new PaymentException(__('Order total does not match the completed Avarda purchase.'))
        );
        $this->orphanPurchaseResolverMock->expects($this->never())->method('rebindToNewerPurchase');
        $this->lockManagerMock->expects($this->once())->method('unlock')->with('purchase-1');

        $this->guard->cancelUnlessPaid($this->orderMock, $this->cancel(...));

        $this->assertSame(1, $this->cancellations);
    }

    /**
     * @dataProvider unconfirmedPurchaseProvider
     */
    #[DataProvider('unconfirmedPurchaseProvider')]
    public function testOrderIsKeptWhenThePurchaseIsNotConfirmedToDiffer(Exception $exception): void
    {
        $this->quotePaymentManagementMock->method('finalizeOrder')->willThrowException($exception);
        $this->orphanPurchaseResolverMock->expects($this->never())->method('rebindToNewerPurchase');
        $this->lockManagerMock->expects($this->once())->method('unlock')->with('purchase-1');

        try {
            $this->guard->cancelUnlessPaid($this->orderMock, $this->cancel(...));
            $this->fail('The exception was handled as a refusal');
        } catch (Exception $e) {
            $this->assertSame($exception, $e);
            $this->assertSame(0, $this->cancellations);
        }
    }

    public static function unconfirmedPurchaseProvider(): array
    {
        return [
            'failed status call' => [new ClientException(__('Avarda server error'))],
            'purchase without a total or currency' => [
                new PurchaseUnverifiedException(__('The total of the Avarda purchase could not be verified.')),
            ],
        ];
    }
}
