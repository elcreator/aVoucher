<?php

use Carbon\Carbon;
use Elcreator\aVoucher\Accounting\Expiries;
use Elcreator\aVoucher\Accounting\LiabilityLedger;
use Elcreator\aVoucher\Accounting\Movement;
use Elcreator\aVoucher\Accounting\Treatment;
use Elcreator\aVoucher\Accounting\Treatments;
use Elcreator\aVoucher\GiftCards\GiftCardVoids;
use Elcreator\aVoucher\Promo\Basket;
use Elcreator\aVoucher\Promo\BasketLine;
use Elcreator\aVoucher\Promo\PromoRedeemer;
use Elcreator\aVoucher\Promo\PromoRepository;
use Elcreator\aVoucher\Redemption\GiftCardBalance;
use Illuminate\Support\Facades\DB;

const AVOUCHER_MPV_MAPPING = ['multi_purpose' => ['issue' => ['account' => '2851', 'tax_code' => 'MPV'], '*' => ['account' => '2851']]];

beforeEach(function () {
    Carbon::setTestNow('2026-12-22 10:00:00');
    $this->app = avoucherBoot(['gift_cards.skus' => ['GIFT-100', 'GIFT-SPV', 'GIFT-25'], 'accounting.mappings' => AVOUCHER_MPV_MAPPING,
        'accounting.expiry_release' => 'automatic']);
    $this->treatments = app(Treatments::class);
    $this->balance = app(GiftCardBalance::class);
});

afterEach(function () {
    Carbon::setTestNow();
});

/** Issues the cards of one paid order through the real consumer; returns their code ids, oldest first. */
function avoucherIssue(string $sku, int $minor, string $orderId = '1001', string $environment = 'live'): array
{
    $app = Illuminate\Container\Container::getInstance();
    avoucherShop($app, avoucherOrder([avoucherLine($sku, '1', $minor)], $orderId, $environment));
    avoucherDeliver($app, avoucherCapture($orderId, $environment), $environment === 'live' ? AVOUCHER_LIVE : AVOUCHER_TEST);

    return DB::table('avoucher_gift_cards')->where('order_local_id', $orderId)->orderBy('code_id')->pluck('code_id')->map(static fn ($id) => (int) $id)->all();
}

/** Holds the card and pays `minor` of an order with it. */
function avoucherPay(int $codeId, int $minor, string $orderId = '2001', ?Closure $ledger = null): ?Elcreator\aVoucher\Redemption\Capture
{
    $balance = app(GiftCardBalance::class);
    $hold = $balance->hold(DB::table('avoucher_codes')->where('id', $codeId)->first(), null, 30);

    return $balance->capture($hold->uuid, $minor, null, 'scommerce', $orderId, 'final', $ledger);
}

/** @return list<array<string, mixed>> */
function avoucherMovements(int $codeId): array
{
    return app(LiabilityLedger::class)->forCard($codeId);
}

function avoucherApprove(string $sku, string $treatment, string $from = '2026-01-01'): object
{
    return app(Treatments::class)->approve('shop', $sku, $treatment, $from, 'Accountant approved on 2026-12-01', 'mgr:1');
}

