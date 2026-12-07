<?php

use Carbon\Carbon;
use Elcreator\aVoucher\Codes\CodeType;
use Elcreator\aVoucher\Codes\DuplicateCode;
use Elcreator\aVoucher\Promo\Basket;
use Elcreator\aVoucher\Promo\BasketLine;
use Elcreator\aVoucher\Promo\PromoRedeemer;
use Elcreator\aVoucher\Promo\PromoRepository;
use Elcreator\aVoucher\Promo\PromoUsage;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->app = avoucherBoot();
});

/** A promotion with a chosen public code; returns the promotion row. */
function avoucherPromo(array $data = [], ?string $code = 'SUMMER10'): object
{
    $promos = app(PromoRepository::class);
    $promotion = $promos->create($data + ['name' => 'Summer', 'type' => 'percent', 'percent_bp' => 1000], 'test');

    if ($code !== null) {
        $promos->addChosenCode((int) $promotion->id, $code, 'test');
    }

    return $promos->find((int) $promotion->id);
}

/** @return list<string> generated single-use codes of the promotion */
function avoucherPromoCodes(object $promotion, int $count): array
{
    $out = fopen('php://memory', 'w+');
    app(PromoRepository::class)->generate((int) $promotion->id, $count, $out, 'test');
    rewind($out);

    return array_values(array_filter(explode("\n", (string) stream_get_contents($out))));
}

function avoucherPromoRedeemer(): PromoRedeemer
{
    return app(PromoRedeemer::class);
}

function avoucherCartOf(int ...$minors): Basket
{
    return new Basket('EUR', array_map(static fn (int $minor, int $i) => new BasketLine(($i + 1) . ':0', ['SHIRT'], $minor), $minors, array_keys($minors)));
}

it('stores a chosen code as a keyed hash with a display copy, and finds it however it is typed', function () {
    $promotion = avoucherPromo([], 'Summer-10');

    $code = DB::table('avoucher_codes')->where('type', CodeType::PROMO)->first();
    $row = DB::table('avoucher_promo_codes')->where('code_id', $code->id)->first();
    $result = avoucherPromoRedeemer()->apply(' summer 10 ');

    expect($code->code_hash)->toHaveLength(64)
        ->and($code->code_last4)->toBe('ER10')
        ->and($row->display)->toBe('SUMMER-10')
        ->and($row->max_uses)->toBeNull()
        ->and($result->ok())->toBeTrue()
        ->and($result->promo->label)->toBe('SUMMER-10')
        ->and((int) $result->promo->promotion->id)->toBe((int) $promotion->id);
});

