<?php

namespace Elcreator\aVoucher\Accounting;

use Carbon\Carbon;
use Elcreator\aVoucher\Codes\Journal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Treatment rules somebody, typically an AI agent, proposed and a person has yet to decide. A proposal has no
 * effect of its own: {@see Treatments} never reads it. Its terms never change, and it is decided once.
 */
final class Proposals
{
    public const OPEN = 'open';
    public const APPROVED = 'approved';
    public const DECLINED = 'declined';

    private const TABLE = 'avoucher_treatment_proposals';

    public function __construct(private Journal $journal)
    {
    }

    /**
     * The proposal of exactly this rule, stored now unless the rule was proposed before, whatever became of that
     * one. The unique `terms_key` decides between concurrent calls.
     *
     * @return array{0: object, 1: bool} the row and whether this call stored it
     */
    public function open(string $entity, string $sku, string $treatment, string $effectiveFrom, string $reason, string $actor): array
    {
        if (!Treatment::valid($treatment)) {
            throw new \InvalidArgumentException('Unknown treatment.');
        }

        $row = [
            'uuid' => (string) Str::uuid(),
            'entity' => mb_substr($entity, 0, 64),
            'sku' => Treatments::pattern($sku),
            'treatment' => $treatment,
            'effective_from' => Treatments::day($effectiveFrom),
            'reason' => mb_substr($reason, 0, 191),
            'actor' => mb_substr($actor, 0, 64),
            'status' => self::OPEN,
            'created_at' => Carbon::now(),
        ];
        // The entity folded to lower case: MySQL matches rules to cards that way.
        $row['terms_key'] = hash('sha256', json_encode([mb_strtolower($row['entity']), $row['sku'], $row['treatment'], $row['effective_from']], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($row): array {
            $created = DB::table(self::TABLE)->insertOrIgnore($row) === 1;

            if ($created) {
                $this->journal->record(null, 'treatment_proposed', $row['actor'], ['proposal' => $row['uuid'], 'treatment' => $row['treatment'], 'reason' => $row['reason']]);
            }

            // A locking read: a plain one may not see the row a concurrent call has just committed.
            return [DB::table(self::TABLE)->where('terms_key', $row['terms_key'])->lockForUpdate()->first(), $created];
        });
    }

    /** @return list<object> open ones oldest first, or all newest first */
    public function list(bool $open, ?string $entity, int $limit, int $offset = 0): array
    {
        return DB::table(self::TABLE)->when($open, static fn ($q) => $q->where('status', self::OPEN))
            ->when($entity !== null, static fn ($q) => $q->where('entity', $entity))
            ->orderBy('id', $open ? 'asc' : 'desc')->offset($offset)->limit($limit)->get()->all();
    }

    public function countOpen(?string $entity = null): int
    {
        return DB::table(self::TABLE)->where('status', self::OPEN)->when($entity !== null, static fn ($q) => $q->where('entity', $entity))->count();
    }

    /** Inside a transaction, so that of two decisions the second one sees the first. */
    public function locked(string $uuid): ?object
    {
        return DB::table(self::TABLE)->where('uuid', $uuid)->lockForUpdate()->first();
    }

    /** @param object $row an open proposal from {@see locked()} */
    public function decide(object $row, string $status, string $actor, ?string $reason, ?string $ruleUuid = null): object
    {
        DB::table(self::TABLE)->where('id', $row->id)->update([
            'status' => $status,
            'decided_by' => mb_substr($actor, 0, 64),
            'decided_at' => Carbon::now(),
            'decision_reason' => $reason === null ? null : mb_substr($reason, 0, 191),
            'rule_uuid' => $ruleUuid,
        ]);
        $this->journal->record(null, 'treatment_proposal_' . $status, $actor, array_filter(['proposal' => (string) $row->uuid, 'rule' => $ruleUuid, 'reason' => $reason], static fn ($v) => $v !== null));

        return DB::table(self::TABLE)->where('id', $row->id)->first();
    }
}