it('follows a 100 EUR card through a 40 EUR redemption, its reversal and a later use', function () {
    avoucherApprove('GIFT-*', Treatment::MULTI_PURPOSE);
    [$card] = avoucherIssue('GIFT-100', 10000);

    $first = avoucherPay($card, 4000);
    app(GiftCardBalance::class)->credit($first->uuid, null, 'cancel:2001', 'mgr:1', 'Order 2001 cancelled');
    $later = avoucherPay($card, 7000, '2002');

    $movements = avoucherMovements($card);
    $uuid = DB::table('avoucher_codes')->where('id', $card)->value('uuid');

    expect(array_column($movements, 'kind'))->toBe(['issue', 'redemption', 'restoration', 'redemption'])
        ->and(array_column($movements, 'amount_minor'))->toBe([10000, -4000, 4000, -7000])
        ->and(array_column($movements, 'liability_minor'))->toBe([10000, 6000, 10000, 3000])
        ->and(array_column($movements, 'partial'))->toBe([false, true, false, true])
        ->and(array_column($movements, 'role'))->toBe(['liability', 'payment', 'liability', 'payment'])
        ->and(array_unique(array_column($movements, 'tax_point')))->toBe(['redemption'])
        ->and(array_unique(array_column($movements, 'treatment')))->toBe(['multi_purpose'])
        ->and(array_unique(array_map(static fn (array $m) => $m['card']['id'], $movements)))->toBe([$uuid])
        ->and($movements[0]['card']['mask'])->toMatch('/^\*{4}-[0-9A-Z]{4}$/')
        ->and($movements[0]['mapping'])->toBe(['account' => '2851', 'tax_code' => 'MPV'])
        ->and($movements[1]['mapping'])->toBe(['account' => '2851', 'tax_code' => null])
        ->and($movements[1]['redemption'])->toBe($first->uuid)
        ->and($movements[2]['redemption'])->toBe($first->uuid)
        ->and($movements[2]['credit'])->not->toBeNull()
        ->and($movements[3]['redemption'])->toBe($later->uuid)
        ->and($movements[3]['order'])->toBe(['source' => 'scommerce', 'id' => '2002'])
        ->and(app(LiabilityLedger::class)->liability($card))->toBe(3000)
        ->and((int) avoucherCardRow($card)->balance_minor)->toBe(3000);

    // No redemption secret anywhere: not in the stored rows, not in what a consumer reads.
    $code = app(Elcreator\aVoucher\Storefront\Storefront::class)->thankYou(['orderNumber' => '1001'])['cards'][0]['code'];
    $plain = str_replace('-', '', $code);
    $exported = json_encode(app(LiabilityLedger::class)->since());
    expect($exported)->not->toContain($code)->not->toContain($plain)
        ->and(avoucherDatabaseDump())->not->toContain($code)->not->toContain($plain);
});

it('records each movement once on retries and leaves none when the change rolls back', function () {
    avoucherApprove('*', Treatment::MULTI_PURPOSE);
    [$card] = avoucherIssue('GIFT-100', 10000);
    avoucherDeliver($this->app, avoucherCapture('1001'));

    $hold = $this->balance->hold(DB::table('avoucher_codes')->where('id', $card)->first(), null, 30);
    $failing = static function (): void {
        throw new RuntimeException('ledger down');
    };

    expect(fn () => $this->balance->capture($hold->uuid, 4000, null, 'scommerce', '2001', 'final', $failing))->toThrow(RuntimeException::class);
    expect(array_column(avoucherMovements($card), 'kind'))->toBe(['issue']);

    $capture = $this->balance->capture($hold->uuid, 4000, null, 'scommerce', '2001', 'final');
    $again = $this->balance->capture($hold->uuid, 4000, null, 'scommerce', '2001', 'final');
    $this->balance->credit($capture->uuid, 1000, 'refund-1', 'mgr:1');
    $this->balance->credit($capture->uuid, 1000, 'refund-1', 'mgr:1');

    expect($again)->toBeNull()
        ->and(array_column(avoucherMovements($card), 'kind'))->toBe(['issue', 'redemption', 'restoration'])
        ->and(app(LiabilityLedger::class)->liability($card))->toBe(7000);
});

it('keeps the cards of a split tender apart and opens the ledger of a card issued before movements', function () {
    avoucherApprove('*', Treatment::MULTI_PURPOSE);
    [$new] = avoucherIssue('GIFT-100', 10000);
    $old = avoucherCard(5000)['id']; // issued before this version: no classification, no movement

    avoucherPay($new, 10000, '3001');
    avoucherPay($old, 3000, '3001');
    // The rest of order 3001 is paid by another method and is not a movement of any card.

    $newMoves = avoucherMovements($new);
    $oldMoves = avoucherMovements($old);

    expect(array_column($newMoves, 'kind'))->toBe(['issue', 'redemption'])
        ->and(array_column($newMoves, 'liability_minor'))->toBe([10000, 0])
        ->and($newMoves[1]['partial'])->toBeFalse()
        ->and(array_column($oldMoves, 'kind'))->toBe(['opening', 'redemption'])
        ->and(array_column($oldMoves, 'amount_minor'))->toBe([5000, -3000])
        ->and(array_column($oldMoves, 'treatment'))->toBe(['unknown', 'unknown'])
        ->and(array_column($oldMoves, 'role'))->toBe(['review', 'review'])
        ->and(array_column($oldMoves, 'mapping'))->toBe([null, null])
        ->and(DB::table('avoucher_liability_movements')->where('order_local_id', '3001')->sum('amount_minor'))->toBe(-13000);
});

