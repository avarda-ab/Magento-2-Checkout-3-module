<?php
/**
 * @copyright Copyright © Avarda. All rights reserved.
 * @package   Avarda_Checkout3
 */

namespace Avarda\Checkout3\Model;

use Avarda\Checkout3\Api\Data\PaymentDetailsInterface;
use Avarda\Checkout3\Api\Data\PaymentQueueInterfaceFactory;
use Avarda\Checkout3\Api\ItemManagementInterface;
use Avarda\Checkout3\Api\ItemStorageInterface;
use Avarda\Checkout3\Api\OrphanPurchaseResolverInterface;
use Avarda\Checkout3\Api\PaymentQueueRepositoryInterface;
use Avarda\Checkout3\Api\QuotePaymentManagementInterface;
use Avarda\Checkout3\Exception\PurchaseUnverifiedException;
use Avarda\Checkout3\Helper\PaymentData;
use Avarda\Checkout3\Helper\PaymentMethod;
use Avarda\Checkout3\Helper\PurchaseState;
use Exception;
use Magento\Framework\Exception\AlreadyExistsException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Exception\NotFoundException;
use Magento\Framework\Exception\PaymentException;
use Magento\Framework\Message\ManagerInterface;
use Magento\Payment\Gateway\Command\CommandException;
use Magento\Payment\Gateway\Command\CommandPoolInterface;
use Magento\Payment\Gateway\Data\PaymentDataObjectFactoryInterface;
use Magento\Payment\Model\InfoInterface;
use Magento\Payment\Model\Method\AbstractMethod;
use Magento\Quote\Api\CartManagementInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\AddressFactory;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Email\Sender\OrderSender;
use Magento\Sales\Model\Order\Payment\Transaction;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\ResourceModel\Order\Status\CollectionFactory;
use Magento\Sales\Model\Spi\OrderResourceInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * @see QuotePaymentManagementInterface
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
class QuotePaymentManagement implements QuotePaymentManagementInterface
{
    public const ERROR_QUOTE_MISSING_PURCHASE = 'Cart ID %cart_id does not have an active Avarda payment.';

    protected ItemManagementInterface $itemManagement;
    protected ItemStorageInterface $itemStorage;
    protected PaymentData $paymentDataHelper;
    protected PurchaseState $purchaseStateHelper;
    protected AlternativeApi $alternativeApiHelper;
    protected CommandPoolInterface $commandPool;
    protected PaymentDataObjectFactoryInterface $paymentDataObjectFactory;
    protected CartRepositoryInterface $quoteRepository;
    protected PaymentQueueRepositoryInterface $paymentQueueRepository;
    protected PaymentQueueInterfaceFactory $paymentQueueFactory;
    protected CartManagementInterface $cartManagement;
    protected ?CartInterface $quote = null;
    protected OrderSender $orderSender;
    protected OrderRepositoryInterface $orderRepository;
    protected CollectionFactory $statusCollectionFactory;
    protected OrderResourceInterface $orderResource;
    protected OrderFactory $orderFactory;
    protected AddressFactory $addressFactory;
    protected ManagerInterface $messageManager;
    protected QuoteLock $quoteLock;
    protected OrphanPurchaseResolverInterface $orphanPurchaseResolver;
    protected LoggerInterface $logger;

