<?php

namespace Elcreator\aVoucher\Redemption;

use Carbon\Carbon;
use Elcreator\aVoucher\Codes\Keys;
use Illuminate\Support\Facades\DB;

/**
 * Brute-force limit of code entry: failed entries per session and per IP address in a sliding
 * window. Both are stored only as keyed hashes. The IP limit is the one that holds, since a
 * guessing client can drop its session cookie.
 */
final class AttemptLimiter
{
    public const SESSION = 'session';
    public const IP = 'ip';

    /** @param Keys|\Closure(): Keys $keys */
    public function __construct(private Keys|\Closure $keys, private RedeemSettings $settings)
    {
    }

    public function allowed(string $sessionId, string $ip): bool
    {
        foreach ($this->scopes($sessionId, $ip) as [$scope, $hash, $max, $minutes]) {
            if (DB::table('avoucher_attempts')->where('scope', $scope)->where('key_hash', $hash)
                ->where('created_at', '>=', Carbon::now()->subMinutes($minutes))->count() >= $max) {
                return false;
            }
        }

        return true;
    }

    public function fail(string $sessionId, string $ip): void
    {
        $now = Carbon::now();

        foreach ($this->scopes($sessionId, $ip) as [$scope, $hash, , $minutes]) {
            DB::table('avoucher_attempts')->insert(['scope' => $scope, 'key_hash' => $hash, 'created_at' => $now]);
            DB::table('avoucher_attempts')->where('scope', $scope)->where('key_hash', $hash)
                ->where('created_at', '<', $now->copy()->subMinutes($minutes))->delete();
        }
    }

    /** @return list<array{0: string, 1: string, 2: int, 3: int}> */
    private function scopes(string $sessionId, string $ip): array
    {
        $scopes = [];

        if ($sessionId !== '') {
            $scopes[] = [self::SESSION, $this->hash(self::SESSION, $sessionId), $this->settings->sessionAttempts, $this->settings->sessionMinutes];
        }

        if ($ip !== '') {
            $scopes[] = [self::IP, $this->hash(self::IP, $ip), $this->settings->ipAttempts, $this->settings->ipMinutes];
        }

        return $scopes;
    }

    private function hash(string $scope, string $value): string
    {
        if ($this->keys instanceof \Closure) {
            $this->keys = ($this->keys)();
        }

        return hash_hmac('sha256', $scope . "\0" . $value, $this->keys->attempts());
    }
}
