<?php
/**
 * @copyright Copyright © Avarda. All rights reserved.
 * @package   Avarda_Checkout3
 */

namespace Avarda\Checkout3\Block;

use Avarda\Checkout3\Gateway\Config\Config;
use Avarda\Checkout3\Helper\JwtToken;
use Magento\Checkout\Block\Checkout\LayoutProcessorInterface;
use Magento\Checkout\Model\CompositeConfigProvider;
use Magento\Checkout\Model\Session;
use Magento\Directory\Helper\Data;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Locale\Resolver as LocaleResolver;
use Magento\Framework\Serialize\SerializerInterface;
use Magento\Framework\View\Asset\Repository;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\Element\Template\Context;
use Magento\Framework\View\Helper\SecureHtmlRenderer;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Quote\Model\QuoteIdMaskFactory;

class Checkout extends Template
{
    protected Config $config;
    protected CompositeConfigProvider $configProvider;
    protected Session $checkoutSession;
    protected Data $directoryHelper;
    protected QuoteIdMaskFactory $quoteIdMaskFactory;
    protected RequestInterface $request;
    protected Repository $assetRepo;
    protected CartInterface $quote;
    protected LocaleResolver $localeResolver;
    /** @var array|LayoutProcessorInterface[] */
    protected array $layoutProcessors;
    protected JwtToken $jwtTokenHelper;
    protected SerializerInterface $serializer;
    protected SecureHtmlRenderer $secureRenderer;

    public function __construct(
        Context $context,
        Config $config,
        CompositeConfigProvider $configProvider,
        Session $checkoutSession,
        Data $directoryHelper,
        ProductMetadataInterface $productMetadata,
        QuoteIdMaskFactory $quoteIdMaskFactory,
        RequestInterface $request,
        LocaleResolver $localeResolver,
        JwtToken $jwtTokenHelper,
        SerializerInterface $serializerInterface,
        SecureHtmlRenderer $secureRenderer,
        array $layoutProcessors = [],
        array $data = [],
    ) {
        parent::__construct($context, $data);

        $this->config = $config;
        $this->configProvider = $configProvider;
        $this->checkoutSession = $checkoutSession;
        $this->directoryHelper = $directoryHelper;
        $this->quoteIdMaskFactory = $quoteIdMaskFactory;
        $this->assetRepo = $context->getAssetRepository();
        $this->request = $request;
        $this->localeResolver = $localeResolver;
        $this->layoutProcessors = $layoutProcessors;
        $this->jwtTokenHelper = $jwtTokenHelper;
        $this->serializer = $serializerInterface;
        $this->secureRenderer = $secureRenderer;

        if ($productMetadata->getEdition() === 'Enterprise') {
            $this->jsLayout = array_merge_recursive([
                'components' => [
                    'gift-card' => [
                        'component' => 'Magento_GiftCardAccount/js/view/payment/gift-card-account',
                        'children' => [
                            'errors' => [
                                'sortOrder' => 0,
                                'component' => 'Magento_GiftCardAccount/js/view/payment/gift-card-messages',
                                'displayArea' => 'messages',
                            ],
                        ],
                    ],
                ],
            ], $this->jsLayout);
        }
    }

    /**
     * @return string
     * @throws NoSuchEntityException
     */
    public function getBaseMediaUrl()
    {
        return $this->_storeManager->getStore()
            ->getBaseUrl(\Magento\Framework\UrlInterface::URL_TYPE_MEDIA);
    }

    /**
     * @return int|null
     */
    public function getMaskedQuoteId()
    {
        return $this->quoteIdMaskFactory->create()->load(
            $this->getQuoteId(),
            'quote_id'
        )->getMaskedId();
    }

    /**
     * @return int|null
     */
    public function getCustomerId()
    {
        return (int) $this->getQuote()->getCustomerId();
    }

    /**
     * @return int|null
     */
    public function getQuoteId()
    {
        return $this->getQuote()->getId();
    }

    /**
     * @return bool
     */
    public function hasItems()
    {
        return $this->getQuote()->hasItems();
    }

    /**
     * @return CartInterface
     */
    protected function getQuote()
    {
        if (!isset($this->quote)) {
            $this->quote = $this->checkoutSession->getQuote();
        }

        return $this->quote;
    }

    /**
     * @return string
     */
    public function getLocale()
    {
        return $this->localeResolver->getLocale();
    }

    /**
     * @return string
     */
    public function getCountryId()
    {
        return $this->directoryHelper->getDefaultCountry();
    }

    /**
     * Get AvardaCheckOutClient script path for Require.js.
     *
     * @return string
     */
    public function getCheckOutClientScriptPath()
    {
        return $this->config->getCheckoutJsUrl();
    }

