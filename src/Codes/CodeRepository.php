<?php

namespace Elcreator\aVoucher\Codes;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** The shared code engine: create, find and void codes of either type. */
final class CodeRepository
{
    public const LIVE = 'live';
    public const TEST = 'test';

    /** Codes of a test payment carry this visible prefix (and never match in live). */
    public const TEST_PREFIX = 'TEST';

    private const ATTEMPTS = 5;

    public function __construct(private CodeVault $vault, private CodeGenerator $generator, private Journal $journal)
    {
    }

    /** Call before opening the transaction that creates codes; see CodeVault::warmUp(). */
    public function warmUp(): void
    {
        $this->vault->warmUp();
    }

    /**
     * Inserts a new unique code, valid to the end of the site's day `$expiresAt` falls on; runs inside the caller's transaction when there is one.
     *
     * @param array<string, scalar|null> $journal extra journal data (ids and amounts only)
     */
    public function create(string $type, string $issuer, string $environment, ?CarbonInterface $expiresAt, array $journal = []): IssuedCode
    {
        if (!in_array($type, CodeType::ALL, true)) {
            throw new \InvalidArgumentException('Unknown code type.');
        }

        if (!in_array($environment, [self::LIVE, self::TEST], true)) {
            throw new \InvalidArgumentException('A code is live or test.');
        }

        for ($attempt = 1; ; $attempt++) {
            $code = $this->generator->generate($environment === self::LIVE ? '' : self::TEST_PREFIX);
            $hash = $this->vault->hash($code);

            if (!DB::table('avoucher_codes')->where('code_hash', $hash)->exists()) {
                break;
            }

            if ($attempt >= self::ATTEMPTS) {
                throw new \RuntimeException('Could not generate a unique code.');
            }
        }

        return $this->insert($code, $hash, $type, $issuer, $environment, $expiresAt, $journal);
    }

    /**
     * Inserts a code a person chose, such as a public promo code `SUMMER10`. It is stored like
     * any code (keyed hash, sealed copy, last 4); a code that already exists is refused.
     *
     * @param array<string, scalar|null> $journal
     * @throws DuplicateCode when the normalised code is taken by any code
     */
    public function createChosen(#[\SensitiveParameter] string $code, string $type, string $issuer, string $environment, ?CarbonInterface $expiresAt, array $journal = []): IssuedCode
    {
        if (!in_array($type, CodeType::ALL, true) || !in_array($environment, [self::LIVE, self::TEST], true)) {
            throw new \InvalidArgumentException('Unknown code type or environment.');
        }

        $code = CodeGenerator::normaliseChosen($code);
        $hash = $this->vault->hash($code);

        if (DB::table('avoucher_codes')->where('code_hash', $hash)->exists()) {
            throw new DuplicateCode('This code exists already.');
        }

        try {
            return $this->insert($code, $hash, $type, $issuer, $environment, $expiresAt, $journal);
        } catch (\Illuminate\Database\QueryException $e) {
            // Another process inserted the same code meanwhile; the unique hash refused ours.
            throw DB::table('avoucher_codes')->where('code_hash', $hash)->exists() ? new DuplicateCode('This code exists already.') : $e;
        }
    }

    /** @param array<string, scalar|null> $journal */
    private function insert(string $code, string $hash, string $type, string $issuer, string $environment, ?CarbonInterface $expiresAt, array $journal): IssuedCode
    {
        $uuid = (string) Str::uuid();
        $now = Carbon::now();
        $last4 = CodeVault::last4($code);
        $id = (int) DB::table('avoucher_codes')->insertGetId([
            'uuid' => $uuid,
            'type' => $type,
            'issuer' => mb_substr($issuer, 0, 64),
            'environment' => $environment,
            'status' => CodeStatus::ACTIVE,
            'code_hash' => $hash,
            'code_cipher' => $this->vault->seal($code, $uuid),
            'code_last4' => $last4,
            ...CodeExpiry::columns($expiresAt),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->journal->record($id, 'issued', Journal::SYSTEM, ['type' => $type, 'environment' => $environment, 'issuer' => $issuer, ...$journal]);

        return new IssuedCode($id, $uuid, $code, $last4);
    }

    /**
     * An active, unexpired code of the type that is usable in the environment. Anything else is
     * null alike, so a caller cannot tell a wrong code from a voided or test one.
     */
    public function findUsable(string $code, string $type, string $environment): ?object
    {
        $row = $this->findActive($code, $type);

        return $row !== null && $row->environment === $environment ? $row : null;
    }

    /**
     * An active, unexpired code of the type in either environment, found by its keyed hash
     * (the lookup compares HMACs, never the clear code). The caller checks the environment.
     */
    public function findActive(string $code, string $type): ?object
    {
        if (CodeGenerator::normalise($code) === '') {
            return null;
        }

        $row = DB::table('avoucher_codes')->where('code_hash', $this->vault->hash($code))->first();

        return $row !== null && $row->type === $type && self::usable($row) ? $row : null;
    }

    /** Active and not expired. */
    public static function usable(object $row): bool
    {
        return $row->status === CodeStatus::ACTIVE && !CodeExpiry::passed($row);
    }

    /** The clear code of a stored row, for the buyer only. */
    public function reveal(object $row): string
    {
        return $this->vault->open((string) $row->code_cipher, (string) $row->uuid);
    }

    public function void(int $id, string $actor, string $reason): bool
    {
        $changed = DB::table('avoucher_codes')->where('id', $id)->where('status', CodeStatus::ACTIVE)
            ->update(['status' => CodeStatus::VOID, 'updated_at' => Carbon::now()]);

        if ($changed > 0) {
            $this->journal->record($id, 'voided', $actor, ['reason' => mb_substr($reason, 0, 191)]);
        }

        return $changed > 0;
    }
}
