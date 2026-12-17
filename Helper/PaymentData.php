<?php
/**
 * @copyright Copyright © Avarda. All rights reserved.
 * @package   Avarda_Checkout3
 */

namespace Avarda\Checkout3\Helper;

use Avarda\Checkout3\Api\Data\PaymentDetailsInterface;
use Avarda\Checkout3\Model\Ui\ConfigProviderBase;
use Exception;
use Magento\Payment\Model\InfoInterface;
use Magento\Payment\Model\Method\Free;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Quote\Model\Quote\Address;
use Magento\Sales\Api\Data\OrderInterface;

class PaymentData
{
    public const STATE = 'state';
    public const SYNCED_TOTAL = 'synced_total';
    public const PURCHASE_TOTAL = 'purchase_total';
    public const PURCHASE_CURRENCY = 'purchase_currency';

    // The purchase is built from the unrounded cart total while the order stores four decimals, so the two
    // can round to neighbouring cents
    public const PURCHASE_TOTAL_TOLERANCE_CENTS = 1;

    /**
     * Get purchase from payment info
     *
     * @param InfoInterface $payment
     * @return string|bool
     */
    public function getPurchaseData(InfoInterface $payment)
    {
        $additionalInformation = $payment->getAdditionalInformation();
        if (is_array($additionalInformation) &&
            array_key_exists(
                PaymentDetailsInterface::PURCHASE_DATA,
                $additionalInformation
            )
        ) {
            return $additionalInformation[PaymentDetailsInterface::PURCHASE_DATA];
        }

        return false;
    }

    public function getPurchaseId(InfoInterface $payment): ?string
    {
        $purchaseData = $this->getPurchaseData($payment);

        return is_array($purchaseData) && !empty($purchaseData['purchaseId'])
            ? (string)$purchaseData['purchaseId']
            : null;
    }

    /**
     * Get state from payment info
     *
     * @param InfoInterface $payment
     * @return string
     */
    public function getState(InfoInterface $payment)
    {
        $additionalInformation = $payment->getAdditionalInformation();
        if (is_array($additionalInformation) &&
            array_key_exists(self::STATE, $additionalInformation)
        ) {
            $state = $additionalInformation[self::STATE];
            if (!in_array($state, PurchaseState::$states)) {
                return PurchaseState::UNKNOWN;
            }

            return $state;
        }

        return PurchaseState::OUTDATED;
    }

    /**
     * Get the total last synced to Avarda from payment info
     *
     * @param InfoInterface $payment
     * @return float|null
     */
    public function getSyncedTotal(InfoInterface $payment)
    {
        return $this->getFloat($payment, self::SYNCED_TOTAL);
    }

    public function getPurchaseTotal(InfoInterface $payment): ?float
    {
        return $this->getFloat($payment, self::PURCHASE_TOTAL);
    }

    /**
     * The purchase total is transient probe data that must not stick to a saved payment.
     */
    public function forgetPurchaseTotal(InfoInterface $payment): void
    {
        $additionalInformation = $payment->getAdditionalInformation();
        if (!is_array($additionalInformation)) {
            return;
        }

        unset(
            $additionalInformation[self::PURCHASE_TOTAL],
            $additionalInformation[self::PURCHASE_CURRENCY]
        );
        $payment->setAdditionalInformation($additionalInformation);
    }

    /**
     * Compares the amounts as cents.
     *
     * The rounding row makes the purchase equal the grand total in cents, while the grand total
     * itself can carry sub-cent digits.
     */
    public function isSameAmount(float $purchaseTotal, float $grandTotal): bool
    {
        return (int)round($purchaseTotal * 100) === (int)round($grandTotal * 100);
    }

    /**
     * The purchase total minus the order grand total in cents, from the total and currency the purchase status
     * command left on the payment. Null when the two cannot be compared.
     */
    public function getPurchaseTotalDifference(InfoInterface $payment, OrderInterface $order): ?int
    {
        $total = $this->getPurchaseTotal($payment);
        $currency = (string)$payment->getAdditionalInformation(self::PURCHASE_CURRENCY);
        if ($total === null
            || $currency === ''
            || strcasecmp($currency, (string)$order->getOrderCurrencyCode()) !== 0
        ) {
            return null;
        }

        return (int)round($total * 100) - (int)round((float)$order->getGrandTotal() * 100);
    }

