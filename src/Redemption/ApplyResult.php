<?php

namespace Elcreator\aVoucher\Redemption;

/** The answer to a code entry: a hold, or one refusal code. */
final readonly class ApplyResult
{
    private function __construct(public ?Hold $hold, public ?string $error)
    {
    }

    public static function applied(Hold $hold): self
    {
        return new self($hold, null);
    }

    public static function refused(string $error): self
    {
        return new self(null, $error);
    }

    public function ok(): bool
    {
        return $this->hold !== null;
    }

    /** Translation key of the customer message. */
    public function messageKey(): string
    {
        return 'aVoucher::global.' . ($this->hold !== null ? 'giftcard_applied' : strtolower((string) $this->error));
    }
}
