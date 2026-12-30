<?php

use Carbon\Carbon;
use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Manager\ModuleController;
use Elcreator\aFina\Manager\PackageTabs;
use Elcreator\aFina\Manager\Ui;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aVoucher\Accounting\Treatments;
use Elcreator\aVoucher\Admin\Operations;
use Elcreator\aVoucher\aVoucherServiceProvider;
use Elcreator\aVoucher\Manager\VoucherTab;
use Elcreator\aVoucher\Manager\ManagerGate;
use Elcreator\aVoucher\Redemption\GiftCardBalance;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;

const AVOUCHER_PAGE_MODULES = '/manager/modules/';

beforeEach(function () {
    Carbon::setTestNow('2026-12-22 10:00:00');
    $this->app = avoucherPageBoot();
});

afterEach(function () {
    Carbon::setTestNow();
});

function avoucherPageBoot(array $config = []): AvoucherTestContainer
{
    $app = avoucherBoot($config);
    $app->singleton(PackageTabs::class);
    (new aVoucherServiceProvider($app))->boot();
    avoucherPageManager(Permissions::VIEW, Permissions::MANAGE);

    return $app;
}

function avoucherPageManager(string ...$permissions): void
{
    AvoucherTestCore::$manager = 5;
    AvoucherTestCore::$permissions = $permissions;
    $_SESSION['mgrRole'] = 2;
}

/** @return array{id: int, uuid: string, code: string} */
function avoucherPageCard(int $minor = 5000, string $expired = '2026-12-01 09:00:00', string $environment = 'live'): array
{
    $card = avoucherCard($minor, $environment, 'EUR', Carbon::parse($expired));

    return $card + ['uuid' => (string) DB::table('avoucher_codes')->where('id', $card['id'])->value('uuid')];
}

/** The tab as aFina's module renders it. */
function avoucherPage(array $query = []): string
{
    $filters = ModuleController::filters(VoucherTab::KEY, $query);

    return (app(PackageTabs::class)->get(VoucherTab::KEY)->render)($filters,
        new Ui(app('translator'), AVOUCHER_PAGE_MODULES . md5('aFina'), 'csrf-demo', VoucherTab::KEY, $filters));
}

/** Posts a form to the module's own routes, mounted as the core mounts them. */
function avoucherPagePost(string $path, array $form): RedirectResponse
{
    $app = Illuminate\Container\Container::getInstance();
    $router = new Router(new Dispatcher($app), $app);
    $app->instance('router', $router);
    Illuminate\Support\Facades\Route::clearResolvedInstances();
    $router->prefix(AVOUCHER_PAGE_MODULES . md5('aVoucher'))->group($app->modules[0]['file']);

    $request = Request::create(AVOUCHER_PAGE_MODULES . md5('aVoucher') . '/' . $path, 'POST', $form);
    $app->instance(Request::class, $request);

    return $router->dispatch($request);
}

/** The fields of the release form as the page shows them. */
function avoucherPageForm(string $uuid, array $change = []): array
{
    preg_match_all('/<input type="hidden" name="([a-z_]+)" value="([^"]*)">/', explode('</form>', avoucherPage(['release' => $uuid]))[0], $m);

    return $change + array_map('html_entity_decode', array_combine($m[1], $m[2])) + ['reason' => 'Accountant agreed', 'confirm' => '1'];
}

function avoucherPageQuery(RedirectResponse $response): array
{
    [$path, $query] = explode('?', $response->getTargetUrl());
    expect($path)->toEndWith('/modules/' . md5('aFina'))->and($response->getStatusCode())->toBe(303);
    parse_str($query, $out);

    return $out;
}

it('adds its tab to the aFina module and its forms under a hidden module, and nothing when it cannot or is off', function () {
    $tab = app(PackageTabs::class)->get(VoucherTab::KEY);

    expect($tab->permission)->toBe(Permissions::VIEW)
        ->and($this->app->modules)->toHaveCount(1)
        ->and($this->app->modules[0])->toMatchArray(['name' => 'aVoucher', 'hidden' => true])
        ->and(avoucherPageBoot(['enabled' => false])->modules)->toBe([])
        ->and(app(PackageTabs::class)->all())->toBe([]);

    // An aFina without its manager tabs.
    $bare = avoucherBoot();
    (new aVoucherServiceProvider($bare))->boot();
    expect($bare->modules)->toBe([]);

    // Another package took the key.
    $taken = avoucherBoot();
    $taken->singleton(PackageTabs::class);
    $taken->make(PackageTabs::class)->register(VoucherTab::KEY, 'Other', Permissions::VIEW, static fn () => '');
    (new aVoucherServiceProvider($taken))->boot();
    expect($taken->modules)->toBe([]);
});