    public function __construct(
        ItemManagementInterface $itemManagement,
        ItemStorageInterface $itemStorage,
        PaymentData $paymentDataHelper,
        PurchaseState $purchaseStateHelper,
        AlternativeApi $alternativeApiHelper,
        CommandPoolInterface $commandPool,
        PaymentDataObjectFactoryInterface $paymentDataObjectFactory,
        CartRepositoryInterface $quoteRepository,
        PaymentQueueRepositoryInterface $paymentQueueRepository,
        PaymentQueueInterfaceFactory $paymentQueueFactory,
        CartManagementInterface $cartManagement,
        OrderSender $orderSender,
        OrderRepositoryInterface $orderRepository,
        CollectionFactory $statusCollectionFactory,
        OrderResourceInterface $orderResource,
        OrderFactory $orderFactory,
        AddressFactory $addressFactory,
        ManagerInterface $messageManager,
        QuoteLock $quoteLock,
        OrphanPurchaseResolverInterface $orphanPurchaseResolver,
        LoggerInterface $logger,
    ) {
        $this->itemManagement = $itemManagement;
        $this->itemStorage = $itemStorage;
        $this->paymentDataHelper = $paymentDataHelper;
        $this->purchaseStateHelper = $purchaseStateHelper;
        $this->alternativeApiHelper = $alternativeApiHelper;
        $this->commandPool = $commandPool;
        $this->paymentDataObjectFactory = $paymentDataObjectFactory;
        $this->quoteRepository = $quoteRepository;
        $this->paymentQueueRepository = $paymentQueueRepository;
        $this->paymentQueueFactory = $paymentQueueFactory;
        $this->cartManagement = $cartManagement;
        $this->orderSender = $orderSender;
        $this->orderRepository = $orderRepository;
        $this->statusCollectionFactory = $statusCollectionFactory;
        $this->orderResource = $orderResource;
        $this->orderFactory = $orderFactory;
        $this->addressFactory = $addressFactory;
        $this->messageManager = $messageManager;
        $this->quoteLock = $quoteLock;
        $this->orphanPurchaseResolver = $orphanPurchaseResolver;
        $this->logger = $logger;
    }

    /**
     * {@inheritdoc}
     */
    public function getPurchaseData($cartId, $renew = false)
    {
        $quote = $this->getQuote($cartId);
        $locked = $this->quoteLock->lock($quote->getId());
        try {
            // Re-read inside the lock so a concurrently initialized purchase is reused
            $this->reloadPayment($quote);
            $purchaseData = $this->paymentDataHelper->getPurchaseData(
                $quote->getPayment()
            );

            if (isset($purchaseData['renew']) && $purchaseData['renew']) {
                $renew = true;
            }

            // A purchase is only accessible with the credential scope it was created under
            if (!$renew && isset($purchaseData['storeId'], $purchaseData['useAltApi'])
                && ((int)$purchaseData['storeId'] !== (int)$quote->getStoreId()
                    || (bool)$purchaseData['useAltApi'] !== $this->alternativeApiHelper->isUsedForQuote($quote))
            ) {
                $renew = true;
            }

            if (!$renew && $purchaseData && count($purchaseData) > 0) {
                $this->updateOnlyPaymentStatus($quote);
                $paymentState = $this->paymentDataHelper->getState($quote->getPayment());
                if ($this->isRenewRequired($quote, $purchaseData, $paymentState)) {
                    $renew = true;
                }
            }

            if (!$purchaseData || $renew) {
                // We have to manually collect totals to populate the item storage
                $quote->collectTotals();
                $purchaseData = $this->doInitializePurchase($quote);
            }

            return $purchaseData;
        } finally {
            if ($locked) {
                $this->quoteLock->unlock($quote->getId());
            }
        }
    }

    /**
     * {@inheritdoc}
     *
     * @return array
     * @throws LocalizedException
     */
    public function initializePurchase(CartInterface $quote)
    {
        $locked = $this->quoteLock->lock($quote->getId());
        try {
            $purchaseData = $this->paymentDataHelper->getPurchaseData($quote->getPayment());
            $knownPurchaseId = $purchaseData['purchaseId'] ?? null;

            $this->reloadPayment($quote);
            $freshData = $this->paymentDataHelper->getPurchaseData($quote->getPayment());
            $freshPurchaseId = $freshData['purchaseId'] ?? null;
            // A concurrent request initialized a new purchase while we waited for the lock
            if ($freshPurchaseId && $freshPurchaseId !== $knownPurchaseId && empty($freshData['renew'])) {
                return $freshData;
            }

            return $this->doInitializePurchase($quote);
        } finally {
            if ($locked) {
                $this->quoteLock->unlock($quote->getId());
            }
        }
    }

    /**
     * Other modules plug in here to renew a purchase that changes made in Magento have made outdated.
     */
    public function isRenewRequired(CartInterface $quote, array $purchaseData, string $paymentState): bool
    {
        return $this->purchaseStateHelper->isComplete($paymentState)
            || $this->purchaseStateHelper->isDead($paymentState);
    }

