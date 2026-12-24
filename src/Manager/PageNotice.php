<?php

namespace Elcreator\aVoucher\Manager;

/**
 * The outcome of a form of the voucher tab, kept in the manager's session over the redirect and read once.
 * aFina's module shows a package's own words only from 0.1.86 on, and only for its own notice codes.
 */
final class PageNotice
{
    public const OK = 'ok';
    public const ERROR = 'error';

    // No dot: the core nests such a session key.
    private const KEY = 'avoucher_page_notice';

    /**
     * @param string $key a translation key after `aVoucher::global.`
     * @param array<string, string|int> $replace
     * @param string $detail plain text after it
     * @param array<string, string> $old what a refused form carried
     */
    public static function keep(string $level, string $key, array $replace = [], string $detail = '', array $old = []): void
    {
        $_SESSION[self::KEY] = compact('level', 'key', 'replace', 'detail', 'old');
    }

    /** @return array{level: string, key: string, replace: array<string, string|int>, detail: string, old: array<string, string>}|null */
    public static function take(): ?array
    {
        $notice = $_SESSION[self::KEY] ?? null;
        unset($_SESSION[self::KEY]);

        return is_array($notice) ? $notice : null;
    }
}
