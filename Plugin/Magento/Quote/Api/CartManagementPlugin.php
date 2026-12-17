<?php
/**
 * @copyright Copyright © Avarda. All rights reserved.
 * @package   Avarda_Checkout3
 */

declare(strict_types=1);

namespace Avarda\Checkout3\Plugin\Magento\Quote\Api;

use Avarda\Checkout3\Api\AvardaOrderRepositoryInterface;
use Avarda\Checkout3\Api\PaymentQueueRepositoryInterface;
use Avarda\Checkout3\Api\QuotePaymentManagementInterface;
use Avarda\Checkout3\Helper\PaymentData;
use Avarda\Checkout3\Helper\PurchaseState;
use Avarda\Checkout3\Model\OrderPlacementState;
use Avarda\Checkout3\Plugin\Checkout\PlaceOrderPluginAbstract;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Exception\AlreadyExistsException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Quote\Api\CartManagementInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Quote\Api\Data\PaymentInterface;
use Magento\Quote\Model\Quote\AddressFactory;
use Magento\Sales\Api\OrderRepositoryInterface;
use Psr\Log\LoggerInterface;

/**
 * The order routes of the REST and GraphQL APIs place an order without the payment information plugins,
 * so an Avarda cart placed through them has its purchase checked here the same way.
 */
class CartManagementPlugin extends PlaceOrderPluginAbstract
{
    protected CartRepositoryInterface $cartRepository;

    public function __construct(
        CartRepositoryInterface $cartRepository,
        AvardaOrderRepositoryInterface $avardaOrderRepository,
        AddressFactory $addressFactory,
        QuotePaymentManagementInterface $quotePaymentManagement,
        PaymentData $paymentDataHelper,
        PurchaseState $purchaseStateHelper,
        PaymentQueueRepositoryInterface $paymentQueueRepository,
        OrderPlacementState $orderPlacementState,
        LoggerInterface $logger,
        LockManagerInterface $lockManager,
        OrderRepositoryInterface $orderRepository,
        SearchCriteriaBuilder $searchCriteriaBuilder,
    ) {
        $this->cartRepository = $cartRepository;
        parent::__construct(
            $avardaOrderRepository,
            $addressFactory,
            $quotePaymentManagement,
            $paymentDataHelper,
            $purchaseStateHelper,
            $paymentQueueRepository,
            $orderPlacementState,
            $logger,
            $lockManager,
            $orderRepository,
            $searchCriteriaBuilder,
        );
    }

    /**
     * @throws LocalizedException
     * @throws AlreadyExistsException
     */
    public function aroundPlaceOrder(
        CartManagementInterface $subject,
        callable $proceed,
        mixed $cartId,
        ?PaymentInterface $paymentMethod = null,
    ): mixed {
        $place = function () use ($proceed, $cartId, $paymentMethod) {
            return $proceed($cartId, $paymentMethod);
        };
        if ($this->orderPlacementState->isVerified((int)$cartId)) {
            return $place();
        }

        try {
            $quote = $this->cartRepository->getActive($cartId);
        } catch (NoSuchEntityException $e) {
            return $place();
        }

        if (!$this->isAvardaOrderPlacement($quote, $paymentMethod)) {
            return $place();
        }

        // The state is a shared instance, and the totals plugin must sync again once this placement is over
        try {
            $this->validatePurchase($quote, null);
            $this->assertTotalMatchesPurchase($quote);
            $orderId = $this->placeOrderOnce($quote, $place);
        } finally {
            $this->orderPlacementState->stop();
        }

        if ($this->paymentDataHelper->isAvardaPayment($quote->getPayment())) {
            $this->saveOrderCreated($orderId, $quote);
        }

        return $orderId;
    }

    /**
     * A method passed with the order request replaces the one stored on the cart.
     */
    public function isAvardaOrderPlacement(CartInterface $quote, ?PaymentInterface $paymentMethod): bool
    {
        if ($paymentMethod !== null && (string)$paymentMethod->getMethod() !== '') {
            return $this->isAvardaPlacement($paymentMethod);
        }

        return $this->paymentDataHelper->isAvardaMethod((string)$quote->getPayment()->getMethod());
    }
}
