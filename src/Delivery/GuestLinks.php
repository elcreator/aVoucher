<?php

namespace Elcreator\aVoucher\Delivery;

use Elcreator\aVoucher\Codes\Keys;

/**
 * Signed, expiring links that show a guest the codes of one order. The token carries the order
 * reference, environment and expiry, never a code or an email; it is `payload.signature`, both base64url.
 */
final class GuestLinks
{
    public const PATH = 'avoucher/codes/';
    private const MAX_TOKEN = 512;

    /**
     * @param Keys|\Closure(): Keys $keys
     * @param \Closure(): int|null $clock unix time, for tests
     */
    public function __construct(private Keys|\Closure $keys, private ?\Closure $clock = null)
    {
    }

    public function token(string $source, string $localId, string $environment, int $ttlSeconds): string
    {
        $payload = self::encode(json_encode(
            ['v' => 1, 's' => $source, 'o' => $localId, 'e' => $environment, 'x' => $this->now() + max(1, $ttlSeconds)],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        ));

        return $payload . '.' . $this->sign($payload);
    }

    /** @return array{source: string, order: string, environment: string, expires: int}|null null for a foreign, altered or expired token */
    public function verify(#[\SensitiveParameter] string $token): ?array
    {
        $parts = strlen($token) <= self::MAX_TOKEN ? explode('.', $token) : [];

        if (count($parts) !== 2 || !hash_equals($this->sign($parts[0]), $parts[1])) {
            return null;
        }

        $data = json_decode((string) self::decode($parts[0]), true);

        if (!is_array($data) || ($data['v'] ?? null) !== 1 || !is_int($data['x'] ?? null) || $data['x'] < $this->now()
            || !is_string($data['s'] ?? null) || !is_string($data['o'] ?? null) || !is_string($data['e'] ?? null)) {
            return null;
        }

        return ['source' => $data['s'], 'order' => $data['o'], 'environment' => $data['e'], 'expires' => $data['x']];
    }

    public function url(string $siteUrl, #[\SensitiveParameter] string $token): string
    {
        return rtrim($siteUrl, '/') . '/' . self::PATH . $token;
    }

    private function sign(string $payload): string
    {
        $keys = $this->keys instanceof \Closure ? ($this->keys = ($this->keys)()) : $this->keys;

        return self::encode(hash_hmac('sha256', 'avoucher-guest-link.' . $payload, $keys->links(), true));
    }

    private function now(): int
    {
        return $this->clock !== null ? ($this->clock)() : time();
    }

    private static function encode(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private static function decode(string $text): string|false
    {
        return base64_decode(strtr($text, '-_', '+/'), true);
    }
}
