<?php

namespace Elcreator\aVoucher\Redemption;

/**
 * The visitor's side of a checkout: the session id, the client IP address and the holds of the
 * session. The session keeps only hold ids, never a code.
 */
final class CheckoutSession
{
    private const KEY = 'aVoucher';

    /**
     * @param \Closure(): string $id the PHP session id, '' when there is no session
     * @param \Closure(): string $ip the client IP address as the site resolves it (trusted proxies)
     */
    public function __construct(private \Closure $id, private \Closure $ip)
    {
    }

    public function id(): string
    {
        return (string) ($this->id)();
    }

    public function ip(): string
    {
        return (string) ($this->ip)();
    }

    /** @return list<string> hold ids, oldest first */
    public function holds(): array
    {
        $holds = $_SESSION[self::KEY]['giftcards'] ?? [];

        return is_array($holds) ? array_values(array_filter($holds, 'is_string')) : [];
    }

    public function add(string $uuid): void
    {
        $holds = $this->holds();

        if (!in_array($uuid, $holds, true)) {
            $holds[] = $uuid;
        }

        $_SESSION[self::KEY]['giftcards'] = $holds;
    }

    /** @param list<string> $uuids */
    public function forget(array $uuids): void
    {
        $_SESSION[self::KEY]['giftcards'] = array_values(array_diff($this->holds(), $uuids));
    }

    /** A one-time message for the next page (forms without JavaScript). */
    public function flash(?array $message): void
    {
        $_SESSION[self::KEY]['flash'] = $message;
    }

    public function pullFlash(): ?array
    {
        $message = $_SESSION[self::KEY]['flash'] ?? null;
        unset($_SESSION[self::KEY]['flash']);

        return is_array($message) ? $message : null;
    }
}