    public function purchaseTotalCoversOrder(InfoInterface $payment, OrderInterface $order): bool
    {
        $difference = $this->getPurchaseTotalDifference($payment, $order);

        return $difference !== null && $difference >= -self::PURCHASE_TOTAL_TOLERANCE_CENTS;
    }

    public function purchaseTotalMatchesOrder(InfoInterface $payment, OrderInterface $order): bool
    {
        $difference = $this->getPurchaseTotalDifference($payment, $order);

        return $difference !== null && abs($difference) <= self::PURCHASE_TOTAL_TOLERANCE_CENTS;
    }

    public function purchaseTotalExceedsOrder(InfoInterface $payment, OrderInterface $order): bool
    {
        $difference = $this->getPurchaseTotalDifference($payment, $order);

        return $difference !== null && $difference > self::PURCHASE_TOTAL_TOLERANCE_CENTS;
    }

    /**
     * Whether the selected shipping method still has a stored rate; false when no method is selected.
     */
    public function hasStoredRate(Address $address): bool
    {
        $shippingMethod = (string)$address->getShippingMethod();
        if ($shippingMethod === '') {
            return false;
        }

        foreach ($address->getAllShippingRates() as $rate) {
            if ($rate->getCode() === $shippingMethod) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if the quote grand total no longer matches the amount last synced to Avarda
     *
     * @param CartInterface $quote
     * @return bool
     */
    public function syncedTotalMismatches(CartInterface $quote)
    {
        $payment = $quote->getPayment();
        $syncedTotal = $this->getSyncedTotal($payment);
        if ($syncedTotal !== null) {
            // Compare in the same (store) currency the amount was sent to Avarda in.
            return abs($syncedTotal - (float)$quote->getGrandTotal()) >= 0.0001;
        }

        // Legacy quotes that predate synced_total: fall back to the zero-amount heuristic.
        return $payment->getMethod() === PaymentMethod::$codes[PaymentMethod::ZERO_AMOUNT]
            && $quote->getBaseGrandTotal() >= 0.0001;
    }

    /**
     * Check if payment is an Avarda Checkout3, simply by searching for the purchase and payment method
     *
     * @param InfoInterface|OrderPaymentInterface $payment
     * @return bool
     */
    public function isAvardaPayment(InfoInterface $payment)
    {
        $paymentCode = '';
        try {
            $paymentCode = $payment->getMethod();
        } catch (\Exception $e) {
            // pass
        }

        $purchaseData = $this->getPurchaseData($payment);

        return $purchaseData && count($purchaseData)>=1 && (
            !$paymentCode ||
            strpos($paymentCode, 'avarda_checkout3') !== false ||
            // free method is automatically set in checkout, but it will be changed to avarda zero_sum on status update
            $paymentCode == Free::PAYMENT_METHOD_FREE_CODE
        );
    }

    /**
     * The checkout places its orders with the generic method, which the status update later replaces
     * with the method the customer paid with.
     */
    public function isAvardaMethod(string $methodCode): bool
    {
        return $methodCode === ConfigProviderBase::CODE || in_array($methodCode, PaymentMethod::$codes, true);
    }

    /**
     * Generate a GUID v4 transaction ID
     *
     * @see http://php.net/manual/en/function.com-create-guid.php
     * @return string
     */
    public function getTransactionId()
    {
        return sprintf(
            '%04X%04X-%04X-%04X-%04X-%04X%04X%04X',
            mt_rand(0, 65535),
            mt_rand(0, 65535),
            mt_rand(0, 65535),
            mt_rand(16384, 20479),
            mt_rand(32768, 49151),
            mt_rand(0, 65535),
            mt_rand(0, 65535),
            mt_rand(0, 65535)
        );
    }

    protected function getFloat(InfoInterface $payment, string $key): ?float
    {
        $additionalInformation = $payment->getAdditionalInformation();
        if (is_array($additionalInformation) &&
            array_key_exists($key, $additionalInformation) &&
            $additionalInformation[$key] !== null
        ) {
            return (float)$additionalInformation[$key];
        }

        return null;
    }
}
