<?php
/**
 * @copyright Copyright © Avarda. All rights reserved.
 * @package   Avarda_Checkout3
 */

namespace Avarda\Checkout3\Plugin\Checkout;

use Avarda\Checkout3\Api\AvardaOrderRepositoryInterface;
use Avarda\Checkout3\Api\Data\PaymentDetailsInterface;
use Avarda\Checkout3\Api\PaymentQueueRepositoryInterface;
use Avarda\Checkout3\Api\QuotePaymentManagementInterface;
use Avarda\Checkout3\Helper\PaymentData;
use Avarda\Checkout3\Helper\PurchaseState;
use Avarda\Checkout3\Model\OrderPlacementState;
use Exception;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Exception\AlreadyExistsException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Exception\PaymentException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\InventoryInStorePickupShippingApi\Model\Carrier\InStorePickup;
use Magento\Quote\Api\Data\AddressInterface;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Quote\Api\Data\PaymentInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\AddressFactory;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Psr\Log\LoggerInterface;

abstract class PlaceOrderPluginAbstract
{
    const PLACEMENT_LOCK_WAIT_SECONDS = 10;

    protected AvardaOrderRepositoryInterface $avardaOrderRepository;
    protected AddressFactory $addressFactory;
    protected QuotePaymentManagementInterface $quotePaymentManagement;
    protected PaymentData $paymentDataHelper;
    protected PurchaseState $purchaseStateHelper;
    protected PaymentQueueRepositoryInterface $paymentQueueRepository;
    protected OrderPlacementState $orderPlacementState;
    protected LoggerInterface $logger;
    protected LockManagerInterface $lockManager;
    protected OrderRepositoryInterface $orderRepository;
    protected SearchCriteriaBuilder $searchCriteriaBuilder;

    public function __construct(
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
        $this->avardaOrderRepository = $avardaOrderRepository;
        $this->addressFactory = $addressFactory;
        $this->quotePaymentManagement = $quotePaymentManagement;
        $this->paymentDataHelper = $paymentDataHelper;
        $this->purchaseStateHelper = $purchaseStateHelper;
        $this->paymentQueueRepository = $paymentQueueRepository;
        $this->orderPlacementState = $orderPlacementState;
        $this->logger = $logger;
        $this->lockManager = $lockManager;
        $this->orderRepository = $orderRepository;
        $this->searchCriteriaBuilder = $searchCriteriaBuilder;
    }

    /**
     * The purchase has to cover the cart on every Avarda placement, also when the request leaves out the
     * data of the Avarda form.
     */
    public function isAvardaPlacement(PaymentInterface $paymentMethod): bool
    {
        return isset($paymentMethod->getAdditionalData()['avarda'])
            || $this->paymentDataHelper->isAvardaMethod((string)$paymentMethod->getMethod());
    }

    /**
     * A placement that failed after saving its order leaves the quote active, so the retry on the same
     * purchase returns that order instead of creating a second one the same payment would complete.
     * Callers have verified the purchase of the quote before.
     *
     * @return int|string
     * @throws PaymentException
     */
    protected function placeOrderOnce(CartInterface $quote, callable $place)
    {
        $purchaseId = $this->paymentDataHelper->getPurchaseId($quote->getPayment());
        if ($purchaseId === null) {
            return $this->orderPlacementState->placeVerified((int)$quote->getId(), $place);
        }

        if (!$this->lockManager->lock($purchaseId, self::PLACEMENT_LOCK_WAIT_SECONDS)) {
            $this->orderPlacementState->stop();
            throw new PaymentException(
                __('Your payment is still being processed. Please check your order status in a moment.')
            );
        }

        try {
            $placedOrder = $this->findPlacedOrder($quote, $purchaseId);
            if ($placedOrder === null) {
                return $this->orderPlacementState->placeVerified((int)$quote->getId(), $place);
            }

            $this->logger->warning(sprintf(
                'Avarda placement on quote %s reused order %s already placed for purchase %s',
                (string)$quote->getId(),
                $placedOrder->getIncrementId(),
                $purchaseId
            ));
            $this->quotePaymentManagement->setQuoteIsActive($quote->getId(), false);

            return $placedOrder->getEntityId();
        } finally {
            $this->lockManager->unlock($purchaseId);
        }
    }

