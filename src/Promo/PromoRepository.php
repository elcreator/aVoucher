<?php

namespace Elcreator\aVoucher\Promo;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Elcreator\aFina\Events\Money;
use Elcreator\aVoucher\Codes\CodeRepository;
use Elcreator\aVoucher\Codes\CodeType;
use Elcreator\aVoucher\Codes\CodeVault;
use Elcreator\aVoucher\Codes\Journal;
use Elcreator\aVoucher\Support\SiteZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Promotions and their codes. A promotion is the discount rule; it has any number of codes: a
 * chosen public code (`SUMMER10`, shared by everyone) and/or generated single-use codes for a
 * campaign. Every code is found by its keyed hash; a chosen code is public, so it also keeps a
 * display copy, while a generated code is a secret like a gift card code (last 4 only).
 */
final class PromoRepository
{
    public const ACTIVE = 'active';
    public const DISABLED = 'disabled';

    public function __construct(private CodeRepository $codes, private Journal $journal, private PromoSettings $settings)
    {
    }

    /**
     * @param array{name: string, type: string, percent_bp?: int|null, amount_minor?: int|null, currency?: string|null,
     *     min_subtotal_minor?: int|null, skus?: list<string>, category_ids?: list<int>, max_uses?: int|null,
     *     max_uses_per_customer?: int|null, starts_at?: CarbonInterface|null, ends_at?: CarbonInterface|null,
     *     stackable?: bool, include_shipping?: bool} $data
     * @return object the promotion row
     */
    public function create(array $data, string $actor): object
    {
        $currency = isset($data['currency']) && $data['currency'] !== '' ? strtoupper((string) $data['currency']) : null;
        $skus = array_values(array_unique(array_filter(array_map(static fn ($sku) => strtoupper(trim((string) $sku)), $data['skus'] ?? []), static fn ($sku) => $sku !== '')));
        $categories = array_values(array_unique(array_filter(array_map('intval', $data['category_ids'] ?? []), static fn (int $id) => $id > 0)));
        $rule = new PromoRule((string) $data['type'], $data['percent_bp'] ?? null, $data['amount_minor'] ?? null, $currency, $data['min_subtotal_minor'] ?? null,
            $skus, $categories, (bool) ($data['include_shipping'] ?? false), (bool) ($data['stackable'] ?? false));
        $name = trim((string) $data['name']);

        foreach (['max_uses', 'max_uses_per_customer'] as $limit) {
            if (isset($data[$limit]) && (int) $data[$limit] < 1) {
                throw new \InvalidArgumentException('A usage limit is at least 1; leave it out for no limit.');
            }
        }

        if ($name === '') {
            throw new \InvalidArgumentException('A promotion needs a name.');
        }

        if (isset($data['starts_at'], $data['ends_at']) && $data['ends_at']->getTimestamp() <= $data['starts_at']->getTimestamp()) {
            throw new \InvalidArgumentException('A promotion ends after it starts.');
        }

        $uuid = (string) Str::uuid();
        $now = Carbon::now();
        $id = (int) DB::table('avoucher_promotions')->insertGetId([
            'uuid' => $uuid,
            'issuer' => mb_substr($this->settings->issuer, 0, 64),
            'name' => mb_substr($name, 0, 191),
            'status' => self::ACTIVE,
            'discount_type' => $rule->type,
            'percent_bp' => $rule->type === PromoRule::PERCENT ? $rule->percentBp : null,
            'amount_minor' => $rule->type === PromoRule::FIXED ? $rule->amountMinor : null,
            'currency' => $rule->currency,
            'min_subtotal_minor' => $rule->minSubtotalMinor,
            'skus' => $skus === [] ? null : json_encode($skus, JSON_THROW_ON_ERROR),
            'category_ids' => $categories === [] ? null : json_encode($categories, JSON_THROW_ON_ERROR),
            'max_uses' => isset($data['max_uses']) ? (int) $data['max_uses'] : null,
            'max_uses_per_customer' => isset($data['max_uses_per_customer']) ? (int) $data['max_uses_per_customer'] : null,
            ...PromoWindow::columns($data['starts_at'] ?? null, $data['ends_at'] ?? null),
            'stackable' => $rule->stackable,
            'include_shipping' => $rule->includeShipping,
            'created_by' => mb_substr($actor === '' ? Journal::SYSTEM : $actor, 0, 64),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->journal->record(null, 'promo_created', $actor, ['promotion' => $id, 'uuid' => $uuid]);

        return $this->find($id);
    }

    /**
     * Adds a chosen public code, such as `SUMMER10`, that any number of customers may use
     * (within the promotion's limits).
     */
    public function addChosenCode(int $promotionId, string $code, string $actor): object
    {
        $promotion = $this->find($promotionId) ?? throw new \InvalidArgumentException('No such promotion.');
        $this->codes->warmUp();

        return DB::transaction(function () use ($promotion, $code, $actor): object {
            $issued = $this->codes->createChosen($code, CodeType::PROMO, (string) $promotion->issuer, CodeRepository::LIVE, null, ['promotion' => (int) $promotion->id]);
            DB::table('avoucher_promo_codes')->insert([
                'code_id' => $issued->id,
                'promotion_id' => $promotion->id,
                'display' => mb_substr(strtoupper(trim($code)), 0, 32),
                'max_uses' => null,
                'created_at' => Carbon::now(),
            ]);
            $this->journal->record($issued->id, 'promo_code_added', $actor, ['promotion' => (int) $promotion->id]);

            return DB::table('avoucher_promo_codes')->where('code_id', $issued->id)->first();
        });
    }

    /**
     * Generates single-use codes and writes one per line to `$out`, an already opened stream.
     * The codes exist only there and as keyed hashes; nothing logs them.
     *
     * @param resource $out
     * @return array{batch: string, count: int}
     */
    public function generate(int $promotionId, int $count, $out, string $actor): array
    {
        $promotion = $this->find($promotionId) ?? throw new \InvalidArgumentException('No such promotion.');

        if ($count < 1 || $count > $this->settings->generateMax) {
            throw new \InvalidArgumentException("Generate 1 to {$this->settings->generateMax} codes at a time.");
        }

        $this->codes->warmUp();
        $batch = (string) Str::uuid();
        $made = 0;

        foreach (array_chunk(range(1, $count), 500) as $chunk) {
            $codes = DB::transaction(function () use ($chunk, $promotion, $batch): array {
                $codes = [];

                foreach ($chunk as $unused) {
                    $issued = $this->codes->create(CodeType::PROMO, (string) $promotion->issuer, CodeRepository::LIVE, null, ['promotion' => (int) $promotion->id, 'batch' => $batch]);
                    DB::table('avoucher_promo_codes')->insert([
                        'code_id' => $issued->id,
                        'promotion_id' => $promotion->id,
                        'display' => null,
                        'max_uses' => 1,
                        'batch' => $batch,
                        'created_at' => Carbon::now(),
                    ]);
                    $codes[] = $issued->code;
                }

                return $codes;
            });

            if (fwrite($out, implode("\n", $codes) . "\n") === false) {
                throw new \RuntimeException('The codes could not be written; the codes of this chunk are unusable, generate again.');
            }

            $made += count($codes);
        }

        $this->journal->record(null, 'promo_generated', $actor, ['promotion' => (int) $promotion->id, 'batch' => $batch, 'count' => $made]);

        return ['batch' => $batch, 'count' => $made];
    }

    public function disable(int $promotionId, string $actor, string $reason = ''): bool
    {
        $changed = DB::table('avoucher_promotions')->where('id', $promotionId)->where('status', self::ACTIVE)
            ->update(['status' => self::DISABLED, 'updated_at' => Carbon::now()]);

        if ($changed > 0) {
            $this->journal->record(null, 'promo_disabled', $actor, ['promotion' => $promotionId, 'reason' => mb_substr($reason, 0, 191)]);
        }

        return $changed > 0;
    }

    public function find(int $id): ?object
    {
        return DB::table('avoucher_promotions')->where('id', $id)->first();
    }

    /** The code row (with its promotion id and display copy) of a promo code. */
    public function code(int $codeId): ?object
    {
        return DB::table('avoucher_promo_codes')->where('code_id', $codeId)->first();
    }

    /** Active and inside its validity window. */
    public static function running(object $promotion): bool
    {
        return $promotion->status === self::ACTIVE && PromoWindow::contains($promotion, Carbon::now());
    }

    /** How a code is shown to the customer and managers: a chosen public code as typed, a generated one by its last 4. */
    public static function label(?object $promoCode, string $last4): string
    {
        return $promoCode !== null && is_string($promoCode->display) && $promoCode->display !== '' ? $promoCode->display : CodeVault::mask($last4);
    }

    /**
     * Usage per promotion: counters, codes, and the discount given by paid orders.
     *
     * @return list<array<string, mixed>>
     */
    public function stats(?int $promotionId = null): array
    {
        $rows = DB::table('avoucher_promotions')->when($promotionId !== null, static fn ($q) => $q->where('id', $promotionId))->orderBy('id')->get();
        $out = [];

        foreach ($rows as $row) {
            $codes = DB::table('avoucher_promo_codes')->where('promotion_id', $row->id);
            $given = DB::table('avoucher_promo_uses')->where('promotion_id', $row->id)->where('status', PromoUsage::USED)
                ->groupBy('currency')->selectRaw('currency, SUM(discount_minor) as total, COUNT(*) as uses')->get();
            $out[] = [
                'id' => (int) $row->id,
                'uuid' => (string) $row->uuid,
                'name' => (string) $row->name,
                'status' => self::running($row) ? 'running' : ((string) $row->status === self::ACTIVE ? 'outside window' : (string) $row->status),
                'discount' => PromoRule::fromRow($row)->offer(),
                'codes' => (clone $codes)->count(),
                'single_use_codes' => (clone $codes)->where('max_uses', 1)->count(),
                'public_codes' => (clone $codes)->whereNotNull('display')->pluck('display')->all(),
                'used' => (int) $row->used_count,
                'reserved' => (int) $row->reserved_count,
                'max_uses' => $row->max_uses === null ? null : (int) $row->max_uses,
                'max_uses_per_customer' => $row->max_uses_per_customer === null ? null : (int) $row->max_uses_per_customer,
                'test_orders' => DB::table('avoucher_promo_uses')->where('promotion_id', $row->id)->where('status', PromoUsage::USED)->where('environment', 'test')->count(),
                'given' => $given->map(static fn ($g) => (new Money((int) $g->total, (string) $g->currency))->toDecimalString() . ' ' . $g->currency)->all(),
                'starts_at' => PromoWindow::starts($row)?->toIso8601String(),
                'ends_at' => PromoWindow::ends($row)?->toIso8601String(),
                'day_zone' => SiteZone::of($row),
                'unclear' => PromoWindow::unclear($row),
            ];
        }

        return $out;
    }
}
