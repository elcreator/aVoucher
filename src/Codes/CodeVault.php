<?php

namespace Elcreator\aVoucher\Codes;

use Elcreator\aFina\Security\Crypt;

/**
 * How a code is kept: a keyed HMAC of the normalised code to find it, an encrypted copy bound
 * to its row to show it to the buyer again, and the last 4 characters for managers and logs.
 */
final class CodeVault
{
    /** @param Keys|\Closure(): Keys $keys a closure is resolved on first use */
    public function __construct(private Keys|\Closure $keys, private Crypt $crypt)
    {
    }

    /** Resolves the key now. The first use may store a new key, which must not happen in a transaction that can roll back. */
    public function warmUp(): void
    {
        $this->keys();
    }

    public function hash(string $code): string
    {
        return hash_hmac('sha256', CodeGenerator::normalise($code), $this->keys()->lookup());
    }

    public function seal(string $code, string $uuid): string
    {
        return $this->crypt->encrypt($code, self::context($uuid));
    }

    public function open(string $cipher, string $uuid): string
    {
        return $this->crypt->decrypt($cipher, self::context($uuid));
    }

    public static function last4(string $code): string
    {
        return substr(CodeGenerator::normalise($code), -4);
    }

    /** The only form of a code a manager screen, a log or a receipt may show. */
    public static function mask(string $last4): string
    {
        return '****-' . $last4;
    }

    private function keys(): Keys
    {
        if ($this->keys instanceof \Closure) {
            $this->keys = ($this->keys)();
        }

        return $this->keys;
    }

    private static function context(string $uuid): string
    {
        return 'avoucher/code/' . $uuid;
    }
}