it('tells single-purpose from multi-purpose by the most specific rule and never taxes a single-purpose voucher twice', function () {
    avoucherApprove('GIFT-*', Treatment::MULTI_PURPOSE);
    avoucherApprove('GIFT-SPV', Treatment::SINGLE_PURPOSE);
    [$spv] = avoucherIssue('GIFT-SPV', 5000, '1001');
    [$mpv] = avoucherIssue('GIFT-100', 5000, '1002');
    avoucherPay($spv, 2000);

    $moves = avoucherMovements($spv);

    expect($this->treatments->latest($spv)->treatment)->toBe(Treatment::SINGLE_PURPOSE)
        ->and($this->treatments->latest($mpv)->treatment)->toBe(Treatment::MULTI_PURPOSE)
        ->and(array_column($moves, 'tax_point'))->toBe(['issue', 'issue'])
        ->and(array_column($moves, 'role'))->toBe(['liability', 'payment'])
        // Nothing mapped for single-purpose: the movement waits for the accountant instead of guessing.
        ->and(array_column($moves, 'mapping'))->toBe([null, null])
        ->and($this->treatments->history($spv)[0])->toMatchArray(['value' => 'single_purpose', 'entity' => 'shop', 'source' => 'rule',
            'effective_from' => '2026-12-22', 'reason' => 'Accountant approved on 2026-12-01']);
});

it('keeps a promotional card redemption a discount and a promo code out of the liabilities', function () {
    avoucherApprove('*', Treatment::PROMOTIONAL);
    [$card] = avoucherIssue('GIFT-25', 2500);
    avoucherPay($card, 1000);

    $promos = app(PromoRepository::class);
    $promotion = $promos->create(['name' => 'Summer', 'type' => 'percent', 'percent_bp' => 1000], 'test');
    $promos->addChosenCode((int) $promotion->id, 'SUMMER10', 'test');
    $applied = app(PromoRedeemer::class)->apply('SUMMER10', new Basket('EUR', [new BasketLine('1:0', ['SHIRT'], 5000)]));

    expect($applied->ok())->toBeTrue()
        ->and(array_column(avoucherMovements($card), 'role'))->toBe(['memo', 'discount'])
        ->and(DB::table('avoucher_liability_movements')->count())->toBe(2);
});

it('keeps an unknown card for review until a manager classifies it, from its own effective date', function () {
    [$card] = avoucherIssue('GIFT-100', 10000);
    avoucherPay($card, 4000);

    expect($this->treatments->latest($card)->treatment)->toBe(Treatment::UNKNOWN)
        ->and(array_column(avoucherMovements($card), 'role'))->toBe(['review', 'review'])
        ->and(Treatments::unknownQuery(DB::table('avoucher_codes as c'))->pluck('c.id')->all())->toBe([$card]);

    // A consumer reading by cursor has seen both movements as `review`.
    $ledger = app(LiabilityLedger::class);
    $seen = $ledger->since();
    $before = avoucherMovements($card);
    $classification = $this->treatments->classify($card, Treatment::MULTI_PURPOSE, '2026-12-22', 'shop', 'Usable for any goods', 'mgr:1');
    $ledger->classified($card, $classification, 'mgr:1');
    $ledger->classified($card, $classification, 'mgr:1');
    $after = avoucherMovements($card);
    $next = $ledger->since($seen['next'])['movements'];

    expect(array_column($after, 'treatment'))->toBe(['multi_purpose', 'multi_purpose', 'multi_purpose'])
        ->and(array_column($after, 'kind'))->toBe(['issue', 'redemption', 'classification'])
        ->and(array_column($after, 'classified_later'))->toBe([true, true, false])
        ->and(array_column($after, 'mapping_source'))->toBe(['classification', 'classification', 'recorded'])
        ->and($after[0]['mapping'])->toBe(['account' => '2851', 'tax_code' => 'MPV'])
        ->and($after[1]['mapping'])->toBe(['account' => '2851', 'tax_code' => null])
        ->and($after[0]['payload_hash'])->not->toBe($before[0]['payload_hash'])
        // The cursor shows the decision; then the consumer re-reads the card.
        ->and($next)->toHaveCount(1)
        ->and($next[0])->toMatchArray(['kind' => 'classification', 'amount_minor' => 0, 'liability_minor' => 6000, 'role' => 'memo',
            'treatment' => 'multi_purpose', 'classification' => $classification->uuid])
        ->and(DB::table('avoucher_liability_movements')->where('kind', '!=', 'classification')->pluck('treatment')->unique()->all())->toBe(['unknown'])
        ->and(Treatments::unknownQuery(DB::table('avoucher_codes as c'))->count())->toBe(0);

    // A later mapping change moves nothing that was already decided.
    $this->app['config']->set('cms.settings.aVoucher.accounting.mappings', ['multi_purpose' => ['*' => ['account' => '3790']]]);
    $this->app->forgetInstance(LiabilityLedger::class);
    expect(array_column(avoucherMovements($card), 'payload_hash'))->toBe(array_column($after, 'payload_hash'));
});