it('shows an empty state, then the masked card with its expiry day, what it owes and its treatment', function () {
    expect(avoucherPage())->toContain('No expired card owes money.')->toContain('No rule yet')->not->toContain('aVoucher::global');

    $card = avoucherPageCard();
    avoucherPageCard(1234, environment: 'test');
    avoucherCard(9900);
    app(Treatments::class)->classify($card['id'], 'multi_purpose', '2026-12-22', 'shop', 'Accountant', 'mgr:1');
    $html = avoucherPage();

    expect($html)->toContain('****-' . substr($card['code'], -4))->toContain('2026-12-01')->toContain('50.00 EUR')->toContain('Multi-purpose voucher')
        ->toContain('12.34 EUR')->toContain('Test')->toContain('Not decided')
        ->not->toContain($card['code'])->not->toContain('99.00')->not->toContain('No expired card')->not->toContain('aVoucher::global');
});

it('pages the list and shows the last page when the asked one is empty', function () {
    foreach (range(1, 21) as $n) {
        avoucherPageCard($n * 100);
    }

    expect(avoucherPage())->toContain('Page 1 of 2')->toContain('page=2')->toContain('20.00 EUR')->not->toContain('21.00 EUR')
        ->and(avoucherPage(['page' => '2']))->toContain('21.00 EUR')->toContain('Page 2 of 2')->not->toContain('20.00 EUR')
        ->and(avoucherPage(['page' => '9']))->toContain('21.00 EUR')
        ->and(avoucherPage(['page' => 'x']))->toContain('Page 1 of 2');
});

it('offers no change to a manager who may only view, and refuses one that is posted', function () {
    $card = avoucherPageCard();
    $form = avoucherPageForm($card['uuid']);
    avoucherPageManager(Permissions::VIEW);

    expect(avoucherPage(['release' => $card['uuid']]))->toContain('50.00 EUR')->not->toContain('<form')->not->toContain('Release');

    foreach ([$form, ['confirm' => ''] + $form] as $posted) {
        avoucherPagePost('cards/release', $posted);
        expect(avoucherPage())->toContain('you need the permission afina_manage');
    }

    avoucherPagePost('treatments/approve', ['treatment' => 'multi_purpose', 'from' => '2026-12-22', 'sku' => '*', 'entity' => 'shop', 'reason' => 'x']);

    expect(DB::table('avoucher_liability_movements')->count())->toBe(0)
        ->and(DB::table('avoucher_treatment_rules')->count())->toBe(0);
});

it('releases one card after a confirmation that names the amount, with the reason and the manager', function () {
    $card = avoucherPageCard();
    $other = avoucherPageCard(700);

    expect(avoucherPage(['release' => $card['uuid']]))->toContain('Release 50.00 EUR of the card ****-' . substr($card['code'], -4) . ', expired on 2026-12-01. This cannot be undone.')
        ->toContain('The treatment of this card is not decided')->toContain('action="' . AVOUCHER_PAGE_MODULES . md5('aVoucher') . '/cards/release"')->toContain('value="csrf-demo"');

    $form = avoucherPageForm($card['uuid']);
    expect(avoucherPageQuery(avoucherPagePost('cards/release', $form)))->toBe(['tab' => VoucherTab::KEY])
        ->and(avoucherPage())->toContain('50.00 EUR of the card ****-' . substr($card['code'], -4) . ' was released.')
        // The notice is read once.
        ->and(avoucherPage())->not->toContain('was released')->toContain('7.00 EUR');

    $movement = DB::table('avoucher_liability_movements')->where('kind', 'expiry')->first();
    $entry = DB::table('avoucher_journal')->where('action', 'expiry_released')->first();
    expect((int) $movement->amount_minor)->toBe(-5000)
        ->and($movement->actor)->toBe('manager:5')
        ->and($entry->actor)->toBe('manager:5')
        ->and((string) $entry->data)->toContain('Accountant agreed')
        ->and((int) avoucherCardRow($card['id'])->balance_minor)->toBe(5000);

    // Sent twice: refused, and the other card stays.
    expect(avoucherPageQuery(avoucherPagePost('cards/release', $form)))->toBe(['tab' => VoucherTab::KEY, 'release' => $card['uuid']])
        ->and(avoucherPage(['release' => $card['uuid']]))->toContain('Nothing was changed.')->toContain('owes nothing')
        ->and(DB::table('avoucher_liability_movements')->where('kind', 'expiry')->count())->toBe(1)
        ->and(DB::table('avoucher_liability_movements')->where('code_id', $other['id'])->count())->toBe(0);
});