    protected function findPlacedOrder(CartInterface $quote, string $purchaseId): ?OrderInterface
    {
        $searchCriteria = $this->searchCriteriaBuilder
            ->addFilter(OrderInterface::QUOTE_ID, (int)$quote->getId())
            ->create();

        foreach ($this->orderRepository->getList($searchCriteria)->getItems() as $order) {
            if ($order->getState() !== Order::STATE_CANCELED
                && $this->paymentDataHelper->getPurchaseId($order->getPayment()) === $purchaseId
            ) {
                return $order;
            }
        }

        return null;
    }

    /**
     * @param $quote CartInterface
     * @param $additionalData array
     * @return void
     */
    public function setShippingAddress($quote, $additionalData)
    {
        $shippingAddress = $quote->getShippingAddress();
        $isInStorePickup = $shippingAddress->getShippingMethod() === InStorePickup::DELIVERY_METHOD;

        $deliverySource = $additionalData['deliveryAddress'];
        if (empty($deliverySource['firstName']) && empty($deliverySource['address1'])) {
            $deliverySource = $additionalData['invoicingAddress'];
        }

        // If b2b address there should be company name,
        // but if no delivery address given it might not be there
        if ($additionalData['mode'] == 'B2B' && isset($deliverySource['name'])) {
            $shippingAddress->setFirstname($deliverySource['name']);
            $shippingAddress->setLastname($deliverySource['name']);
            $shippingAddress->setCompany($deliverySource['name']);
        } else {
            $shippingAddress->setFirstname($deliverySource['firstName']);
            $shippingAddress->setLastname($deliverySource['lastName']);
        }

        // Rewriting the address re-collects rates, and a pickup rate belongs to the pickup point rather
        // than to this address, so it stops resolving and the shipping total drops to zero
        if (!$isInStorePickup && !$this->isSameDeliveryAddress($shippingAddress, $deliverySource)) {
            $shippingAddress->setStreet([$deliverySource['address1'], $deliverySource['address2']]);
            $shippingAddress->setCity($deliverySource['city']);
            $shippingAddress->setPostcode($deliverySource['zip']);
            $shippingAddress->setCountryId($deliverySource['country']);
        }

        // @todo fix this when phone number is available
        // We don't have customer phone number, so we add dummy here
        // After order is paid it will be updated by status update
        $shippingAddress->setTelephone('010123123');
        $quote->setShippingAddress($shippingAddress);
    }

    /**
     * Avarda charges the amount the customer confirmed, so a total moved by the address must not reach an order.
     *
     * @param CartInterface|Quote $quote
     * @throws PaymentException
     */
    public function assertTotalMatchesPurchase($quote): void
    {
        // Collecting totals can re-sync and overwrite the stored amount
        $syncedTotal = $this->paymentDataHelper->getSyncedTotal($quote->getPayment());

        $quote->setTotalsCollectedFlag(false);
        $quote->collectTotals();

        if ($syncedTotal === null || abs($syncedTotal - (float)$quote->getGrandTotal()) < 0.0001) {
            return;
        }

        $this->logger->critical(sprintf(
            'Avarda place order refused: quote %s total %s does not match the amount synced to Avarda %s',
            (string)$quote->getId(),
            (string)$quote->getGrandTotal(),
            (string)$syncedTotal
        ));

        throw new PaymentException(
            __('Your order total has changed. Please refresh the page and complete your payment again.')
        );
    }