    /**
     * @param CartInterface|Quote $quote
     * @return array
     * @throws LocalizedException
     */
    protected function doInitializePurchase(CartInterface $quote)
    {
        $addressesCleared = false;
        $this->reserveOrderId($quote);

        try {
            $this->executeCommand('avarda_initialize_payment', $quote);
        } catch (Exception $e) {
            $this->logger->error($e);
            $this->initializeWithClearedAddress($quote, $e);
            $addressesCleared = true;
        }

        /**
         * The initialize response was saved to the payment additional information
         * @see \Avarda\Checkout3\Gateway\Response\InitializePaymentHandler
         */
        $purchaseData = $this->paymentDataHelper->getPurchaseData($quote->getPayment());
        // Stamp the credential scope so a later store view or alternative-API switch is detected
        $purchaseData['storeId'] = (int)$quote->getStoreId();
        $purchaseData['useAltApi'] = $this->alternativeApiHelper->isUsedForQuote($quote);
        $quote->getPayment()->setAdditionalInformation(
            PaymentDetailsInterface::PURCHASE_DATA,
            $purchaseData
        );
        // The old purchase's state would read as dead until the next status update
        $quote->getPayment()->setAdditionalInformation(
            PaymentData::STATE,
            PurchaseState::INITIALIZED
        );

        // The queue row must exist before the payment save so the save guard sees this purchase as newest
        $paymentQueue = $this->paymentQueueFactory->create();
        $paymentQueue->setPurchaseId($purchaseData['purchaseId']);
        $paymentQueue->setJwt($purchaseData['jwt']);
        $paymentQueue->setExpires(strtotime($purchaseData['expiredUtc']));
        $paymentQueue->setQuoteId($quote->getId());
        try {
            $this->paymentQueueRepository->save($paymentQueue);
        } catch (AlreadyExistsException $e) {
            // A concurrent initialization may already have queued the same purchase
        }

        if ($addressesCleared) {
            $quote->save();
        } else {
            $this->savePurchase($quote);
        }

        return $purchaseData;
    }

    /**
     * Invalid address data can make the initialization fail, so it is retried without the phone, city and
     * postcode. Other modules plug in here when their checkout must keep the address the customer entered,
     * and the failure is passed so they can tell an address Avarda rejected from an outage.
     *
     * @param CartInterface|Quote $quote
     * @throws NotFoundException
     * @throws CommandException
     */
    public function initializeWithClearedAddress(CartInterface $quote, ?Throwable $previous = null): void
    {
        $emptyAddress = $this->addressFactory->create();
        $emptyAddress->setTelephone('');
        $emptyAddress->setCity('');
        $emptyAddress->setPostcode('');
        $quote->setBillingAddress($emptyAddress);
        $quote->setShippingAddress($emptyAddress);
        $this->executeCommand('avarda_initialize_payment', $quote);
        $this->messageManager->addWarningMessage(
            __('Address data was invalid, so it was cleared. Please check your saved address.')
        );
    }

    /**
     * Saving the whole quote would overwrite an address that a concurrent shipping save stored meanwhile.
     *
     * @param CartInterface|Quote $quote
     * @throws Exception
     */
    public function savePurchase(CartInterface $quote): void
    {
        $quote->getPayment()->save();

        if (!$quote->dataHasChangedFor('reserved_order_id')) {
            return;
        }

        // Saving a reloaded quote for this one column would re-save its items and dispatch its save events
        $resource = $quote->getResource();
        $resource->getConnection()->update(
            $resource->getMainTable(),
            ['reserved_order_id' => $quote->getReservedOrderId()],
            [$resource->getIdFieldName() . ' = ?' => (int)$quote->getId()]
        );
    }

    /**
     * A renewal on an already ordered quote keeps the placed order's increment id as the
     * OrderReference sent to Avarda, instead of reserving a new id that matches no order.
     *
     * @param CartInterface|Quote $quote
     */
    protected function reserveOrderId(CartInterface $quote): void
    {
        if ($quote->getId() && !$quote->getIsActive()) {
            $order = $this->orphanPurchaseResolver->findPendingOrderForQuote((int)$quote->getId());
            if ($order !== null) {
                $quote->setReservedOrderId($order->getIncrementId());
                return;
            }
        }

        $quote->reserveOrderId();
    }

