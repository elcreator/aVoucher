<?php

namespace Elcreator\aVoucher\Redemption;

/**
 * The visitor's side of a checkout: the session id, the client IP address, and the gift card
 * holds and promo uses of the session. The session keeps only their ids, never a code.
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

    /** @return list<string> promo use ids, oldest first */
    public function promos(): array
    {
        $uses = $_SESSION[self::KEY]['promos'] ?? [];

        return is_array($uses) ? array_values(array_filter($uses, 'is_string')) : [];
    }

    public function addPromo(string $uuid): void
    {
        $uses = $this->promos();

        if (!in_array($uuid, $uses, true)) {
            $uses[] = $uuid;
        }

        $_SESSION[self::KEY]['promos'] = $uses;
    }

    /** @param list<string> $uuids */
    public function forgetPromos(array $uuids): void
    {
        $_SESSION[self::KEY]['promos'] = array_values(array_diff($this->promos(), $uuids));
    }

    /** A one-time message for the next page (forms without JavaScript); `$slot` keeps the gift card and promo fields apart. */
    public function flash(?array $message, string $slot = 'flash'): void
    {
        $_SESSION[self::KEY][$slot] = $message;
    }

    public function pullFlash(string $slot = 'flash'): ?array
    {
        $message = $_SESSION[self::KEY][$slot] ?? null;
        unset($_SESSION[self::KEY][$slot]);

        return is_array($message) ? $message : null;
    }
}