it('releases nothing without the tick, a reason or a valid form, and gives the reason back', function (array $change, string $says) {
    $card = avoucherPageCard();
    avoucherPagePost('cards/release', avoucherPageForm($card['uuid'], $change));
    $html = avoucherPage(['release' => $card['uuid']]);

    expect($html)->toContain($says)->not->toContain('confirm=true')
        ->and(DB::table('avoucher_liability_movements')->count())->toBe(0);

    if (!isset($change['reason'])) {
        expect($html)->toContain('value="Accountant agreed"');
    }
})->with([
    'not confirmed' => [['confirm' => ''], 'tick the confirmation'],
    'no reason' => [['reason' => ' '], 'a reason'],
    'no amount' => [['amount_minor' => ''], 'the form is incomplete'],
    'no day' => [['expired_on' => ''], 'the form is incomplete'],
    'an array for the card' => [['card' => ['x']], 'the form is incomplete'],
    'unknown card' => [['card' => '0192a4f0-7c1e-7d3a-9b1e-000000000000'], 'there is no such card'],
]);

it('releases nothing when the card owes another amount than the form showed, and shows the new one', function () {
    $card = avoucherPageCard();
    $form = avoucherPageForm($card['uuid']);
    $expiry = static fn (string $at) => DB::table('avoucher_codes')->where('id', $card['id'])->update(['expires_at' => $at]);
    $expiry('2026-12-22 11:00:00');
    $balance = app(GiftCardBalance::class);
    $hold = $balance->hold(DB::table('avoucher_codes')->where('id', $card['id'])->first(), null, 30);
    $balance->capture($hold->uuid, 1500, null, 'scommerce', '2001', 'final');
    $expiry('2026-12-01 09:00:00');

    $query = avoucherPageQuery(avoucherPagePost('cards/release', $form));
    expect(avoucherPage($query))->toContain('owes 35.00 EUR, not the confirmed 50.00 EUR')->toContain('Release 35.00 EUR of the card')->toContain('value="Accountant agreed"')
        ->and(DB::table('avoucher_liability_movements')->where('kind', 'expiry')->count())->toBe(0);

    avoucherPagePost('cards/release', avoucherPageForm($card['uuid']));
    expect((int) DB::table('avoucher_liability_movements')->where('kind', 'expiry')->value('amount_minor'))->toBe(-3500);
});

it('shows and confirms the expiry day of the site time zone', function () {
    $zone = date_default_timezone_get();
    date_default_timezone_set('Europe/Bratislava');

    try {
        // 23:30 UTC of the day before.
        $card = avoucherPageCard(expired: '2026-12-01 00:30:00');
        expect(avoucherPage())->toContain('<td>2026-12-01</td>')->not->toContain('2026-11-30');
        avoucherPagePost('cards/release', avoucherPageForm($card['uuid']));
        expect(avoucherPage())->toContain('was released');
    } finally {
        date_default_timezone_set($zone);
    }
});

it('shows the treatment rules and adds one, escaping what people typed', function () {
    $unknown = avoucherCard(2500);
    $form = ['treatment' => 'multi_purpose', 'from' => '2026-12-22', 'sku' => 'gift-*', 'entity' => 'shop', 'reason' => '<b>Accountant</b>', 'return' => 'page=2&release=x&evil=1'];

    expect(avoucherPage())->toContain('Cards whose treatment is not decided: 1')->toContain('treatments/approve')
        ->and(avoucherPageQuery(avoucherPagePost('treatments/approve', $form)))->toBe(['tab' => VoucherTab::KEY, 'page' => '2'])
        ->and(avoucherPage())->toContain('The rule was saved. Existing cards decided by it: 0')->toContain('GIFT-*')->toContain('manager:5')
        ->toContain('&lt;b&gt;Accountant&lt;/b&gt;')->not->toContain('<b>Accountant');

    avoucherPagePost('treatments/approve', ['sku' => '*', 'apply_to_unknown' => '1'] + $form);
    expect(avoucherPage())->toContain('Existing cards decided by it: 1')->not->toContain('Cards whose treatment is not decided')
        ->and(app(Treatments::class)->latest($unknown['id'])->treatment)->toBe('multi_purpose');

    avoucherPagePost('treatments/approve', ['from' => '', 'sku' => 'SPA-1'] + $form);
    expect(avoucherPage())->toContain('enter the first day')->toContain('value="SPA-1"')->toContain('<option value="multi_purpose"  selected')
        ->and(DB::table('avoucher_treatment_rules')->count())->toBe(2);

    avoucherPagePost('treatments/approve', ['entity' => 'shpo'] + $form);
    expect(avoucherPage())->toContain('this site has one issuer, and no gift card carries the one entered')->toContain('value="shpo"')
        ->and(DB::table('avoucher_treatment_rules')->count())->toBe(2);
});

/** A proposal over the agents' channel; McpToolsTest covers the tool itself. */
function avoucherPageProposal(array $change = []): string
{
    return (new Operations(Illuminate\Container\Container::getInstance(), Access::current(Access::MCP), new ManagerGate()))->treatmentPropose($change + ['treatment' => 'multi_purpose', 'from' => '2026-12-01', 'sku' => 'gift-*', 'reason' => '<i>Any goods</i>'])['proposal']['id'];
}