    /**
     * @param CartInterface|Quote $quote
     * @return void
     */
    protected function reloadPayment(CartInterface $quote)
    {
        $payment = $quote->getPayment();
        if ($payment->getId()) {
            $payment->getResource()->load($payment, $payment->getId());
        }
    }

    /**
     * {@inheritdoc}
     */
    public function getItemDetailsList($cartId)
    {
        $quote = $this->getQuote($cartId);
        $this->itemStorage->setItems($quote->getItems());
        return $this->itemManagement->getItemDetailsList();
    }

    /**
     * {@inheritdoc}
     */
    public function updateItems(CartInterface $quote)
    {
        $this->executeCommand('avarda_update_items', $quote);
    }

    /**
     * {@inheritdoc}
     */
    public function updateDeliveryAddress(CartInterface $quote)
    {
        $this->executeCommand('update_delivery_address', $quote);
    }

    /**
     * {@inheritdoc}
     */
    public function setQuoteIsActive($cartId, $isActive)
    {
        $quote = $this->getQuote($cartId);
        try {
            $this->isAvardaPayment($quote);
        } catch (PaymentException $e) {
            // isAvardaPayment check fails if payment method is something else than avarda
            $quote->getPayment()->setMethod('')->save();
            $this->isAvardaPayment($quote);
        }
        if ($quote->getIsActive() !== $isActive) {
            $quote->setIsActive($isActive);
            $quote->save();
        }
    }

    /**
     * {@inheritdoc}
     */
    public function updatePaymentStatus($cartId)
    {
        if ($cartId instanceof CartInterface) {
            $quote = $cartId;
        } else {
            $quote = $this->getQuote($cartId);
        }
        $this->isAvardaPayment($quote);
        $this->executeCommand('avarda_get_payment_status', $quote);
    }

    /**
     * {@inheritdoc}
     */
    public function updateOnlyPaymentStatus($quote)
    {
        if (!$quote instanceof CartInterface) {
            $quote = $this->getQuote($quote);
        }
        $this->isAvardaPayment($quote);
        $this->executeCommand('avarda_get_only_status', $quote);
    }

    /**
     * {@inheritdoc}
     */
    public function updatePurchaseStatus(CartInterface $quote)
    {
        $this->isAvardaPayment($quote);
        $this->executeCommand('avarda_get_purchase_status', $quote);
    }

    /**
     * {@inheritdoc}
     */
    public function updateOrderPaymentStatus($order)
    {
        $this->executeCommand('avarda_update_order_status', $order);
    }

    /**
     * {@inheritdoc}
     */
    public function updateOnlyOrderPaymentStatus($order)
    {
        $this->executeCommand('avarda_get_only_status', $order);
    }

    /**
     * @param OrderInterface|Order $order
     * @return void
     * @throws PaymentException
     * @throws LocalizedException
     * @throws NoSuchEntityException
     */
    public function finalizeOrder($order)
    {
        $state = $this->paymentDataHelper->getState($order->getPayment());
        if (!$this->purchaseStateHelper->isComplete($state)) {
            throw new PaymentException(__('Payment status is not Completed'));
        }

        // A ZeroAmount purchase only completes for a fully-covered (zero) cart. If the
        // order total is non-zero but Avarda reported ZeroAmount, the purchase does not
        // actually cover the order, so refuse to accept it as paid.
        if ($order->getBaseGrandTotal() > 0.0001
            && $order->getPayment()->getMethod() === PaymentMethod::$codes[PaymentMethod::ZERO_AMOUNT]
        ) {
            throw new PaymentException(
                __('Order total does not match the completed zero-amount Avarda purchase.')
            );
        }

        $probe = $this->assertPurchaseCoversOrder($order);

        $purchaseData = $this->paymentDataHelper->getPurchaseData(
            $order->getPayment()
        );
        $paymentQueue = $this->paymentQueueRepository->get($purchaseData['purchaseId']);
        if (!$paymentQueue->getIsProcessed()) {
            $paymentQueue->setIsProcessed(1);
            $this->paymentQueueRepository->save($paymentQueue);
        }

        /** @var AbstractMethod $method */
        $method = $order->getPayment()->getMethodInstance();
        $newStatus = $method->getConfigData('order_status');
        if ($order->getState() == Order::STATE_PENDING_PAYMENT) {
            $order->setState($this->getState($newStatus));
            $order->setStatus($newStatus);
            $order->addCommentToStatusHistory(__('Payment has been accepted.'));
            $this->recordOverpayment($order, $probe);

            $payment = $order->getPayment();
            $payment->setBaseAmountAuthorized($order->getBaseTotalDue());
            $payment->setAmountAuthorized($order->getTotalDue());
            $payment->setTransactionId($purchaseData['purchaseId'])
                ->setIsTransactionClosed(0);
            $payment->addTransaction(Transaction::TYPE_AUTH);

            $this->orderRepository->save($order);
        }

        // Reload order object from db to avoid sending duplicate email
        $orderResource = $this->orderFactory->create();
        $this->orderResource->load($orderResource, $order->getId());
        if (!$orderResource->getEmailSent()) {
            $this->orderSender->send($order);
        }
    }

