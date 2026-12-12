<?php

declare(strict_types=1);

namespace Nordwerk\PaymentBundle\Domain;

final readonly class PaymentRequest
{
    public function __construct(
        public Payment $payment,
        public string $returnUrl,
        public string $description,
    ) {
    }

    public function idempotencyKey(): string
    {
        // The random return token is unique across installations. Never expose the token
        // as a key.
        return 'checkout:'.hash('sha256', $this->payment->id.':'.$this->payment->token);
    }
}