it('gives a consumer every movement of a card, page by page, after its classification', function () {
    [$card] = avoucherIssue('GIFT-100', 10000);
    avoucherPay($card, 1000, '2001');
    avoucherPay($card, 1000, '2002');
    avoucherPay($card, 1000, '2003');
    $ledger = app(LiabilityLedger::class);
    $classification = $this->treatments->classify($card, Treatment::MULTI_PURPOSE, '2026-12-22', 'shop', 'Usable for any goods', 'mgr:1');
    $ledger->classified($card, $classification, 'mgr:1');
    $uuid = (string) DB::table('avoucher_codes')->where('id', $card)->value('uuid');

    $read = [];
    $after = 0;
    $pages = 0;

    do {
        $page = $ledger->history($uuid, $after, 2);
        $read = [...$read, ...$page['movements']];
        $after = $page['next'];
        $pages++;
    } while ($page['movements'] !== []);

    // The newest-first card view cannot reach the oldest movements; the pages can, each once.
    expect(array_column($ledger->forCard($card, 2), 'kind'))->toBe(['redemption', 'classification'])
        ->and($pages)->toBe(4)
        ->and(array_column($read, 'kind'))->toBe(['issue', 'redemption', 'redemption', 'redemption', 'classification'])
        ->and(array_column($read, 'classified_later'))->toBe([true, true, true, true, false])
        ->and(array_unique(array_column($read, 'treatment')))->toBe(['multi_purpose'])
        ->and(array_column($read, 'payload_hash'))->toBe(array_column($ledger->forCard($card), 'payload_hash'))
        ->and($ledger->history($uuid, $after, 2))->toBe(['movements' => [], 'next' => $after])
        ->and($ledger->history('00000000-0000-4000-8000-000000000000'))->toBe(['movements' => [], 'next' => 0]);
});

it('keeps the first classification of an unknown movement when the card is classified again for the same day', function () {
    [$card] = avoucherIssue('GIFT-100', 10000);
    $ledger = app(LiabilityLedger::class);
    $first = $this->treatments->classify($card, Treatment::MULTI_PURPOSE, '2026-12-22', 'shop', 'Usable for any goods', 'mgr:1');
    $ledger->classified($card, $first, 'mgr:1');
    $booked = avoucherMovements($card)[0];
    $second = $this->treatments->classify($card, Treatment::SINGLE_PURPOSE, '2026-12-22', 'shop', 'Only for the spa', 'mgr:2');
    $ledger->classified($card, $second, 'mgr:2');
    avoucherPay($card, 1000);
    $after = avoucherMovements($card);

    // A consumer may have booked the issue under the first decision: the second one changes later movements only.
    expect($after[0])->toBe($booked)
        ->and($booked)->toMatchArray(['kind' => 'issue', 'treatment' => 'multi_purpose', 'classification' => $first->uuid, 'classified_later' => true])
        ->and(array_column($after, 'treatment'))->toBe(['multi_purpose', 'multi_purpose', 'single_purpose', 'single_purpose'])
        ->and(array_column($after, 'classification'))->toBe([$first->uuid, $first->uuid, $second->uuid, $second->uuid]);
});