    /**
     * The purchase is read into a detached payment copy, so its total never sticks to the saved payment.
     * Callers cancel the order as unpaid on a PaymentException, so only a confirmed shortfall is one: a
     * failed status call is thrown as it is, and a response without the total or currency as unverified.
     * A purchase above the order total still covers it, and the returned copy tells by how much.
     *
     * @param OrderInterface|Order $order
     * @throws PaymentException
     * @throws PurchaseUnverifiedException
     * @throws NotFoundException
     * @throws CommandException
     */
    public function assertPurchaseCoversOrder(OrderInterface $order): InfoInterface
    {
        $probe = clone $order->getPayment();
        $this->commandPool->get('avarda_get_purchase_status')->execute([
            'payment' => $this->paymentDataObjectFactory->create($probe),
            'amount' => $order->getGrandTotal(),
        ]);

        $purchaseId = (string)$this->paymentDataHelper->getPurchaseId($probe);
        $purchaseTotal = $this->paymentDataHelper->getPurchaseTotal($probe);
        $purchaseCurrency = (string)$probe->getAdditionalInformation(PaymentData::PURCHASE_CURRENCY);
        if ($purchaseTotal === null || $purchaseCurrency === '') {
            $this->recordFinalizeRefusal($order, (string)__(
                'Avarda payment confirmation was refused: Avarda did not report the total or currency of'
                . ' purchase %1, so it could not be verified against the order total.',
                $purchaseId
            ));

            throw new PurchaseUnverifiedException(__('The total of the Avarda purchase could not be verified.'));
        }

        if ($this->paymentDataHelper->purchaseTotalCoversOrder($probe, $order)) {
            return $probe;
        }

        $this->recordFinalizeRefusal($order, (string)__(
            'Avarda payment confirmation was refused: the total of purchase %1 (%2) does not match the order'
            . ' total (%3).',
            $purchaseId,
            $this->formatAmount($purchaseTotal, $purchaseCurrency),
            $this->formatAmount((float)$order->getGrandTotal(), (string)$order->getOrderCurrencyCode())
        ));

        throw new PaymentException(__('Order total does not match the completed Avarda purchase.'));
    }

    /**
     * Refusing an overpaid purchase would cancel an order the customer paid in full, so it is accepted and
     * the difference is left for the merchant to settle.
     *
     * @param OrderInterface|Order $order
     */
    public function recordOverpayment(OrderInterface $order, InfoInterface $probe): void
    {
        if (!$this->paymentDataHelper->purchaseTotalExceedsOrder($probe, $order)) {
            return;
        }

        $comment = (string)__(
            'Avarda purchase %1 total (%2) is higher than the order total (%3). The order was accepted as paid.',
            (string)$this->paymentDataHelper->getPurchaseId($probe),
            $this->formatAmount(
                (float)$this->paymentDataHelper->getPurchaseTotal($probe),
                (string)$probe->getAdditionalInformation(PaymentData::PURCHASE_CURRENCY)
            ),
            $this->formatAmount((float)$order->getGrandTotal(), (string)$order->getOrderCurrencyCode())
        );
        $this->logger->warning(sprintf('Avarda order %s: %s', $order->getIncrementId(), $comment));
        $order->addCommentToStatusHistory($comment);
    }

    public function formatAmount(float $amount, string $currency): string
    {
        return number_format($amount, 2, '.', '') . ' ' . $currency;
    }