    public function isSameDeliveryAddress(AddressInterface $shippingAddress, array $deliverySource): bool
    {
        $street = $shippingAddress->getStreet();
        $current = [
            (string)($street[0] ?? ''),
            (string)($street[1] ?? ''),
            (string)$shippingAddress->getCity(),
            (string)$shippingAddress->getPostcode(),
            (string)$shippingAddress->getCountryId(),
        ];
        $incoming = [
            (string)($deliverySource['address1'] ?? ''),
            (string)($deliverySource['address2'] ?? ''),
            (string)($deliverySource['city'] ?? ''),
            (string)($deliverySource['zip'] ?? ''),
            (string)($deliverySource['country'] ?? ''),
        ];

        $normalize = function ($value) {
            return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $value)));
        };

        return array_map($normalize, $current) === array_map($normalize, $incoming);
    }

    /**
     * @param $billingAddress AddressInterface
     * @param $additionalData array
     * @return AddressInterface
     */
    public function setBillingAddress($billingAddress, $additionalData)
    {
        if (!$billingAddress) {
            $billingAddress = $this->addressFactory->create();
        }

        if ($additionalData['mode'] == 'B2B') {
            $billingAddress->setFirstname($additionalData['invoicingAddress']['name']);
            $billingAddress->setLastname($additionalData['invoicingAddress']['name']);
            $billingAddress->setCompany($additionalData['invoicingAddress']['name']);
        } else {
            $billingAddress->setFirstname($additionalData['invoicingAddress']['firstName']);
            $billingAddress->setLastname($additionalData['invoicingAddress']['lastName']);
        }

        $billingAddress->setStreet([$additionalData['invoicingAddress']['address1'], $additionalData['invoicingAddress']['address2']]);
        $billingAddress->setCity($additionalData['invoicingAddress']['city']);
        $billingAddress->setPostcode($additionalData['invoicingAddress']['zip']);
        $billingAddress->setCountryId($additionalData['invoicingAddress']['country']);

        // @todo fix this when phone number is available
        // We don't have customer phone number, so we add dummy here
        // After order is paid it will be updated by status update
        $billingAddress->setTelephone('010123123');

        return $billingAddress;
    }

    /**
     * @param $orderId int|string
     * @param $order Quote|CartInterface|Order|OrderInterface
     * @return void
     * @throws AlreadyExistsException
     */
    public function saveOrderCreated($orderId, $order)
    {
        $purchaseId = $order->getPayment()->getAdditionalInformation(PaymentDetailsInterface::PURCHASE_DATA)['purchaseId'];
        // A retry that reused an already placed order may find its mapping in place
        if ((int)$this->avardaOrderRepository->getByPurchaseId($purchaseId)->getOrderId() === (int)$orderId) {
            return;
        }
        $this->avardaOrderRepository->save($purchaseId, $orderId);
    }

    /**
     * @param string $email
     * @param array $additionalData
     * @return string
     */
    public function checkEmail($email, $additionalData)
    {
        if (!$email) {
            $email = $additionalData['email'];
        }

        return $email;
    }

    /**
     * Validate that frontend purchaseId matches purchaseId saved in quote
     *
     * @param CartInterface|Quote $quote
     * @param mixed $data The decoded form data of the Avarda checkout, if the request had any
     * @throws LocalizedException
     */
    public function validatePurchase(CartInterface $quote, mixed $data): bool
    {
        $purchaseId = $quote->getPayment()
            ->getAdditionalInformation(PaymentDetailsInterface::PURCHASE_DATA)['purchaseId'] ?? '';
        // A placement without the form data names no purchase, so the purchase of the cart is validated
        $requestedPurchaseId = $data['purchaseId'] ?? $purchaseId;
        if ($purchaseId == '' || $purchaseId != $requestedPurchaseId) {
            $this->resyncPurchase($quote, $requestedPurchaseId);
        }

        // The customer has confirmed the amount Avarda shows, so nothing collected from here on may be
        // synced there by the totals plugin; the quote is compared against that amount instead
        $this->orderPlacementState->start();

        $purchaseTotal = $this->fetchPurchaseTotal($quote);
        $this->restoreMissingShippingRate($quote);

        $quote->setTotalsCollectedFlag(false);
        $quote->collectTotals();

        // A Completed purchase holds a fixed amount at Avarda, so it cannot be re-synced
        // to a changed cart total (the ZeroAmount poisoning case). Renew it and refuse
        // this placement before the updateItems below would overwrite synced_total and
        // hide the mismatch.
        $state = $this->paymentDataHelper->getState($quote->getPayment());
        if ($this->purchaseStateHelper->isComplete($state)
            && $this->paymentDataHelper->syncedTotalMismatches($quote)
        ) {
            $this->quotePaymentManagement->initializePurchase($quote);
            throw new PaymentException(
                __('Your order total has changed. Please refresh the page and complete your payment again.')
            );
        }

        // A quote that moved since the customer confirmed the amount (for example a shipping row that
        // stopped resolving) must not be re-synced downwards by the updateItems below
        if ($purchaseTotal !== null
            && !$this->paymentDataHelper->isSameAmount($purchaseTotal, (float)$quote->getGrandTotal())
        ) {
            $this->logger->critical(sprintf(
                'Avarda place order refused: quote %s total %s does not match the purchase total at Avarda %s',
                (string)$quote->getId(),
                (string)$quote->getGrandTotal(),
                (string)$purchaseTotal
            ));

            throw new PaymentException(
                __('Your order total has changed. Please refresh the page and complete your payment again.')
            );
        }

        $this->quotePaymentManagement->updateItems($quote);

        return true;
    }

    /**
     * A failed status call must not break the placement by itself, so the total is null then.
     *
     * @param CartInterface|Quote $quote
     */
    public function fetchPurchaseTotal($quote): ?float
    {
        try {
            $this->quotePaymentManagement->updatePurchaseStatus($quote);
        } catch (Exception $e) {
            $this->logger->error(sprintf(
                'Avarda place order: purchase status of quote %s could not be fetched: %s',
                (string)$quote->getId(),
                $e->getMessage()
            ));

            return null;
        }

        $payment = $quote->getPayment();
        $purchaseTotal = $this->paymentDataHelper->getPurchaseTotal($payment);
        $this->paymentDataHelper->forgetPurchaseTotal($payment);

        return $purchaseTotal;
    }

    /**
     * Without the stored rate the selected method collects to zero shipping.
     *
     * In-store pickup is skipped because its rate is provided by InStorePickup independent of the
     * address and core re-collects it during placement anyway, so the check would only produce a
     * spurious warning.
     *
     * @param CartInterface|Quote $quote
     */
    public function restoreMissingShippingRate($quote): void
    {
        if ($quote->isVirtual()) {
            return;
        }

        $shippingAddress = $quote->getShippingAddress();
        $shippingMethod = (string)$shippingAddress->getShippingMethod();
        if ($shippingMethod === ''
            || $shippingMethod === InStorePickup::DELIVERY_METHOD
            || $this->paymentDataHelper->hasStoredRate($shippingAddress)
        ) {
            return;
        }

        $this->logger->warning(sprintf(
            'Avarda place order: quote %s shipping method %s has no stored rate, re-collecting rates',
            (string)$quote->getId(),
            $shippingMethod
        ));
        $shippingAddress->setCollectShippingRates(true);
    }

    /**
     * A concurrent initialization can leave the quote payment holding a different purchase.
     *
     * @param $quote Quote|CartInterface
     * @param $purchaseId string
     * @throws LocalizedException
     */
    protected function resyncPurchase($quote, $purchaseId)
    {
        $paymentQueue = null;
        if ($purchaseId) {
            try {
                $paymentQueue = $this->paymentQueueRepository->get($purchaseId);
            } catch (NoSuchEntityException $e) {
                $paymentQueue = null;
            }
        }

        if ($paymentQueue === null
            || (int)$paymentQueue->getQuoteId() !== (int)$quote->getId()
            || $paymentQueue->getIsProcessed()
        ) {
            throw new LocalizedException(__('Validation error, please refresh page and try again'));
        }

        $payment = $quote->getPayment();
        $purchaseData = $payment->getAdditionalInformation(PaymentDetailsInterface::PURCHASE_DATA) ?: [];
        $purchaseData['purchaseId'] = $purchaseId;
        if ($paymentQueue->getJwt()) {
            $purchaseData['jwt'] = $paymentQueue->getJwt();
        }
        unset($purchaseData['renew']);
        $payment->setAdditionalInformation(PaymentDetailsInterface::PURCHASE_DATA, $purchaseData);
        // The paid purchase wins even over a newer one, so bypass the save guard
        $payment->setData('avarda_purchase_resync', true);
        $payment->save();
    }
}