it('reads what a card owes with a locking read when it records a movement under the card lock', function () {
    [$card] = avoucherIssue('GIFT-100', 10000);
    $connection = DB::connection();
    $grammar = $connection->getQueryGrammar();
    // SQLite has no row locks: mark them, to see which reads lock on MySQL or PostgreSQL.
    $connection->setQueryGrammar(new class ($connection) extends Illuminate\Database\Query\Grammars\SQLiteGrammar {
        protected function compileLock(Illuminate\Database\Query\Builder $query, $value)
        {
            return $value === true ? '/* for update */' : '';
        }
    });
    $reads = [];
    DB::listen(static function ($query) use (&$reads): void {
        if (str_starts_with($query->sql, 'select "liability_minor"')) {
            $reads[] = $query->sql;
        }
    });

    try {
        avoucherIssue('GIFT-100', 5000, '1002');
        avoucherPay($card, 4000);
        $classification = $this->treatments->classify($card, Treatment::MULTI_PURPOSE, '2026-12-22', 'shop', 'Usable for any goods', 'mgr:1');
        app(LiabilityLedger::class)->classified($card, $classification, 'mgr:1');
        app(LiabilityLedger::class)->release($card, Movement::VOID, 'void:test', 6000);
    } finally {
        $connection->setQueryGrammar($grammar);
    }

    // On repeatable read, a plain read after the card lock still sees the transaction's older snapshot. A new card
    // has no movement to lock: a locking read there would gap-lock, and two issuing transactions deadlock.
    expect($reads)->toHaveCount(5)
        ->and(str_contains($reads[0], 'for update'))->toBeFalse()
        ->and(array_filter(array_slice($reads, 1), static fn (string $sql) => !str_contains($sql, 'for update')))->toBe([])
        ->and(array_column(avoucherMovements($card), 'liability_minor'))->toBe([10000, 6000, 6000, 0]);
});

it('takes the rule lock first in the transaction that issues a card, shared, and exclusively to approve', function (bool $seeded) {
    if (!$seeded) {
        DB::table('avoucher_treatment_lock')->delete();
    }

    $connection = DB::connection();
    $grammar = $connection->getQueryGrammar();
    // SQLite has no row locks: mark them, to see which reads lock on MySQL or PostgreSQL. The race itself needs one of those.
    $connection->setQueryGrammar(new class ($connection) extends Illuminate\Database\Query\Grammars\SQLiteGrammar {
        protected function compileLock(Illuminate\Database\Query\Builder $query, $value)
        {
            return $value === true ? '/* for update */' : '/* shared */';
        }
    });
    $inside = [];
    DB::listen(static function ($query) use (&$inside): void {
        if ($query->connection->transactionLevel() > 0) {
            $inside[] = [$query->sql, $query->connection->transactionLevel()];
        }
    });

    try {
        avoucherIssue('GIFT-100', 10000);
        $issuing = array_values(array_filter($inside, static fn (array $q): bool => str_contains($q[0], 'avoucher_')));
        $inside = [];
        DB::transaction(fn () => $this->treatments->lockRules(true));
    } finally {
        $connection->setQueryGrammar($grammar);
    }

    $issue = array_column($issuing, 0);
    $start = array_key_first(array_filter($issue, static fn (string $sql): bool => str_contains($sql, 'avoucher_treatment_lock')));
    $created = array_key_first(array_filter($issue, static fn (string $sql): bool => str_starts_with($sql, 'insert into "avoucher_codes"')));
    $rules = array_key_first(array_filter($issue, static fn (string $sql): bool => str_contains($sql, 'from "avoucher_treatment_rules"')));

    expect($start)->toBe(0)
        ->and($issuing[0][1])->toBe(1)
        ->and($issue[0])->toContain('/* shared */')
        ->and($created)->toBeGreaterThan(0)
        ->and($rules)->toBeGreaterThan(0)
        ->and($inside[0][0])->toContain('/* for update */')
        ->and(DB::table('avoucher_treatment_lock')->count())->toBe(1);
})->with(['with the seeded row' => true, 'without it' => false]);

