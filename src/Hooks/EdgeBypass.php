<?php

namespace Elcreator\aVoucher\Hooks;

/**
 * aVoucher's answer to `aCloudflare.CollectBypass`: everything under `avoucher/` is personal or
 * session-bound (the guest link shows clear codes, the code fields hold a checkout), so an edge
 * must never cache it. The WAF stays on: these are public entry points that guessing clients hit.
 */
final class EdgeBypass
{
    public const PREFIX = 'avoucher';

    /** @param string|null $baseUrl the site's base path such as `/` or `/shop/`; null reads EVO_BASE_URL */
    public function __construct(private ?string $baseUrl = null)
    {
    }

    /** @return array{paths: list<string>, cookies: list<string>, query_params: list<string>, waf_skip: false} */
    public function __invoke(mixed ...$ignored): array
    {
        $base = rtrim('/' . trim($this->baseUrl ?? self::siteBase(), '/'), '/');

        return ['paths' => [$base . '/' . self::PREFIX . '/*'], 'cookies' => [], 'query_params' => [], 'waf_skip' => false];
    }

    private static function siteBase(): string
    {
        foreach (['EVO_BASE_URL', 'MODX_BASE_URL'] as $constant) {
            if (defined($constant) && is_string(constant($constant))) {
                return constant($constant);
            }
        }

        return '/';
    }
}
