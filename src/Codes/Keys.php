<?php

namespace Elcreator\aVoucher\Codes;

/**
 * The package master key and the purpose keys derived from it (HKDF), so a code lookup hash,
 * a guest link signature and a recipient index can never be swapped for one another.
 * The key is the package's own, not the aFina secret: rotating that secret must not
 * change the lookup hash of any issued code.
 */
final class Keys
{
    private function __construct(private string $master)
    {
        if (strlen($master) !== 32) {
            throw new \InvalidArgumentException('The aVoucher key is 32 bytes.');
        }
    }

    public static function fromRaw(string $raw): self
    {
        return new self($raw);
    }

    /** 32 bytes as base64 (optional `base64:` prefix) or 64 hex characters. */
    public static function fromEncoded(string $encoded): self
    {
        $encoded = trim($encoded);

        if (preg_match('/^[0-9a-f]{64}$/i', $encoded)) {
            return new self((string) hex2bin($encoded));
        }

        $raw = base64_decode(str_starts_with($encoded, 'base64:') ? substr($encoded, 7) : $encoded, true);

        if ($raw === false || strlen($raw) !== 32) {
            throw new \InvalidArgumentException('The aVoucher key must be 32 random bytes encoded as base64 or hex.');
        }

        return new self($raw);
    }

    public function lookup(): string
    {
        return $this->derive('avoucher/code-lookup/v1');
    }

    public function links(): string
    {
        return $this->derive('avoucher/guest-link/v1');
    }

    public function recipients(): string
    {
        return $this->derive('avoucher/recipient-index/v1');
    }

    /** Keys the session and IP hashes of the brute-force limit. */
    public function attempts(): string
    {
        return $this->derive('avoucher/attempts/v1');
    }

    /** Keys the hash that binds a hold to its checkout session. */
    public function sessions(): string
    {
        return $this->derive('avoucher/checkout-session/v1');
    }

    /** Keys the customer identity (user id, email or session) of per-customer promo limits. */
    public function customers(): string
    {
        return $this->derive('avoucher/promo-customer/v1');
    }

    private function derive(string $purpose): string
    {
        return hash_hkdf('sha256', $this->master, 32, $purpose);
    }
}