it('lets an SKU exception survive a later general rule', function () {
    avoucherApprove('GIFT-SPV', Treatment::SINGLE_PURPOSE, '2026-01-01');
    avoucherApprove('*', Treatment::MULTI_PURPOSE, '2026-06-01');
    [$spv] = avoucherIssue('GIFT-SPV', 5000, '1001');
    [$other] = avoucherIssue('GIFT-100', 5000, '1002');

    expect($this->treatments->latest($spv)->treatment)->toBe(Treatment::SINGLE_PURPOSE)
        ->and($this->treatments->latest($other)->treatment)->toBe(Treatment::MULTI_PURPOSE);
});

it('owes an expired card again before it pays once its expiry was extended', function () {
    avoucherApprove('*', Treatment::MULTI_PURPOSE);
    [$card] = avoucherIssue('GIFT-100', 10000);
    DB::table('avoucher_codes')->where('id', $card)->update(['expires_at' => '2026-12-22 09:00:00']);
    Carbon::setTestNow('2026-12-23 10:00:00');
    app(Expiries::class)->sweep();
    DB::table('avoucher_codes')->where('id', $card)->update(['expires_at' => '2027-12-31 00:00:00']);

    avoucherPay($card, 4000);

    expect(array_column(avoucherMovements($card), 'kind'))->toBe(['issue', 'expiry', 'reinstatement', 'redemption'])
        ->and(array_column(avoucherMovements($card), 'liability_minor'))->toBe([10000, 0, 10000, 6000])
        ->and(array_column(avoucherMovements($card), 'role'))->toBe(['liability', 'release', 'liability', 'payment']);
});

it('keeps the original classification and mapping of a card when rules and mappings change', function () {
    avoucherApprove('*', Treatment::MULTI_PURPOSE, '2026-01-01');
    [$early] = avoucherIssue('GIFT-100', 10000, '1001');

    // A new rule and a new mapping from tomorrow on.
    Carbon::setTestNow('2026-12-23 10:00:00');
    avoucherApprove('*', Treatment::SINGLE_PURPOSE, '2026-12-23');
    $this->app['config']->set('cms.settings.aVoucher.accounting.mappings', ['multi_purpose' => ['*' => ['account' => '3790']]]);
    $this->app->forgetInstance(LiabilityLedger::class);
    $this->app->forgetInstance(GiftCardBalance::class);
    $this->app->forgetInstance(Elcreator\aVoucher\GiftCards\GiftCardIssuer::class);
    $this->app->forgetInstance(Elcreator\aVoucher\GiftCards\GiftCardSubscriber::class);

    [$late] = avoucherIssue('GIFT-100', 10000, '1002');
    avoucherPay($early, 1000);

    $early = avoucherMovements($early);

    expect(array_column($early, 'treatment'))->toBe(['multi_purpose', 'multi_purpose'])
        ->and($early[0]['mapping'])->toBe(['account' => '2851', 'tax_code' => 'MPV'])
        ->and($early[1]['mapping'])->toBe(['account' => '3790', 'tax_code' => null])
        ->and(array_column(avoucherMovements($late), 'treatment'))->toBe(['single_purpose']);
});

it('releases what a card owes when it is voided with its refunded sale or expires, and expires credited money again', function () {
    avoucherApprove('*', Treatment::MULTI_PURPOSE);
    [$sold] = avoucherIssue('GIFT-100', 10000, '1001');
    $voids = app(GiftCardVoids::class);

    expect($voids->voidUnused('scommerce', '1001', 'live', 'mgr:1', 'Order refunded'))->toBe(['voided' => 1, 'kept' => 0])
        ->and(array_column(avoucherMovements($sold), 'kind'))->toBe(['issue', 'refund'])
        ->and(app(LiabilityLedger::class)->liability($sold))->toBe(0)
        ->and(array_column(avoucherMovements($sold), 'role'))->toBe(['liability', 'release']);

    [$card] = avoucherIssue('GIFT-100', 10000, '1002');
    DB::table('avoucher_codes')->where('id', $card)->update(['expires_at' => '2027-01-01 10:00:00']);
    $capture = avoucherPay($card, 4000);

    Carbon::setTestNow('2027-01-05 10:00:00');
    expect(app(Expiries::class)->sweep())->toBe(1)
        ->and(app(Expiries::class)->sweep())->toBe(0);

    $this->balance->credit($capture->uuid, null, 'late-cancel', 'mgr:1');
    expect(app(Expiries::class)->sweep())->toBe(1);

    $moves = avoucherMovements($card);
    expect(array_column($moves, 'kind'))->toBe(['issue', 'redemption', 'expiry', 'restoration', 'expiry'])
        ->and(array_column($moves, 'amount_minor'))->toBe([10000, -4000, -6000, 4000, -4000])
        ->and($moves[2]['occurred_at'])->toStartWith('2027-01-01')
        ->and(app(LiabilityLedger::class)->liability($card))->toBe(0)
        // The holder's claim is untouched: whether the card still pays is the shop's rule, not the ledger's.
        ->and((int) avoucherCardRow($card)->balance_minor)->toBe(10000);
});

