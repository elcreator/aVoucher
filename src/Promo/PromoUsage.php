<?php

namespace Elcreator\aVoucher\Promo;

use Carbon\Carbon;
use Elcreator\aVoucher\Codes\Journal;
use Elcreator\aVoucher\Support\Lease;
use Elcreator\aVoucher\Support\SiteZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Uses of promo codes and the counters behind the limits.
 *
 * A use is `reserved` while a checkout holds it (it expires like a gift card hold), `attached`
 * once its order exists (no expiry: the order carries the discount), and `used` when the order
 * is paid. A reservation can be `released` or `expired`; a used one becomes `cancelled` when its
 * order is cancelled, which gives the use back.
 *
 * The promotion, the code and the customer each keep `used_count` and `reserved_count`. Taking
 * a slot is one conditional UPDATE per counter (`used + reserved < max`) whose affected-row
 * count decides, so two checkouts racing for the last use cannot both win; every state change
 * of a use is a conditional UPDATE of its status, so it moves the counters exactly once.
 */
final class PromoUsage
{
    public const RESERVED = 'reserved';
    public const ATTACHED = 'attached';
    public const USED = 'used';
    public const RELEASED = 'released';
    public const EXPIRED = 'expired';
    public const CANCELLED = 'cancelled';

    /** Container key of an optional `\Closure(): array{used: int, cancelled: int}` that catches up with missed order events (bound by the sCommerce bridge). */
    public const RECONCILE = 'aVoucher.promo_reconcile';

    /** States that hold a slot. */
    public const HOLDING = [self::RESERVED, self::ATTACHED];

    private const RETRIES = 3;

    public function __construct(private Journal $journal)
    {
    }

    /**
     * Takes one slot of the code, the promotion and the customer for a checkout.
     *
     * @param object $promotion an `avoucher_promotions` row
     * @throws PromoRefused PROMO_INVALID (a single-use code used up), PROMO_EXHAUSTED or PROMO_CUSTOMER_LIMIT
     */
    public function reserve(object $promotion, int $codeId, string $customerKey, ?string $sessionHash, int $minutes): object
    {
        $this->sweep((int) $promotion->id);
        $uuid = (string) Str::uuid();
        $now = Carbon::now();

        DB::transaction(function () use ($promotion, $codeId, $customerKey, $sessionHash, $minutes, $uuid, $now): void {
            $this->take((int) $promotion->id, $codeId, $customerKey, $promotion->max_uses_per_customer === null ? null : (int) $promotion->max_uses_per_customer);

            DB::table('avoucher_promo_uses')->insert([
                'uuid' => $uuid,
                'promotion_id' => $promotion->id,
                'code_id' => $codeId,
                'status' => self::RESERVED,
                'customer_key' => $customerKey,
                'session_hash' => $sessionHash,
                ...Lease::columns($now->copy()->addMinutes($minutes)),
                ...SiteZone::event('created', $now),
                'updated_at' => $now,
            ]);
            $this->journal->record($codeId, 'promo_reserved', Journal::SYSTEM, ['use' => $uuid, 'promotion' => (int) $promotion->id]);
        });

        return $this->find($uuid);
    }

