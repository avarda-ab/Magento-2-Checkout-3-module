<?php
/**
 * @copyright Copyright © Avarda. All rights reserved.
 * @package   Avarda_Checkout3
 */

namespace Avarda\Checkout3\Gateway\Request;

use Avarda\Checkout3\Model\Data\AddressBuilder;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\InventoryInStorePickupShippingApi\Model\Carrier\InStorePickup;
use Magento\Payment\Gateway\Data\OrderAdapterInterface;
use Magento\Payment\Gateway\Helper\SubjectReader;
use Magento\Payment\Gateway\Request\BuilderInterface;
use Magento\Store\Model\ScopeInterface;

class B2cDataBuilder implements BuilderInterface
{
    /** The first name value must be less than or equal to 40 characters. */
    const FIRST_NAME = 'firstName';

    /** The last name value must be less than or equal to 40 characters. */
    const LAST_NAME = 'lastName';

    /** The street address line 1. Maximum 40 characters. */
    const STREET_1 = 'address1';

    /** The street address line 2. Maximum 40 characters. */
    const STREET_2 = 'address2';

    /** The Zip/Postal code. Maximum 6 characters. */
    const ZIP = 'zip';

    /** The locality/city. 30 character maximum. */
    const CITY = 'city';

    /** country */
    const COUNTRY = 'country';

    /** phone */
    const PHONE = 'phone';

    /** Avarda masks a recognized customer's details with either character, depending on the response. */
    const MASK_CHARACTERS = ['*', '•'];

    protected Session $customerSession;
    protected ScopeConfigInterface $config;
    protected AddressBuilder $addressBuilder;

    public function __construct(
        Session $customerSession,
        ScopeConfigInterface $config,
        AddressBuilder $addressBuilder,
    ) {
        $this->customerSession = $customerSession;
        $this->config = $config;
        $this->addressBuilder = $addressBuilder;
    }

    public function build(array $buildSubject)
    {
        $paymentDO = SubjectReader::readPayment($buildSubject);
        $order = $paymentDO->getOrder();
        $quote = $paymentDO->getPayment()->getQuote();
        $shippingAddress = $quote->getShippingAddress();
        $hasStalePickup = $shippingAddress
            && $shippingAddress->getShippingMethod() !== InStorePickup::DELIVERY_METHOD
            && ($ext = $shippingAddress->getExtensionAttributes())
            && $ext->getPickupLocationCode();

        if ($hasStalePickup) {
            $deliveryAddress = $this->getStalePickupReplacementAddress($order);
        } else {
            $deliveryAddress = $this->getShippingAddress($order);
        }

        return [
            "b2C" => [
                "customerToken" => $this->getCustomerToken(),
                "invoicingAddress" => $this->getBillingAddress($order),
                "deliveryAddress" => $deliveryAddress,
                "userInputs" => [
                    "phone" => $this->getTelephone($order->getBillingAddress()),
                    "email" => $order->getBillingAddress()->getEmail(),
                ],
            ],
        ];
    }

    /**
     * @param OrderAdapterInterface $order
     * @return array
     */
    protected function getBillingAddress(OrderAdapterInterface $order): array
    {
        $address = $order->getBillingAddress();
        if ($address === null) {
            return [];
        }

        $addressData = [
            self::FIRST_NAME => $address->getFirstname(),
            self::LAST_NAME  => $address->getLastname(),
            self::STREET_1   => $address->getStreetLine1(),
            self::STREET_2   => $address->getStreetLine2(),
            self::ZIP        => $this->addressBuilder->getPostcode($address),
            self::CITY       => $address->getCity(),
            self::COUNTRY    => $address->getCountryId() ?: $this->getDefaultCountry($order),
        ];

        $addressData = $this->checkAddressData($addressData);
        // Make sure an empty phone field is not added, because the billing address does not have a phone field
        unset($addressData[self::PHONE]);
        return $addressData;
    }

