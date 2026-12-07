<?php

namespace Elcreator\aVoucher\Promo;

/** A computed discount in minor units, spread over lines (by key) and shipping, or one refusal code. */
final readonly class Discount
{
    /** @param array<string, int> $lines */
    private function __construct(public array $lines, public int $shippingMinor, public ?string $refusal)
    {
    }

    /** @param array<string, int> $lines */
    public static function of(array $lines, int $shippingMinor): self
    {
        return new self(array_filter($lines, static fn (int $minor) => $minor > 0), $shippingMinor, null);
    }

    public static function refused(string $code): self
    {
        return new self([], 0, $code);
    }

    public function ok(): bool
    {
        return $this->refusal === null;
    }

    public function totalMinor(): int
    {
        return array_sum($this->lines) + $this->shippingMinor;
    }
}