/** The fields of its approval form as the page shows them. */
function avoucherPageApproval(string $id): array
{
    preg_match('/name="proposal" value="' . $id . '">\s*<input type="hidden" name="cards" value="(\d+)">/', avoucherPage(), $m);

    return ['proposal' => $id, 'cards' => $m[1], 'reason' => 'Accountant agreed', 'confirm' => '1'];
}

it('lists an agent\'s proposal with its reason and the cards it would decide, and a person approves it once', function () {
    expect(avoucherPage())->not->toContain('Proposed treatment rules');

    $card = avoucherCard(2500);
    app(Treatments::class)->stampIssued($card['id'], 'shop', ['GIFT-1'], Carbon::now());
    $id = avoucherPageProposal();

    expect(avoucherPage())->toContain('Waiting for your decision: 1')->toContain('Multi-purpose voucher for GIFT-*')->toContain('mcp:5')
        ->toContain('&lt;i&gt;Any goods')->not->toContain('<i>Any')->toContain('that this rule would decide now: 1')->toContain('No rule yet')->not->toContain('aVoucher::global');

    $form = avoucherPageApproval($id);
    avoucherPagePost('proposals/approve', ['confirm' => ''] + $form);
    expect(avoucherPage())->toContain('tick the confirmation')->toContain('value="Accountant agreed"')
        ->and(DB::table('avoucher_treatment_rules')->count())->toBe(0);

    expect(avoucherPageQuery(avoucherPagePost('proposals/approve', $form)))->toBe(['tab' => VoucherTab::KEY])
        ->and(avoucherPage())->toContain('Existing cards decided by it: 1')->toContain('manager:5')->not->toContain('Proposed treatment rules')
        ->and(app(Treatments::class)->latest($card['id'])->treatment)->toBe('multi_purpose');

    avoucherPagePost('proposals/approve', $form);
    expect(avoucherPage())->toContain('this proposal was decided already')
        ->and(DB::table('avoucher_treatment_rules')->count())->toBe(1);
});

it('shows the new number of cards when it changed after the form was opened', function () {
    avoucherCard(2500);
    $id = avoucherPageProposal(['sku' => '*']);
    $form = avoucherPageApproval($id);
    avoucherCard(1000);
    avoucherPagePost('proposals/approve', $form);

    expect($form['cards'])->toBe('1')
        ->and(avoucherPage())->toContain('another number of cards now: 2')->toContain('that this rule would decide now: 2')
        ->and(DB::table('avoucher_treatment_rules')->count())->toBe(0)
        ->and(DB::table('avoucher_card_treatments')->count())->toBe(0);
});

it('declines a proposal, and offers no decision to a manager who may only view', function () {
    $id = avoucherPageProposal();
    $form = avoucherPageApproval($id);
    avoucherPageManager(Permissions::VIEW);
    expect(avoucherPage())->toContain('GIFT-*')->not->toContain('<form');

    foreach (['approve', 'decline'] as $decision) {
        avoucherPagePost('proposals/' . $decision, $form);
        expect(avoucherPage())->toContain('you need the permission afina_manage');
    }

    avoucherPageManager(Permissions::VIEW, Permissions::MANAGE);
    avoucherPagePost('proposals/decline', ['proposal' => $id, 'reason' => 'Only for the spa']);
    $row = DB::table('avoucher_treatment_proposals')->first();

    expect(avoucherPage())->toContain('The proposal was declined')->not->toContain('Proposed treatment rules')
        ->and([$row->status, $row->decided_by, $row->decision_reason])->toBe(['declined', 'manager:5', 'Only for the spa'])
        ->and(DB::table('avoucher_treatment_rules')->count())->toBe(0);

    avoucherPagePost('proposals/decline', ['proposal' => 'x']);
    expect(avoucherPage())->toContain('there is no such proposal');
});

it('shows the oldest proposals first and says that there are more', function () {
    foreach (range(1, 11) as $n) {
        avoucherPageProposal(['sku' => "SKU-{$n}-X"]);
    }

    expect(avoucherPage())->toContain('Waiting for your decision: 11')->toContain('The oldest 10 are shown.')->toContain('SKU-1-X')->not->toContain('SKU-11-X');
});

it('pages the treatment rules', function () {
    foreach (range(1, 51) as $n) {
        app(Treatments::class)->approve('shop', "SKU-{$n}-X", 'multi_purpose', '2026-12-22', 'Accountant', 'mgr:1');
    }

    expect(avoucherPage())->toContain('SKU-51-X')->toContain('rules_page=2')->not->toContain('SKU-1-X')
        ->and(avoucherPage(['rules_page' => '2']))->toContain('SKU-1-X')->not->toContain('SKU-51-X');
});