    /**
     * @param OrderAdapterInterface $order
     * @return array
     */
    public function getShippingAddress(OrderAdapterInterface $order): array
    {
        $address = $order->getShippingAddress();
        // If it's a virtual order, it doesn't have a shipping address or
        // If shipping address is same as billing address, return empty address
        if ($address === null
            || !$address->getStreetLine1()
            || !$this->addressBuilder->isAddressDifferent($order->getBillingAddress(), $address)
        ) {
            return $this->emptyAddress($this->getDefaultCountry($order));
        }

        $addressData = [
            self::FIRST_NAME => $address->getFirstname(),
            self::LAST_NAME  => $address->getLastname(),
            self::STREET_1   => $address->getStreetLine1(),
            self::STREET_2   => $address->getStreetLine2(),
            self::ZIP        => $this->addressBuilder->getPostcode($address),
            self::CITY       => $address->getCity(),
            self::COUNTRY    => $address->getCountryId() ?: $this->getDefaultCountry($order),
            self::PHONE      => $address->getTelephone(),
        ];

        return $this->checkAddressData($addressData);
    }

    /**
     * Avarda ignores a blank delivery address and keeps the previous one, so a leftover pickup store
     * address has to be overwritten with the billing address instead.
     */
    public function getStalePickupReplacementAddress(OrderAdapterInterface $order): array
    {
        $billing = $order->getBillingAddress();
        if ($billing === null || !$billing->getStreetLine1()) {
            return $this->emptyAddress($this->getDefaultCountry($order));
        }

        return $this->checkAddressData([
            self::FIRST_NAME => $billing->getFirstname(),
            self::LAST_NAME  => $billing->getLastname(),
            self::STREET_1   => $billing->getStreetLine1(),
            self::STREET_2   => $billing->getStreetLine2(),
            self::ZIP        => $this->addressBuilder->getPostcode($billing),
            self::CITY       => $billing->getCity(),
            self::COUNTRY    => $billing->getCountryId() ?: $this->getDefaultCountry($order),
            self::PHONE      => '',
        ]);
    }

    protected function getCustomerToken()
    {
        if (!$this->customerSession->isLoggedIn()) {
            return '';
        }

        $customerToken = $this->customerSession
            ->getCustomerData()
            ->getCustomAttribute('avarda_customer_token');

        if ($customerToken === null || $customerToken->getValue() === null) {
            return '';
        }

        return $customerToken->getValue();
    }

    /**
     * @param $order OrderAdapterInterface
     * @return string
     */
    public function getDefaultCountry($order)
    {
        return $this->config->getValue(
            'general/country/default',
            ScopeInterface::SCOPE_STORE,
            $order->getStoreId()
        );
    }

    /**
     * If after saving the order for pending payment, there is an error dummy number is saved to cart as well,
     * but we don't want to do new initialization with dummy phone number
     *
     * @param $address
     * @return string
     */
    protected function getTelephone($address)
    {
        if (in_array($address->getTelephone(), ['010123123', '+35810123123', '+358010123123'])) {
            return '';
        } else {
            return $address->getTelephone();
        }
    }

    /**
     * Check that the address doesn't have masked data, which could be caused by same error why we check telephone
     *
     * @param array $addressData
     * @return array
     */
    public function checkAddressData(array $addressData): array
    {
        foreach ($addressData as $value) {
            // A mask character is not allowed in any address field, so if there is one
            // then user is recognized and the address filled by avarda, and we should send an empty address
            foreach (self::MASK_CHARACTERS as $maskCharacter) {
                if (str_contains($value ?: '', $maskCharacter)) {
                    return $this->emptyAddress((string)($addressData[self::COUNTRY] ?? ''));
                }
            }
        }

        return $addressData;
    }

    /**
     * Avarda rejects the whole request when the country is empty.
     *
     * @return string[]
     */
    public function emptyAddress(string $country): array
    {
        return [
            self::FIRST_NAME => '',
            self::LAST_NAME  => '',
            self::STREET_1   => '',
            self::STREET_2   => '',
            self::ZIP        => '',
            self::CITY       => '',
            self::COUNTRY    => $country,
            self::PHONE      => '',
        ];
    }
}