it('gives a consumer live movements only, in order, with a stable hash', function () {
    avoucherApprove('*', Treatment::MULTI_PURPOSE);
    avoucherIssue('GIFT-100', 10000, '1001');
    avoucherIssue('GIFT-100', 10000, '1002', 'test');

    $ledger = app(LiabilityLedger::class);
    $page = $ledger->since();

    expect($page['movements'])->toHaveCount(1)
        ->and($page['movements'][0]['environment'])->toBe('live')
        ->and($ledger->since($page['next'])['movements'])->toBe([])
        ->and($ledger->since(0, 100, 'test')['movements'])->toHaveCount(1)
        ->and($ledger->since()['movements'][0]['payload_hash'])->toBe($page['movements'][0]['payload_hash']);
});

it('gives a consumer a movement whose transaction committed after a later one it has read', function () {
    avoucherApprove('*', Treatment::MULTI_PURPOSE);
    [$first] = avoucherIssue('GIFT-100', 10000, '1001');
    [$second] = avoucherIssue('GIFT-100', 2500, '1002');
    $ledger = app(LiabilityLedger::class);
    $early = avoucherMovements($first)[0];

    // The first card's movement has the lower id but its transaction is still open: not visible yet.
    $row = (array) DB::table('avoucher_liability_movements')->where('code_id', $first)->first();
    DB::table('avoucher_liability_movements')->where('code_id', $first)->delete();
    $page = $ledger->since();

    expect(array_column(array_column($page['movements'], 'card'), 'id'))->toBe([avoucherMovements($second)[0]['card']['id']]);

    DB::table('avoucher_liability_movements')->insert($row);
    $late = $ledger->since($page['next'])['movements'];

    expect($late)->toHaveCount(1)
        ->and($late[0]['id'])->toBe($early['id'])
        ->and($late[0]['sequence'])->toBeGreaterThan($page['next'])
        // Numbering does not change what the movement is.
        ->and($early['sequence'])->toBeNull()
        ->and($late[0]['payload_hash'])->toBe($early['payload_hash'])
        ->and($ledger->since($ledger->since($page['next'])['next'])['movements'])->toBe([]);
});

it('never renumbers a movement another reader numbered after this one listed it', function () {
    avoucherApprove('*', Treatment::MULTI_PURPOSE);
    [$first] = avoucherIssue('GIFT-100', 10000, '1001');
    [$second] = avoucherIssue('GIFT-100', 2500, '1002');
    $numbered = false;

    // What a stale snapshot shows: the row is listed without a sequence another reader has given it since.
    DB::listen(static function ($query) use ($first, &$numbered): void {
        if (!$numbered && str_contains($query->sql, '"sequence" is null')) {
            $numbered = true;
            DB::table('avoucher_liability_movements')->where('code_id', $first)->update(['sequence' => 7]);
        }
    });

    expect(app(LiabilityLedger::class)->sequence())->toBe(1)
        ->and($numbered)->toBeTrue()
        ->and(DB::table('avoucher_liability_movements')->where('code_id', $first)->value('sequence'))->toEqual(7)
        ->and(DB::table('avoucher_liability_movements')->where('code_id', $second)->value('sequence'))->toEqual(1);
});