it('refuses a chosen code with other characters, too short, or taken by any code', function () {
    $promotion = avoucherPromo();
    $promos = app(PromoRepository::class);
    $card = avoucherCard();

    expect(fn () => $promos->addChosenCode((int) $promotion->id, 'ÉTÉ10', 'test'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $promos->addChosenCode((int) $promotion->id, 'AB1', 'test'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $promos->addChosenCode((int) $promotion->id, 'summer10', 'test'))->toThrow(DuplicateCode::class)
        ->and(fn () => $promos->addChosenCode((int) $promotion->id, $card['code'], 'test'))->toThrow(DuplicateCode::class)
        ->and(DB::table('avoucher_promo_codes')->count())->toBe(1);
});

it('generates single-use codes that exist only as keyed hashes, never in clear', function () {
    $promotion = avoucherPromo([], null);

    $codes = avoucherPromoCodes($promotion, 3);
    $dump = avoucherDatabaseDump();

    expect($codes)->toHaveCount(3)
        ->and($codes[0])->toMatch('/^[2-9A-HJ-NP-Z]{4}(-[2-9A-HJ-NP-Z]{4}){3}$/')
        ->and(DB::table('avoucher_promo_codes')->where('max_uses', 1)->whereNull('display')->count())->toBe(3)
        ->and(DB::table('avoucher_journal')->where('action', 'promo_generated')->value('data'))->toContain('"count":3');

    foreach ($codes as $code) {
        expect($dump)->not->toContain($code)->and($dump)->not->toContain(str_replace('-', '', $code));
    }

    expect(avoucherPromoRedeemer()->apply($codes[1])->promo->label)->toBe('****-' . substr(str_replace('-', '', $codes[1]), -4));
});

it('gives unknown, disabled, out-of-window and rate-limited codes the same answer', function () {
    avoucherPromo();
    avoucherPromo(['name' => 'Later', 'starts_at' => Carbon::now()->addDay()], 'LATER10');
    avoucherPromo(['name' => 'Over', 'ends_at' => Carbon::now()->subMinute(), 'starts_at' => Carbon::now()->subDay()], 'OVER10');
    $off = avoucherPromo(['name' => 'Off'], 'OFF10');
    app(PromoRepository::class)->disable((int) $off->id, 'test');
    $redeemer = avoucherPromoRedeemer();

    $answers = array_map(static fn (string $code) => [$redeemer->apply($code)->error, $redeemer->apply($code)->messageKey()], ['NOPE1234', 'LATER10', 'OVER10', 'OFF10']);

    expect(array_unique(array_column($answers, 0)))->toBe([PromoRedeemer::INVALID])
        ->and(array_unique(array_column($answers, 1)))->toBe(['aVoucher::global.promo_invalid'])
        ->and(DB::table('avoucher_promo_uses')->count())->toBe(0);

    // Only the unknown code counted as failed (twice); three more failures reach the session limit of 5.
    foreach (['NOPE1', 'NOPE2', 'NOPE3'] as $code) {
        $redeemer->apply($code);
    }

    expect($redeemer->apply('SUMMER10')->error)->toBe(PromoRedeemer::INVALID);
});

it('shares the brute-force limit with the gift card field', function () {
    avoucherPromo();
    $gift = avoucherRedeemer();

    foreach (range(1, 5) as $i) {
        $gift->apply('WRONG-CODE-' . $i);
    }

    expect(avoucherPromoRedeemer()->apply('SUMMER10')->error)->toBe(PromoRedeemer::INVALID);
});

it('applies the same code once: entering it again changes nothing', function () {
    avoucherPromo();
    $redeemer = avoucherPromoRedeemer();

    $first = $redeemer->apply('SUMMER10', avoucherCartOf(5000));
    $again = $redeemer->apply('summer10', avoucherCartOf(5000));
    $priced = $redeemer->price(avoucherCartOf(5000), $redeemer->active());

    expect($again->ok())->toBeTrue()
        ->and($again->promo->use->uuid)->toBe($first->promo->use->uuid)
        ->and($first->preview->totalMinor())->toBe(500)
        ->and($again->preview->totalMinor())->toBe(500)
        ->and($priced)->toHaveCount(1)
        ->and(DB::table('avoucher_promo_uses')->count())->toBe(1)
        ->and((int) DB::table('avoucher_promotions')->value('reserved_count'))->toBe(1)
        ->and($_SESSION['aVoucher']['promos'])->toBe([$first->promo->use->uuid]);
});

it('allows one promo per order unless both are stackable', function () {
    avoucherPromo();
    avoucherPromo(['name' => 'Other'], 'OTHER5');
    $a = avoucherPromo(['name' => 'Stack A', 'stackable' => true], 'STACKA');
    avoucherPromo(['name' => 'Stack B', 'stackable' => true, 'type' => 'fixed', 'amount_minor' => 300, 'currency' => 'EUR'], 'STACKB');
    $codes = avoucherPromoCodes($a, 1);
    $redeemer = avoucherPromoRedeemer();

    $redeemer->apply('SUMMER10');
    $refused = $redeemer->apply('OTHER5');

    AvoucherVisitor::as('sess-b');
    $redeemer->apply('STACKA', avoucherCartOf(5000));
    $sameCampaign = $redeemer->apply($codes[0]);
    $b = $redeemer->apply('STACKB', avoucherCartOf(5000));
    $priced = $redeemer->price(avoucherCartOf(5000), $redeemer->active());

    expect($refused->error)->toBe(PromoRedeemer::NOT_STACKABLE)
        ->and($sameCampaign->error)->toBe(PromoRedeemer::NOT_STACKABLE)
        ->and($b->ok())->toBeTrue()
        // 10 % of 50.00, then 3.00 off what is left.
        ->and(array_map(static fn (array $p) => $p['discount']->totalMinor(), $priced))->toBe([500, 300]);
});

it('checks the cart at entry: minimum subtotal, scope and currency answer precisely', function () {
    avoucherPromo(['min_subtotal_minor' => 5000, 'currency' => 'EUR']);
    avoucherPromo(['name' => 'Shoes', 'skus' => ['shoes']], 'SHOES20');
    avoucherPromo(['name' => 'Five', 'type' => 'fixed', 'amount_minor' => 500, 'currency' => 'USD'], 'FIVEUSD');
    $redeemer = avoucherPromoRedeemer();

    expect($redeemer->apply('SUMMER10', avoucherCartOf(4999))->error)->toBe('PROMO_MIN_SUBTOTAL')
        ->and($redeemer->apply('SHOES20', avoucherCartOf(4999))->error)->toBe('PROMO_NOT_APPLICABLE')
        ->and($redeemer->apply('FIVEUSD', avoucherCartOf(4999))->error)->toBe('PROMO_CURRENCY')
        ->and(DB::table('avoucher_promo_uses')->count())->toBe(0)
        ->and(__('aVoucher::global.promo_min_subtotal'))->not->toBe('aVoucher::global.promo_min_subtotal');
});

it('enforces the total usage limit', function () {
    avoucherPromo(['max_uses' => 2]);
    $redeemer = avoucherPromoRedeemer();
    $results = [];

    foreach (['s1', 's2', 's3'] as $session) {
        AvoucherVisitor::as($session);
        $results[] = $redeemer->apply('SUMMER10')->error;
    }

    expect($results)->toBe([null, null, PromoRedeemer::EXHAUSTED])
        ->and((int) DB::table('avoucher_promotions')->value('reserved_count'))->toBe(2);
});

it('enforces the per-customer limit for a logged-in customer across sessions', function () {
    avoucherPromo(['max_uses_per_customer' => 1]);
    AvoucherTestCore::$webUser = 42;
    $redeemer = avoucherPromoRedeemer();

    $first = $redeemer->apply('SUMMER10');
    AvoucherVisitor::as('sess-other');
    $second = $redeemer->apply('SUMMER10');
    AvoucherTestCore::$webUser = 43;
    $other = $redeemer->apply('SUMMER10');

    expect($first->ok())->toBeTrue()
        ->and($second->error)->toBe(PromoRedeemer::CUSTOMER_LIMIT)
        ->and($other->ok())->toBeTrue()
        // The customer is a keyed hash, never the id.
        ->and(DB::table('avoucher_promo_uses')->pluck('customer_key')->all())->each->toHaveLength(64);
});

it('lets only one of two checkouts take the last use', function () {
    $promotion = avoucherPromo(['max_uses' => 1]);
    $usage = app(PromoUsage::class);
    $codeId = (int) DB::table('avoucher_promo_codes')->value('code_id');

    // Both checkouts read the promotion before either reserved.
    $a = $usage->reserve($promotion, $codeId, str_repeat('a', 64), null, 30);
    $b = avoucherCaught(fn () => $usage->reserve($promotion, $codeId, str_repeat('b', 64), null, 30));

    expect($a->status)->toBe(PromoUsage::RESERVED)
        ->and($b)->toBeInstanceOf(Elcreator\aVoucher\Promo\PromoRefused::class)
        ->and($b->errorCode)->toBe(PromoRedeemer::EXHAUSTED)
        ->and(DB::table('avoucher_promo_uses')->count())->toBe(1)
        // The losing reservation took no slot from the code or the customer either.
        ->and((int) DB::table('avoucher_promo_codes')->value('reserved_count'))->toBe(1)
        ->and(DB::table('avoucher_promo_customers')->where('customer_key', str_repeat('b', 64))->exists())->toBeFalse();
});

it('uses a single-use code once; afterwards it answers like an unknown code', function () {
    $promotion = avoucherPromo(['min_subtotal_minor' => 5000, 'currency' => 'EUR'], null);
    avoucherPromo(['name' => 'Other'], 'SUMMER10');
    [$code] = avoucherPromoCodes($promotion, 1);
    $redeemer = avoucherPromoRedeemer();

    $first = $redeemer->apply($code);
    AvoucherVisitor::as('sess-b');
    $second = $redeemer->apply($code);

    AvoucherVisitor::as('sess-c');
    $redeemer->apply('SUMMER10');
    $behindStacking = $redeemer->apply($code);
    AvoucherVisitor::as('sess-d');
    $behindCart = $redeemer->apply($code, avoucherCartOf(1));

    expect($first->ok())->toBeTrue()
        ->and($second->error)->toBe(PromoRedeemer::INVALID)
        // Used up answers before stacking or cart checks could tell it exists.
        ->and($behindStacking->error)->toBe(PromoRedeemer::INVALID)
        ->and($behindCart->error)->toBe(PromoRedeemer::INVALID);
});

it('applies a single-use code again in the session that holds it', function () {
    $promotion = avoucherPromo([], null);
    [$code] = avoucherPromoCodes($promotion, 1);
    $redeemer = avoucherPromoRedeemer();

    $first = $redeemer->apply($code);
    $again = $redeemer->apply($code, avoucherCartOf(5000));

    expect($first->ok())->toBeTrue()
        ->and($again->ok())->toBeTrue()
        ->and($again->promo->use->uuid)->toBe($first->promo->use->uuid)
        ->and($again->preview->totalMinor())->toBe(500)
        ->and(DB::table('avoucher_promo_uses')->count())->toBe(1)
        ->and((int) DB::table('avoucher_promo_codes')->value('reserved_count'))->toBe(1)
        ->and($_SESSION['aVoucher']['promos'])->toBe([$first->promo->use->uuid]);
});

it('answers a single-use code like an unknown one once its expired reservation was taken by another checkout', function () {
    $promotion = avoucherPromo([], null);
    [$code] = avoucherPromoCodes($promotion, 1);
    $redeemer = avoucherPromoRedeemer();
    $redeemer->apply($code);

    Carbon::setTestNow(Carbon::now()->addMinutes(31));
    AvoucherVisitor::as('sess-b');
    $winner = $redeemer->apply($code);
    AvoucherVisitor::as('sess-a');
    $late = $redeemer->apply($code);
    Carbon::setTestNow();

    expect($winner->ok())->toBeTrue()
        ->and($late->error)->toBe(PromoRedeemer::INVALID)
        ->and((int) DB::table('avoucher_promo_codes')->value('reserved_count'))->toBe(1);
});

it('frees the use of an abandoned checkout when its reservation expires', function () {
    avoucherPromo(['max_uses' => 1]);
    $redeemer = avoucherPromoRedeemer();
    $redeemer->apply('SUMMER10');

    Carbon::setTestNow(Carbon::now()->addMinutes(31));
    AvoucherVisitor::as('sess-b');
    $later = $redeemer->apply('SUMMER10');
    Carbon::setTestNow();

    expect($later->ok())->toBeTrue()
        ->and(DB::table('avoucher_promo_uses')->orderBy('id')->pluck('status')->all())->toBe([PromoUsage::EXPIRED, PromoUsage::RESERVED])
        ->and((int) DB::table('avoucher_promotions')->value('reserved_count'))->toBe(1);
});

it('releases a removed code and only a code of this session', function () {
    avoucherPromo();
    $redeemer = avoucherPromoRedeemer();
    $use = $redeemer->apply('SUMMER10')->promo->use->uuid;

    AvoucherVisitor::as('sess-b');
    $foreign = $redeemer->remove($use);
    AvoucherVisitor::as('sess-a');
    $own = $redeemer->remove($use);

    expect($foreign)->toBeFalse()
        ->and($own)->toBeTrue()
        ->and(app(PromoUsage::class)->find($use)->status)->toBe(PromoUsage::RELEASED)
        ->and((int) DB::table('avoucher_promotions')->value('reserved_count'))->toBe(0)
        ->and($redeemer->active())->toBe([]);
});

it('answers the code field with the same body for every invalid code, and lists the codes with their discount', function () {
    avoucherPromo();
    $controller = new Elcreator\aVoucher\Storefront\PromoController(avoucherPromoRedeemer(), static fn () => avoucherCartOf(5000));
    $json = static fn (array $input) => Illuminate\Http\Request::create('/avoucher/promo', 'POST', $input, [], [], ['HTTP_ACCEPT' => 'application/json']);

    $unknown = $controller->apply($json(['promo_code' => 'NOPE1234']));
    $empty = $controller->apply($json([]));
    $ok = $controller->apply($json(['promo_code' => 'SUMMER10']));
    $body = json_decode($ok->getContent(), true);

    expect($unknown->getStatusCode())->toBe(422)
        ->and($unknown->getContent())->toBe($empty->getContent())
        ->and($ok->getStatusCode())->toBe(200)
        ->and($ok->headers->get('Cache-Control'))->toContain('no-store')
        ->and($body['promos'][0])->toMatchArray(['code' => 'SUMMER10', 'offer' => '10 %', 'discount' => '5.00', 'currency' => 'EUR']);
});

it('renders the promo field snippet', function () {
    avoucherPromo();
    avoucherPromoRedeemer()->apply('SUMMER10');
    $snippet = new Elcreator\aVoucher\Storefront\PromoSnippet(avoucherPromoRedeemer(), app(Illuminate\Contracts\View\Factory::class),
        static fn () => 'https://shop.example.test/', static fn () => 'csrf-token', static fn () => avoucherCartOf(2000));

    $html = $snippet();

    expect($html)->toContain('action="https://shop.example.test/avoucher/promo"')
        ->and($html)->toContain('name="promo_code"')
        ->and($html)->toContain('SUMMER10')
        ->and($html)->toContain('2.00 EUR')
        ->and($html)->toContain('value="csrf-token"');
});
