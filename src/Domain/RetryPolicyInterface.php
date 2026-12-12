<?php

declare(strict_types=1);

namespace Nordwerk\PaymentBundle\Domain;

/**
 * For providers with a limited idempotency window. An unresolved POST may only be
 * repeated with the same account, request and idempotency key.
 */
interface RetryPolicyInterface
{
    public function checkoutFingerprint(string $origin, string $description): string;

    public function checkoutRetrySeconds(): int;

    /**
     * Null when the provider can look up an earlier refund before posting.
     */
    public function refundRetrySeconds(): int|null;
}