it('accepts only well-formed mappings and refuses invalid rules and days', function () {
    $mappings = LiabilityLedger::mappingsFromConfig([
        'multi_purpose' => ['issue' => ['account' => '2851'], 'bogus' => ['account' => '1'], 'redemption' => ['tax_code' => 'X']],
        'unknown' => ['*' => ['account' => '9']],
        'nonsense' => [],
    ]);

    expect($mappings)->toBe(['multi_purpose' => ['issue' => ['account' => '2851', 'tax_code' => null]]])
        ->and(fn () => avoucherApprove('*', 'vat_free'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => avoucherApprove('*', Treatment::MULTI_PURPOSE, '2026-02-30'))->toThrow(InvalidArgumentException::class);

    // Every stored value fits its column (MySQL and PostgreSQL enforce the widths).
    foreach (Treatment::ALL as $treatment) {
        expect(strlen($treatment))->toBeLessThanOrEqual(32);
    }

    foreach (Movement::ALL as $kind) {
        expect(strlen($kind))->toBeLessThanOrEqual(16);
    }

    expect(strlen('expiry:' . str_repeat('f', 36) . ':' . PHP_INT_MAX))->toBeLessThanOrEqual(191);
});

it('expires nothing when the card was extended after the sweep selected it', function () {
    avoucherApprove('*', Treatment::MULTI_PURPOSE);
    [$card] = avoucherIssue('GIFT-100', 10000);
    DB::table('avoucher_codes')->where('id', $card)->update(['expires_at' => '2026-12-22 09:00:00']);
    Carbon::setTestNow('2026-12-23 10:00:00');
    $extended = false;

    // Another request extends the card between the sweep's selection and its card lock.
    DB::listen(static function ($query) use ($card, &$extended): void {
        if (!$extended && str_contains($query->sql, 'expires_at') && str_contains($query->sql, 'avoucher_liability_movements')) {
            $extended = true;
            DB::table('avoucher_codes')->where('id', $card)->update(['expires_at' => '2027-12-31 00:00:00']);
        }
    });

    expect(app(Expiries::class)->sweep())->toBe(0)
        ->and($extended)->toBeTrue()
        ->and(array_column(avoucherMovements($card), 'kind'))->toBe(['issue'])
        ->and(app(LiabilityLedger::class)->liability($card))->toBe(10000);
});

it('records expiries from the console command, older cards included', function () {
    $old = avoucherCard(5000, 'live', 'EUR', Carbon::parse('2026-12-01 00:00:00'))['id'];
    avoucherCard(2500, 'live', 'EUR', Carbon::parse('2027-06-01 00:00:00'));

    $command = new Elcreator\aVoucher\Console\ExpiryCommand();
    $command->setLaravel($this->app);
    $output = new Symfony\Component\Console\Output\BufferedOutput();
    $command->run(new Symfony\Component\Console\Input\ArrayInput([]), $output);

    expect($output->fetch())->toContain('recorded 1 expiry movement(s)')
        ->and(array_column(avoucherMovements($old), 'kind'))->toBe(['opening', 'expiry'])
        ->and(array_column(avoucherMovements($old), 'amount_minor'))->toBe([5000, -5000])
        ->and(DB::table('avoucher_liability_movements')->count())->toBe(2);
});

it('finds expired cards on a database with a table prefix', function () {
    $this->app = avoucherBoot(['gift_cards.skus' => ['GIFT-100'], 'accounting.expiry_release' => 'automatic'], true, 'evo_');
    $card = avoucherCard(5000, 'live', 'EUR', Carbon::parse('2026-12-01 00:00:00'))['id'];
    $moved = avoucherCard(3000)['id'];
    avoucherPay($moved, 1000);
    DB::table('avoucher_codes')->where('id', $moved)->update(['expires_at' => '2026-12-01 00:00:00']);

    expect(DB::connection()->getTablePrefix())->toBe('evo_')
        ->and(app(Expiries::class)->sweep())->toBe(2)
        ->and(app(Expiries::class)->sweep())->toBe(0)
        ->and(array_column(avoucherMovements($card), 'kind'))->toBe(['opening', 'expiry'])
        ->and(array_column(avoucherMovements($moved), 'kind'))->toBe(['opening', 'redemption', 'expiry'])
        ->and(app(LiabilityLedger::class)->liability($moved))->toBe(0);
});
