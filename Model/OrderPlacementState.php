<?php
/**
 * @copyright Copyright © Avarda. All rights reserved.
 * @package   Avarda_Checkout3
 */

declare(strict_types=1);

namespace Avarda\Checkout3\Model;

/**
 * Avarda accepts item updates until the bank payment is created, so an amount that moves while the
 * order is being placed reprices a purchase the customer already confirmed.
 */
class OrderPlacementState
{
    protected bool $placingOrder = false;
    protected ?int $verifiedQuoteId = null;

    public function start(): void
    {
        $this->placingOrder = true;
    }

    public function stop(): void
    {
        $this->placingOrder = false;
    }

    public function isPlacingOrder(): bool
    {
        return $this->placingOrder;
    }

    /**
     * The payment information routes place their order through the cart management, which checks the purchase
     * of every Avarda cart, so a cart already checked on the way in is not checked again inside.
     */
    public function placeVerified(int $quoteId, callable $place): mixed
    {
        $previousQuoteId = $this->verifiedQuoteId;
        $this->verifiedQuoteId = $quoteId;
        try {
            return $place();
        } finally {
            $this->verifiedQuoteId = $previousQuoteId;
        }
    }

    public function isVerified(int $quoteId): bool
    {
        return $this->verifiedQuoteId === $quoteId;
    }
}