    /**
     * Before the order is saved: the reservation must still be held by the session. Moves it to
     * the customer key of the order (a guest's email is known only now), records the discount and
     * gives it time to see its order created. An expired reservation is taken again if a slot is
     * free, under a new id. `$orderRef` (the order identifier, set before the order has an id)
     * lets reconciliation find the order if its OrderCreated event never arrives.
     *
     * @throws PromoRefused
     */
    public function confirm(string $uuid, ?string $sessionHash, string $customerKey, int $discountMinor, string $currency, int $minutes, ?string $orderRef = null): object
    {
        $row = $this->find($uuid);

        if ($row === null || ($sessionHash !== null && $row->session_hash !== $sessionHash) || !in_array($row->status, [self::RESERVED, self::EXPIRED], true)) {
            throw new PromoRefused(PromoRedeemer::INVALID);
        }

        if ($row->status === self::RESERVED && Lease::over($row)) {
            $this->release($uuid, self::EXPIRED);
            $row = $this->find($uuid);
        }

        if ($row->status !== self::RESERVED) {
            $promotion = DB::table('avoucher_promotions')->where('id', $row->promotion_id)->first();
            $row = $this->reserve($promotion, (int) $row->code_id, (string) $row->customer_key, $sessionHash, $minutes);
        }

        $promotion = DB::table('avoucher_promotions')->where('id', $row->promotion_id)->first();
        $limit = $promotion->max_uses_per_customer === null ? null : (int) $promotion->max_uses_per_customer;

        DB::transaction(function () use ($row, $customerKey, $limit, $discountMinor, $currency, $minutes, $orderRef): void {
            if ($customerKey !== $row->customer_key) {
                $this->moveCustomer($row, $customerKey, $limit);
            }

            $now = Carbon::now();
            $updated = DB::table('avoucher_promo_uses')->where('id', $row->id)->where('status', self::RESERVED)->update([
                'customer_key' => $customerKey,
                'discount_minor' => $discountMinor,
                'currency' => strtoupper($currency),
                'order_ref' => $orderRef === null || $orderRef === '' ? null : mb_substr($orderRef, 0, 191),
                // The older column of the new limit is in the website's zone of now.
                ...Lease::columns($now->copy()->addMinutes($minutes)),
                'day_zone' => SiteZone::name(),
                'day_zone_from' => SiteZone::RECORDED,
                'updated_at' => $now,
            ]);

            if ($updated !== 1) {
                throw new PromoRefused(PromoRedeemer::INVALID);
            }
        });

        return $this->find((string) $row->uuid);
    }

    /**
     * Binds a use to its order once the order exists: no expiry from now on. A use that expired
     * meanwhile is counted again, because the order carries the discount.
     */
    public function attach(string $uuid, string $orderSource, string $orderLocalId, string $environment): bool
    {
        for ($attempt = 0; $attempt < self::RETRIES; $attempt++) {
            $row = $this->find($uuid);

            if ($row === null) {
                return false;
            }

            if ($row->order_local_id !== null) {
                return $row->order_source === $orderSource && $row->order_local_id === $orderLocalId;
            }

            if (!in_array($row->status, [self::RESERVED, self::EXPIRED, self::RELEASED], true)) {
                return false;
            }

            $done = DB::transaction(function () use ($row, $orderSource, $orderLocalId, $environment): bool {
                $now = Carbon::now();
                $flipped = DB::table('avoucher_promo_uses')->where('id', $row->id)->where('status', $row->status)->whereNull('order_local_id')->update([
                    'status' => self::ATTACHED,
                    'order_source' => mb_substr($orderSource, 0, 32),
                    'order_local_id' => mb_substr($orderLocalId, 0, 64),
                    'environment' => $environment,
                    'expires_at' => null,
                    'expires_ts' => null,
                    ...SiteZone::event('attached', $now),
                    'updated_at' => $now,
                ]);

                if ($flipped !== 1) {
                    return false;
                }

                if ($row->status !== self::RESERVED) {
                    $this->bump($row, 'reserved_count', 1);
                }

                $this->journal->record((int) $row->code_id, 'promo_attached', Journal::SYSTEM, ['use' => (string) $row->uuid, 'order_source' => $orderSource, 'order_local_id' => $orderLocalId]);

                return true;
            });

            if ($done) {
                return true;
            }
        }

        return false;
    }

    /**
     * The order was paid: its uses count, exactly once. Idempotent.
     *
     * @return int uses counted now
     */
    public function useOrder(string $orderSource, string $orderLocalId): int
    {
        $counted = 0;

        foreach ($this->forOrder($orderSource, $orderLocalId) as $row) {
            $counted += $this->transition((string) $row->uuid, [self::RESERVED, self::ATTACHED, self::EXPIRED, self::RELEASED], self::USED) ? 1 : 0;
        }

        return $counted;
    }

