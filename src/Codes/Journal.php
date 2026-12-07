<?php

namespace Elcreator\aVoucher\Codes;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/** Append-only action log of the codes. Data holds ids, amounts and reasons: never a code or personal data. */
final class Journal
{
    public const SYSTEM = 'avoucher';

    /** @param array<string, scalar|null> $data */
    public function record(?int $codeId, string $action, string $actor, array $data = []): void
    {
        DB::table('avoucher_journal')->insert([
            'code_id' => $codeId,
            'action' => mb_substr($action, 0, 32),
            'actor' => mb_substr($actor === '' ? self::SYSTEM : $actor, 0, 64),
            'data' => $data === [] ? null : json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'created_at' => Carbon::now(),
        ]);
    }

    /** @return list<array{action: string, actor: string, data: array<string, mixed>, created_at: string}> */
    public function forCode(int $codeId): array
    {
        return DB::table('avoucher_journal')->where('code_id', $codeId)->orderBy('id')->get()
            ->map(static fn ($row) => [
                'action' => (string) $row->action,
                'actor' => (string) $row->actor,
                'data' => $row->data === null ? [] : (array) json_decode((string) $row->data, true),
                'created_at' => (string) $row->created_at,
            ])->all();
    }
}
