<?php

namespace Elcreator\aVoucher\GiftCards;

use Carbon\Carbon;
use Elcreator\aVoucher\Accounting\Expiries;
use Elcreator\aVoucher\Accounting\LiabilityLedger;
use Elcreator\aVoucher\Accounting\Treatments;
use Elcreator\aVoucher\Codes\CodeType;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Reads of gift cards joined with their code rows; never decrypts. */
final class GiftCardRepository
{
    private const COLUMNS = [
        'c.id', 'c.uuid', 'c.issuer', 'c.environment', 'c.status', 'c.code_cipher', 'c.code_last4', 'c.expires_at', 'c.expires_ts', 'c.day_zone', 'c.created_at',
        'g.amount_minor', 'g.currency', 'g.balance_minor', 'g.order_source', 'g.order_local_id', 'g.line_key', 'g.unit_index',
        'g.customer_id', 'g.mailed_at', 'g.held_minor',
    ];

    public function __construct(private LiabilityLedger $liabilities)
    {
    }

    /** @return list<object> */
    public function forOrder(string $source, string $localId, ?string $environment = null): array
    {
        return $this->query()
            ->where('g.order_source', $source)->where('g.order_local_id', $localId)
            ->when($environment !== null, static fn (Builder $q) => $q->where('g.environment', $environment))
            ->get()->all();
    }

    /** @return list<object> cards whose code ends with these 4 characters, oldest first, at most `limit` */
    public function forLast4(string $last4, ?string $environment, int $limit, int $offset = 0): array
    {
        return $this->query()->where('c.code_last4', strtoupper($last4))
            ->when($environment !== null, static fn (Builder $q) => $q->where('g.environment', $environment))
            ->offset($offset)->limit($limit)->get()->all();
    }

    public function countLast4(string $last4, ?string $environment): int
    {
        return $this->query()->where('c.code_last4', strtoupper($last4))
            ->when($environment !== null, static fn (Builder $q) => $q->where('g.environment', $environment))->count();
    }

    /** @return list<object> cards without a known treatment, oldest first, at most `limit` */
    public function unclassified(?string $environment, int $limit): array
    {
        return Treatments::unknownQuery($this->query())
            ->when($environment !== null, static fn (Builder $q) => $q->where('g.environment', $environment))
            ->orderBy('c.id')->limit($limit)->get()->all();
    }

    public function countUnclassified(?string $environment): int
    {
        return Treatments::unknownQuery($this->query())
            ->when($environment !== null, static fn (Builder $q) => $q->where('g.environment', $environment))->count();
    }

    /**
     * Expired cards that still owe money, oldest first, each with `owed_minor`: what a release would release.
     *
     * @return list<object>
     */
    public function expiredOwing(?string $environment, int $limit, int $offset = 0): array
    {
        $rows = Expiries::owingQuery($this->query())
            ->when($environment !== null, static fn (Builder $q) => $q->where('g.environment', $environment))
            ->offset($offset)->limit($limit)->get()->all();

        foreach ($rows as $row) {
            $row->owed_minor = $this->liabilities->liability((int) $row->id) ?? (int) $row->balance_minor;
        }

        return $rows;
    }

    public function countExpiredOwing(?string $environment): int
    {
        return Expiries::owingQuery($this->query())
            ->when($environment !== null, static fn (Builder $q) => $q->where('g.environment', $environment))->count();
    }

    public function byUuid(string $uuid): ?object
    {
        return $this->query()->where('c.uuid', $uuid)->first();
    }

    /** @return list<object> */
    public function forCustomer(string $customerId): array
    {
        return $customerId === '' ? [] : $this->query()->where('g.customer_id', $customerId)->get()->all();
    }

    /** @return list<object> cards of the order not emailed yet */
    public function unmailed(string $source, string $localId, string $environment): array
    {
        return $this->query()
            ->where('g.order_source', $source)->where('g.order_local_id', $localId)->where('g.environment', $environment)
            ->whereNull('g.mailed_at')
            ->get()->all();
    }

    public function exists(string $environment, string $source, string $localId, string $lineKey, int $unit): bool
    {
        return DB::table('avoucher_gift_cards')->where([
            'environment' => $environment, 'order_source' => $source, 'order_local_id' => $localId, 'line_key' => $lineKey, 'unit_index' => $unit,
        ])->exists();
    }

    /** @param list<int> $codeIds */
    public function markMailed(array $codeIds): void
    {
        if ($codeIds !== []) {
            $now = Carbon::now();
            DB::table('avoucher_gift_cards')->whereIn('code_id', $codeIds)->update(['mailed_at' => $now, 'updated_at' => $now]);
        }
    }

    private function query(): Builder
    {
        return DB::table('avoucher_gift_cards as g')
            ->join('avoucher_codes as c', 'c.id', '=', 'g.code_id')
            ->where('c.type', CodeType::GIFT_CARD)
            ->orderBy('c.id')
            ->select(self::COLUMNS);
    }
}