    /**
     * The order was cancelled or deleted: held uses are released, used ones give the use back.
     *
     * @return int uses changed now
     */
    public function cancelOrder(string $orderSource, string $orderLocalId): int
    {
        $changed = 0;

        foreach ($this->forOrder($orderSource, $orderLocalId) as $row) {
            $changed += ($this->transition((string) $row->uuid, self::HOLDING, self::RELEASED) || $this->transition((string) $row->uuid, [self::USED], self::CANCELLED)) ? 1 : 0;
        }

        return $changed;
    }

    /** Ends a held use without an order use: `released` (removed) or `expired`. False when it was not held. */
    public function release(string $uuid, string $status = self::RELEASED, ?string $sessionHash = null): bool
    {
        if ($sessionHash !== null && $this->find($uuid)?->session_hash !== $sessionHash) {
            return false;
        }

        return $this->transition($uuid, self::HOLDING, $status);
    }

    /** Expires reservations past their time, of one promotion or (in batches) of all; returns how many. */
    public function sweep(?int $promotionId = null, int $limit = 200): int
    {
        $rows = Lease::overdue(DB::table('avoucher_promo_uses')->where('status', self::RESERVED)
            ->when($promotionId !== null, static fn ($q) => $q->where('promotion_id', $promotionId)), $limit);
        $expired = 0;

        foreach ($rows as $row) {
            $expired += $this->transition((string) $row->uuid, [self::RESERVED], self::EXPIRED) ? 1 : 0;
        }

        return $expired;
    }

    public function find(string $uuid): ?object
    {
        return DB::table('avoucher_promo_uses')->where('uuid', $uuid)->first();
    }

    /** @return list<object> */
    public function forOrder(string $orderSource, string $orderLocalId): array
    {
        return DB::table('avoucher_promo_uses')->where('order_source', $orderSource)->where('order_local_id', $orderLocalId)->orderBy('id')->get()->all();
    }

    /**
     * Orders whose uses still wait for payment or cancellation, for reconciliation.
     *
     * @return list<array{source: string, local_id: string}>
     */
    public function openOrders(int $limit = 200, int $afterId = 0): array
    {
        return DB::table('avoucher_promo_uses')->where('status', self::ATTACHED)->where('id', '>', $afterId)->orderBy('id')->limit($limit)
            ->get(['id', 'order_source', 'order_local_id'])
            ->map(static fn ($row) => ['id' => (int) $row->id, 'source' => (string) $row->order_source, 'local_id' => (string) $row->order_local_id])->all();
    }

    /**
     * Uses confirmed for an order that never got bound to it (its OrderCreated event was lost):
     * the order identifier, for reconciliation.
     *
     * @return list<array{id: int, uuid: string, order_ref: string}>
     */
    public function unboundOrders(int $limit = 200, int $afterId = 0): array
    {
        // A week back is plenty for a scheduled command; older ones belong to orders that were never saved.
        return DB::table('avoucher_promo_uses')->whereIn('status', [self::RESERVED, self::EXPIRED])->whereNotNull('order_ref')->whereNull('order_local_id')
            ->where('updated_at', '>=', Carbon::now()->subDays(7))->where('id', '>', $afterId)->orderBy('id')->limit($limit)->get(['id', 'uuid', 'order_ref'])
            ->map(static fn ($row) => ['id' => (int) $row->id, 'uuid' => (string) $row->uuid, 'order_ref' => (string) $row->order_ref])->all();
    }

