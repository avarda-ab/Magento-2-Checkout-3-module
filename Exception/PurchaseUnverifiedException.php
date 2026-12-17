<?php
/**
 * @copyright Copyright © Avarda. All rights reserved.
 * @package   Avarda_Checkout3
 */

declare(strict_types=1);

namespace Avarda\Checkout3\Exception;

use Magento\Framework\Exception\LocalizedException;

/**
 * Avarda reported no total or currency for a purchase, so it could not be compared against the order.
 * Deliberately not a PaymentException, on which callers cancel the order as unpaid.
 */
class PurchaseUnverifiedException extends LocalizedException
{
}