    /**
     * The completion cron retries a refused order on every run, so the refusal is logged and commented
     * once. An order that is no longer pending was accepted or cancelled before and keeps its history.
     *
     * @param OrderInterface|Order $order
     */
    public function recordFinalizeRefusal(OrderInterface $order, string $comment): void
    {
        if ($order->getState() !== Order::STATE_PENDING_PAYMENT) {
            return;
        }

        foreach ($order->getStatusHistories() ?? [] as $history) {
            if ($history->getComment() === $comment) {
                return;
            }
        }

        $this->logger->critical(sprintf('Avarda order %s: %s', $order->getIncrementId(), $comment));
        try {
            $order->addCommentToStatusHistory($comment);
            $this->orderRepository->save($order);
        } catch (Exception $e) {
            $this->logger->error(sprintf(
                'Avarda order %s refusal comment could not be saved: %s',
                $order->getIncrementId(),
                $e->getMessage()
            ));
        }
    }

    /**
     * {@inheritdoc}
     */
    public function getQuoteIdByPurchaseId($purchaseId)
    {
        $paymentQueue = $this->paymentQueueRepository->get($purchaseId);
        if ($paymentQueue->getQuoteId() === null) {
            throw new PaymentException(__('No cart linked with purchase ID "%purchase_id"', [
                'purchase_id' => $purchaseId
            ]));
        }

        $payment = $this->getQuote($paymentQueue->getQuoteId())->getPayment();
        if (!$this->paymentDataHelper->getPurchaseData($payment)
            || $this->paymentDataHelper->getPurchaseData($payment)['purchaseId'] !== $purchaseId
        ) {
            // sometimes initialization is done multiple times and sometimes wrong one is left for quote payment
            // when customer is going to pay and so the validation fails. This is mostly fixed,
            // but just to make sure this is left here
            $purchaseData = $payment->getAdditionalInformation(PaymentDetailsInterface::PURCHASE_DATA);
            $purchaseData['purchaseId'] = $purchaseId;
            $payment->setAdditionalInformation(PaymentDetailsInterface::PURCHASE_DATA, $purchaseData);
            $payment->save();
        }

        return $paymentQueue->getQuoteId();
    }

    /**
     * @param string $commandCode
     * @param CartInterface|Quote|OrderInterface $quote
     * @return void
     * @throws NotFoundException
     * @throws CommandException
     */
    protected function executeCommand($commandCode, $quote)
    {
        $arguments['amount'] = $quote->getGrandTotal();

        /** @var InfoInterface|null $payment */
        $payment = $quote->getPayment();
        if ($payment instanceof InfoInterface) {
            $arguments['payment'] = $this->paymentDataObjectFactory
                ->create($payment);
        }

        $this->commandPool->get($commandCode)
            ->execute($arguments);

        // Remember the total last pushed to Avarda so a later divergence (cart changed
        // after the purchase was synced or completed) can be caught before order placement.
        if ($payment instanceof InfoInterface
            && in_array($commandCode, ['avarda_initialize_payment', 'avarda_update_items'], true)
        ) {
            $payment->setAdditionalInformation(PaymentData::SYNCED_TOTAL, $arguments['amount']);
        }
    }

    /**
     * @param int $cartId
     * @return CartInterface|Quote
     * @throws NoSuchEntityException
     */
    public function getQuote($cartId)
    {
        if (!isset($this->quote) || $this->quote->getId() !== $cartId) {
            $this->quote = $this->quoteRepository->get($cartId);
        }

        return $this->quote;
    }

    /**
     * @param CartInterface|Quote $quote
     * @return void
     * @throws PaymentException
     */
    protected function isAvardaPayment(CartInterface $quote)
    {
        if (!$this->paymentDataHelper->isAvardaPayment($quote->getPayment())) {
            throw new PaymentException(__(self::ERROR_QUOTE_MISSING_PURCHASE, [
                'cart_id' => $quote->getId()
            ]));
        }
    }

    /**
     * @param string|null $status
     * @return string|null
     */
    private function getState($status)
    {
        $collection = $this->statusCollectionFactory->create()->joinStates();
        $status = $collection->addAttributeToFilter('main_table.status', $status)->getFirstItem();
        return $status->getState();
    }
}