    /**
     * @return bool
     */
    public function getShowPostcode()
    {
        return $this->config->getShowPostcode();
    }

    /**
     * @return bool
     */
    public function getAdressChangeCallback()
    {
        return $this->config->getAdressChangeCallback();
    }

    /**
     * @return bool
     */
    public function getOfferLogin()
    {
        return $this->config->getOfferLogin();
    }

    public function getSelectShippingMethod()
    {
        return $this->config->getSelectShippingMethod();
    }

    /**
     * @return array
     */
    public function getCheckoutConfig()
    {
        return $this->configProvider->getConfig();
    }

    /**
     * @return string
     */
    public function getPurchaseId()
    {
        return $this->_request->getParam('purchase');
    }

    public function getJwtToken($purcheseId)
    {
        return $this->jwtTokenHelper->getNewJwtToken($purcheseId);
    }

    public function getCheckoutUrl()
    {
        if ($this->config->isOnepageRedirectActive()) {
            return $this->getUrl('avarda3/checkout');
        } else {
            return $this->getUrl('avarda3/checkout', ['_query' => ['fromCheckout' => 1]]);
        }
    }

    /**
     * @return string
     */
    public function getSaveOrderUrl()
    {
        return $this->getUrl('avarda3/checkout/saveOrder/', ['_secure' => true]) . 'purchase/';
    }

    /**
     * @return string
     */
    public function getCallbackUrl()
    {
        return $this->getUrl('avarda3/checkout/process/', ['_secure' => true]) . 'purchase/';
    }

    /**
     * @return string
     */
    public function getCompleteCallbackUrl()
    {
        return $this->getBaseUrl() . 'rest/V1/avarda3/orderComplete';
    }

    /**
     * @return string
     */
    public function getProductPlaceholderUrl()
    {
        return $this->getViewFileUrl('Magento_Catalog::images/product/placeholder/thumbnail.jpg');
    }

    /**
     * @return boolean
     */
    public function getArrivedFromCheckout()
    {
        return !$this->config->isOnepageRedirectActive() && $this->request->getParam('fromCheckout');
    }

    public function getJsLayout()
    {
        foreach ($this->layoutProcessors as $processor) {
            $this->jsLayout = $processor->process($this->jsLayout);
        }

        return $this->serializer->serialize($this->jsLayout);
    }

    /**
     * Get base url for block.
     *
     * @return string
     * @codeCoverageIgnore
     * @throws NoSuchEntityException
     */
    public function getBaseUrl()
    {
        return $this->_storeManager->getStore()->getBaseUrl();
    }

    /**
     * No CDATA wrapper: HTML minifiers that collapse newlines or strip
     * comments inside script tags would break the script content.
     * SecureHtmlRenderer handles CSP nonce/hash whitelisting.
     *
     * @param string $scriptString
     * @return string
     */
    public function getInlineJs($scriptString)
    {
        return $this->secureRenderer->renderTag('script', [], $scriptString, false);
    }

    /**
     * Retrieve serialized checkout config.
     *
     * @return bool|string
     * @since 100.2.0
     */
    public function getSerializedCheckoutConfig()
    {
        return  $this->serializer->serialize($this->getCheckoutConfig());
    }

    /**
     * Takes from config rows and parses them to json to be used in init
     * buttons.primary.fontSize='22'
     * buttons.primary.base.backgroundColor='#fff'
     *
     * @return string
     */
    public function getStyles()
    {
        $customCss = $this->config->getCustomCss();
        $styles = [];
        if ($customCss && count(explode("\n", $customCss)) > 0) {
            foreach (explode("\n", $customCss) as $row) {
                if (!trim($row) || !str_contains($row, '=')) {
                    continue;
                }
                [$path, $value] = explode('=', $row, 2);
                $value = trim($value, " \t\n\r\0\x0B;'" . '"');

                if (!$value || !$path) {
                    continue;
                }

                $pathParts = explode('.', $path);
                $prevKey = false;
                foreach ($pathParts as $part) {
                    if ($prevKey === false) {
                        if (!isset($styles[$part])) {
                            $styles[$part] = [];
                        }
                        $prevKey = &$styles[$part];
                    } else {
                        if (!isset($prevKey[$part])) {
                            $prevKey[$part] = [];
                        }
                        $prevKey = &$prevKey[$part];
                    }
                }
                $prevKey = is_numeric($value) ? floatval($value) : $value;

                if (json_decode($value) !== null) {
                    $value = json_decode($value, true);
                    $prevKey = $value;
                }

                unset($prevKey);
            }
        }
        $stylesJson = json_encode($styles, JSON_HEX_TAG);
        if (!$stylesJson) {
            $stylesJson = '[]';
        }

        return $stylesJson;
    }
}