    /**
     * Moves a use from one of `$from` to `$to`, adjusting the counters once.
     *
     * @param list<string> $from
     */
    private function transition(string $uuid, array $from, string $to): bool
    {
        for ($attempt = 0; $attempt < self::RETRIES; $attempt++) {
            $row = $this->find($uuid);

            if ($row === null || !in_array($row->status, $from, true)) {
                return false;
            }

            $done = DB::transaction(function () use ($row, $to): bool {
                $now = Carbon::now();
                $stamp = match ($to) {
                    self::USED => SiteZone::event('used', $now),
                    self::RELEASED, self::EXPIRED, self::CANCELLED => SiteZone::event('released', $now),
                    default => [],
                };
                $flipped = DB::table('avoucher_promo_uses')->where('id', $row->id)->where('status', $row->status)
                    ->update(['status' => $to, 'updated_at' => $now] + $stamp);

                if ($flipped !== 1) {
                    return false;
                }

                $held = in_array($row->status, self::HOLDING, true);

                if ($held) {
                    $this->bump($row, 'reserved_count', -1);
                }

                if ($to === self::USED) {
                    $this->bump($row, 'used_count', 1);
                } elseif ($row->status === self::USED) {
                    $this->bump($row, 'used_count', -1);
                }

                $this->journal->record((int) $row->code_id, 'promo_' . $to, Journal::SYSTEM, array_filter([
                    'use' => (string) $row->uuid, 'promotion' => (int) $row->promotion_id, 'discount_minor' => (int) $row->discount_minor,
                    'currency' => $row->currency, 'order_source' => $row->order_source, 'order_local_id' => $row->order_local_id,
                ], static fn ($value) => $value !== null));

                return true;
            });

            if ($done) {
                return true;
            }
        }

        return false;
    }

    /**
     * The conditional increments of a new slot; a lost one throws and rolls the others back.
     *
     * @throws PromoRefused
     */
    private function take(int $promotionId, int $codeId, string $customerKey, ?int $perCustomer): void
    {
        $now = Carbon::now();

        if (DB::table('avoucher_promo_codes')->where('code_id', $codeId)
            ->whereRaw('(max_uses IS NULL OR used_count + reserved_count < max_uses)')->increment('reserved_count') !== 1) {
            // A used-up single-use code answers like an unknown one.
            throw new PromoRefused(PromoRedeemer::INVALID);
        }

        if (DB::table('avoucher_promotions')->where('id', $promotionId)->where('status', PromoRepository::ACTIVE)
            ->whereRaw('(max_uses IS NULL OR used_count + reserved_count < max_uses)')->increment('reserved_count', 1, ['updated_at' => $now]) !== 1) {
            throw new PromoRefused(PromoRedeemer::EXHAUSTED);
        }

        $this->takeCustomer($promotionId, $customerKey, $perCustomer);
    }

    /** @throws PromoRefused */
    private function takeCustomer(int $promotionId, string $customerKey, ?int $perCustomer): void
    {
        DB::table('avoucher_promo_customers')->insertOrIgnore(['promotion_id' => $promotionId, 'customer_key' => $customerKey, 'used_count' => 0, 'reserved_count' => 0]);

        if (DB::table('avoucher_promo_customers')->where('promotion_id', $promotionId)->where('customer_key', $customerKey)
            ->when($perCustomer !== null, static fn ($q) => $q->whereRaw('used_count + reserved_count < ?', [$perCustomer]))
            ->increment('reserved_count') !== 1) {
            throw new PromoRefused(PromoRedeemer::CUSTOMER_LIMIT);
        }
    }

    /** @throws PromoRefused */
    private function moveCustomer(object $row, string $customerKey, ?int $perCustomer): void
    {
        $this->takeCustomer((int) $row->promotion_id, $customerKey, $perCustomer);
        DB::table('avoucher_promo_customers')->where('promotion_id', $row->promotion_id)->where('customer_key', $row->customer_key)
            ->where('reserved_count', '>', 0)->decrement('reserved_count');
    }

    /** Adds `$by` to one counter of the code, the promotion and the use's customer. */
    private function bump(object $row, string $column, int $by): void
    {
        $now = Carbon::now();
        $guard = static fn ($q) => $by < 0 ? $q->where($column, '>=', -$by) : $q;

        $guard(DB::table('avoucher_promo_codes')->where('code_id', $row->code_id))->increment($column, $by);
        $guard(DB::table('avoucher_promotions')->where('id', $row->promotion_id))->increment($column, $by, ['updated_at' => $now]);
        DB::table('avoucher_promo_customers')->insertOrIgnore(['promotion_id' => $row->promotion_id, 'customer_key' => $row->customer_key, 'used_count' => 0, 'reserved_count' => 0]);
        $guard(DB::table('avoucher_promo_customers')->where('promotion_id', $row->promotion_id)->where('customer_key', $row->customer_key))->increment($column, $by);
    }
}
