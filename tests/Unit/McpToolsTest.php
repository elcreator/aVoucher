<?php

require_once __DIR__ . '/../Support/McpStubs.php';

use Carbon\Carbon;
use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\Mcp\Compat;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aVoucher\Accounting\Treatments;
use Elcreator\aVoucher\aVoucherServiceProvider;
use Elcreator\aVoucher\Admin\Operations;
use Elcreator\aVoucher\Manager\VoucherTab;
use Elcreator\aVoucher\Mcp\AvoucherTool;
use Elcreator\aVoucher\Mcp\ToolProvider;
use Elcreator\aVoucher\Mcp\Tools;
use EvolutionCMS\eMCP\Contracts\DestructiveSite;
use EvolutionCMS\eMCP\Contracts\WritesSite;
use EvolutionCMS\eMCP\Services\ToolRegistry;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;

const AVOUCHER_MCP_MANAGER = 5;

/** The manager eMCP runs the call as, with that manager's permissions and role (1 is Administrator). */
function avoucherMcpAs(int $userId, array $permissions = [], int $role = 2): void
{
    AvoucherTestCore::$manager = $userId;
    AvoucherTestCore::$permissions = $permissions;
    $_SESSION['mgrRole'] = $role;
}

/**
 * Runs a tool class as eMCP would: handle() with the arguments.
 *
 * @return array{ok: bool, data: array<string, mixed>, json: string}
 */
function avoucherMcpCall(string $class, array $args = []): array
{
    $response = (new $class())->handle(new Request($args));

    if ($response instanceof ResponseFactory) {
        return ['ok' => true, 'data' => $response->getStructuredContent(), 'json' => $response->responses()[0]->text];
    }

    expect($response->isError())->toBeTrue();

    return ['ok' => false, 'data' => json_decode($response->text, true), 'json' => $response->text];
}

function avoucherMcpError(string $operation, array $args = []): AdminFailure
{
    try {
        AvoucherTool::operations()->{$operation}($args);
    } catch (AdminFailure $e) {
        return $e;
    }

    throw new RuntimeException("{$operation} did not fail.");
}

/** A paid order 900 that sold the card avoucherCard() inserts, in the fake shop. */
function avoucherMcpShop(): AvoucherFakeShop
{
    return avoucherShop(Illuminate\Container\Container::getInstance(), avoucherOrder([avoucherLine('GIFT-50', '1', 5000)], '900'));
}

beforeEach(function () {
    $this->app = avoucherBoot();
    Compat::$missing = [];
    avoucherMcpAs(AVOUCHER_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE]);
});

afterEach(function () {
    Compat::$missing = [];
    Carbon::setTestNow();
});

/** The same operation as the signed-in person on the manager page. */
function avoucherPersonCall(string $operation, array $args = []): array
{
    return ['data' => VoucherTab::operations(Illuminate\Container\Container::getInstance())->{$operation}($args)];
}

function avoucherPersonError(string $operation, array $args = []): AdminFailure
{
    try {
        avoucherPersonCall($operation, $args);
    } catch (AdminFailure $e) {
        return $e;
    }

    throw new RuntimeException("{$operation} did not fail.");
}

const AVOUCHER_MCP_READS = ['giftcards' => ['order' => '900'], 'promos' => [], 'promoStats' => [], 'treatments' => [], 'treatmentProposals' => []];
const AVOUCHER_MCP_WRITES = ['giftcardResend', 'promoCreate', 'promoDisable', 'giftcardVoid', 'treatmentApprove', 'giftcardClassify', 'giftcardRelease', 'treatmentPropose', 'treatmentProposalApprove', 'treatmentProposalDecline'];

it('refuses every tool without a manager identity, whatever the arguments say', function () {
    avoucherMcpAs(0, [Permissions::VIEW, Permissions::MANAGE]);

    foreach ([...array_keys(AVOUCHER_MCP_READS), ...AVOUCHER_MCP_WRITES] as $operation) {
        expect(avoucherMcpError($operation, ['user_id' => AVOUCHER_MCP_MANAGER, 'order' => '900', 'reason' => 'x'])->error)->toBe('forbidden', $operation);
    }

    expect(avoucherMcpCall(Tools\PromosTool::class, ['user_id' => AVOUCHER_MCP_MANAGER])['data'])
        ->toMatchArray(['ok' => false, 'error' => 'forbidden', 'status' => 403]);
});

it('reuses aFina\'s permissions: afina_view to read, afina_manage to change anything, role 1 passes both', function () {
    avoucherCard();

    avoucherMcpAs(7, []);
    expect(avoucherMcpError('promos')->error)->toBe('forbidden');

    avoucherMcpAs(7, [Permissions::VIEW]);
    foreach (AVOUCHER_MCP_READS as $operation => $args) {
        expect(AvoucherTool::operations()->{$operation}($args))->toBeArray();
    }
    foreach (AVOUCHER_MCP_WRITES as $operation) {
        expect(avoucherMcpError($operation, ['order' => '900', 'name' => 'X', 'percent' => '10', 'promotion' => 1, 'reason' => 'x'])->error)->toBe('forbidden', $operation);
    }

    avoucherMcpAs(8, [], 1);
    expect(AvoucherTool::operations()->promos([]))->toHaveKey('promotions')
        ->and(AvoucherTool::operations()->promoCreate(['name' => 'Admin', 'percent' => '5', 'reason' => 'owner asked'])['promotion']['name'])->toBe('Admin');

    expect(Tools\GiftCardsTool::permission())->toBe(Permissions::VIEW)
        ->and(Tools\PromosTool::permission())->toBe(Permissions::VIEW)
        ->and(Tools\PromoStatsTool::permission())->toBe(Permissions::VIEW)
        ->and(Tools\GiftCardResendTool::permission())->toBe(Permissions::MANAGE)
        ->and(Tools\PromoCreateTool::permission())->toBe(Permissions::MANAGE)
        ->and(Tools\PromoDisableTool::permission())->toBe(Permissions::MANAGE)
        ->and(Tools\GiftCardVoidTool::permission())->toBe(Permissions::MANAGE)
        ->and(Tools\TreatmentsTool::permission())->toBe(Permissions::VIEW)
        ->and(Tools\TreatmentApproveTool::permission())->toBe(Permissions::MANAGE)
        ->and(Tools\GiftCardClassifyTool::permission())->toBe(Permissions::MANAGE)
        ->and(Tools\TreatmentProposeTool::permission())->toBe(Permissions::MANAGE)
        ->and(Tools\GiftCardReleaseTool::permission())->toBe(Permissions::MANAGE);
});

it('looks gift cards up by order or last 4 with balance, status and journal, never the code', function () {
    $card = avoucherCard(5000);
    $other = avoucherCard(2500, 'test');
    $last4 = substr($card['code'], -4);

    $byOrder = avoucherMcpCall(Tools\GiftCardsTool::class, ['order' => '900']);
    $byLast4 = avoucherMcpCall(Tools\GiftCardsTool::class, ['last4' => strtolower($last4), 'environment' => 'live']);
    $first = $byOrder['data']['cards'][0];

    expect($byOrder['ok'])->toBeTrue()
        ->and($byOrder['data']['cards'])->toHaveCount(2)
        ->and($first)->toMatchArray(['code' => '****-' . $last4, 'last4' => $last4, 'order' => ['source' => 'scommerce', 'id' => '900'], 'environment' => 'live',
            'status' => 'active', 'usable' => true, 'nominal_minor' => 5000, 'balance_minor' => 5000, 'held_minor' => 0, 'currency' => 'EUR',
            'nominal' => '50.00 EUR', 'balance' => '50.00 EUR', 'mailed' => false])
        ->and($first['id'])->toBe(DB::table('avoucher_codes')->where('id', $card['id'])->value('uuid'))
        ->and(array_column($first['journal'], 'action'))->toBe(['issued'])
        ->and($byOrder['data']['cards'][1]['environment'])->toBe('test')
        ->and(array_column($byLast4['data']['cards'], 'last4'))->each->toBe($last4)
        ->and(array_column($byLast4['data']['cards'], 'environment'))->each->toBe('live')
        ->and($byOrder['json'] . $byLast4['json'])->not->toContain($card['code'])->not->toContain($other['code'])
        ->not->toContain('code_cipher');

    expect(avoucherMcpError('giftcards', [])->error)->toBe('invalid')
        ->and(avoucherMcpError('giftcards', ['order' => '900', 'last4' => $last4])->error)->toBe('invalid')
        ->and(avoucherMcpCall(Tools\GiftCardsTool::class, ['order' => 'no-such'])['data']['cards'])->toBe([]);
});

it('resends the same codes to the buyer and records the manager and reason', function () {
    $card = avoucherCard(5000);
    avoucherMcpShop();
    $codes = DB::table('avoucher_codes')->count();

    $missing = avoucherMcpError('giftcardResend', ['order' => '900']);
    $result = avoucherMcpCall(Tools\GiftCardResendTool::class, ['order' => '900', 'reason' => 'customer did not get the code', 'to' => 'agent@example.test']);
    $journal = DB::table('avoucher_journal')->where('action', 'mcp_resend')->first();
    $mails = avoucherMailer($this->app)->sent;

    expect($missing->error)->toBe('invalid')
        ->and($missing->extra['errors'])->toHaveKey('reason')
        ->and($result['data'])->toBe(['order' => ['source' => 'scommerce', 'id' => '900'], 'emailed' => 1, 'active_cards' => 1])
        ->and($result['json'])->not->toContain('buyer@example.test')
        ->and($mails)->toHaveCount(1)
        // Never to an address the agent names.
        ->and($mails[0]['to'])->toBe('buyer@example.test')
        ->and($mails[0]['html'])->toContain($card['code'])
        ->and(DB::table('avoucher_codes')->count())->toBe($codes)
        ->and($journal->actor)->toBe('mcp:' . AVOUCHER_MCP_MANAGER)
        ->and(json_decode($journal->data, true))->toBe(['order_source' => 'scommerce', 'order_local_id' => '900', 'cards' => 1, 'reason' => 'customer did not get the code'])
        ->and(avoucherMcpError('giftcardResend', ['order' => '901', 'reason' => 'x'])->error)->toBe('not_found');
});

it('converts the offset of a promotion time, and says when a time had none', function () {
    AvoucherTestCore::$config['site_timezone'] = 'Europe/Bratislava';
    $create = static fn (array $times) => avoucherMcpCall(Tools\PromoCreateTool::class, $times + ['name' => 'Winter', 'percent' => '15', 'reason' => 'campaign']);
    $exact = $create(['starts' => '2026-12-10T00:00:00Z'])['data'];
    $local = $create(['starts' => '2026-12-10 00:00', 'ends' => '2027-01-01'])['data'];

    expect($exact['promotion'])->toMatchArray(['starts_at' => '2026-12-10T00:00:00.000Z', 'time_zone' => 'Europe/Bratislava'])
        ->and($exact)->not->toHaveKey('time_note')
        ->and($local['promotion'])->toMatchArray(['starts_at' => '2026-12-09T23:00:00.000Z', 'ends_at' => '2026-12-31T23:00:00.000Z'])
        ->and($local['time_note'])->toBe('No offset was given for starts and ends: read as the site\'s time, Europe/Bratislava.')
        ->and($create(['starts' => '2026-10-25 02:30'])['json'])->toContain('happens twice')
        ->and($create(['starts' => 'soonish'])['json'])->toContain('is not a date and time');
});

it('creates a promotion with a public code it echoes and generated codes it never shows', function () {
    $result = avoucherMcpCall(Tools\PromoCreateTool::class, ['name' => 'Winter', 'percent' => '15', 'code' => 'winter15', 'generate' => 3,
        'max_uses' => 100, 'skus' => ['mug-1'], 'starts' => '2099-12-10 00:00', 'ends' => '2100-01-10 00:00', 'reason' => 'start the winter campaign']);
    $data = $result['data'];
    $file = EVO_STORAGE_PATH . '/' . $data['generated']['file'];
    $generated = array_values(array_filter(explode("\n", (string) file_get_contents($file))));

    expect($result['ok'])->toBeTrue()
        ->and($data['promotion'])->toMatchArray(['name' => 'Winter', 'discount' => '15 %', 'max_uses' => 100, 'starts_at' => '2099-12-10T00:00:00.000Z',
            'ends_at' => '2100-01-10T00:00:00.000Z', 'status' => 'outside window'])
        ->and($data['public_code'])->toBe('WINTER15')
        ->and($data['generated']['count'])->toBe(3)
        ->and($data['generated']['file'])->toStartWith('avoucher/promo-codes/promotion-' . $data['promotion']['id'] . '-')
        ->and($generated)->toHaveCount(3)
        ->and(DB::table('avoucher_promo_codes')->where('promotion_id', $data['promotion']['id'])->count())->toBe(4)
        ->and(json_decode(DB::table('avoucher_journal')->where('action', 'mcp_promo_create')->value('data'), true))
        ->toBe(['promotion' => $data['promotion']['id'], 'reason' => 'start the winter campaign']);

    foreach ($generated as $code) {
        expect($result['json'])->not->toContain($code)->not->toContain(str_replace('-', '', $code));
    }

    // A public code the owner chose is shown in full, even when it is shaped like a generated one.
    $long = avoucherMcpCall(Tools\PromoCreateTool::class, ['name' => 'Thanks', 'percent' => '5', 'code' => 'THANKS-GUYS-25', 'reason' => 'thank-you campaign']);
    expect($long['data']['public_code'])->toBe('THANKS-GUYS-25');

    $listed = avoucherMcpCall(Tools\PromosTool::class)['data'];
    $byName = array_column($listed['promotions'], null, 'name');
    $stats = avoucherMcpCall(Tools\PromoStatsTool::class, ['promotion' => $data['promotion']['id']])['data'];

    expect($byName['Winter'])->toMatchArray(['codes' => 4, 'public_codes' => ['WINTER15']])
        ->and($byName['Thanks']['public_codes'])->toBe(['THANKS-GUYS-25'])
        ->and($stats['promotions'][0])->toMatchArray(['codes' => 4, 'single_use_codes' => 3, 'public_codes' => ['WINTER15'], 'used' => 0])
        ->and(avoucherMcpError('promoStats', ['promotion' => 999])->error)->toBe('not_found');

    foreach ($generated as $code) {
        expect(json_encode([$listed, $stats]))->not->toContain($code)->not->toContain(str_replace('-', '', $code));
    }
});

it('refuses a taken public code without leaving a promotion behind, and invalid rules', function () {
    AvoucherTool::operations()->promoCreate(['name' => 'First', 'percent' => '10', 'code' => 'SAVE10', 'reason' => 'campaign']);
    $promotions = DB::table('avoucher_promotions')->count();

    $taken = avoucherMcpCall(Tools\PromoCreateTool::class, ['name' => 'Second', 'percent' => '10', 'code' => 'save-10', 'reason' => 'campaign']);

    expect($taken['data'])->toMatchArray(['ok' => false, 'error' => 'avoucher.code_taken', 'status' => 409])
        ->and(DB::table('avoucher_promotions')->count())->toBe($promotions)
        ->and(avoucherMcpError('promoCreate', ['name' => 'X', 'reason' => 'r'])->error)->toBe('invalid')
        ->and(avoucherMcpError('promoCreate', ['name' => 'X', 'percent' => '10', 'amount' => '5', 'currency' => 'EUR', 'reason' => 'r'])->error)->toBe('invalid')
        ->and(avoucherMcpError('promoCreate', ['name' => 'X', 'amount' => '5', 'reason' => 'r'])->extra['errors'])->toHaveKey('currency')
        ->and(avoucherMcpError('promoCreate', ['name' => 'X', 'percent' => '150', 'reason' => 'r'])->error)->toBe('invalid')
        ->and(avoucherMcpError('promoCreate', ['name' => 'X', 'percent' => '10', 'code' => 'ÉTÉ10', 'reason' => 'r'])->extra['errors'])->toHaveKey('code')
        ->and(avoucherMcpError('promoCreate', ['name' => 'X', 'percent' => '10', 'generate' => 10001, 'reason' => 'r'])->error)->toBe('invalid')
        ->and(avoucherMcpError('promoCreate', ['name' => 'X', 'percent' => '10'])->extra['errors'])->toHaveKey('reason');

    $fixed = AvoucherTool::operations()->promoCreate(['name' => 'Five off', 'amount' => '5.00', 'currency' => 'eur', 'min_subtotal' => '20', 'reason' => 'r']);

    expect($fixed['promotion']['discount'])->toContain('5.00')->toContain('EUR')
        ->and($fixed)->not->toHaveKey('public_code')->not->toHaveKey('generated');
});

it('disables a promotion once, with a reason', function () {
    $id = AvoucherTool::operations()->promoCreate(['name' => 'Short', 'percent' => '10', 'reason' => 'r'])['promotion']['id'];

    $missing = avoucherMcpError('promoDisable', ['promotion' => $id]);
    $done = avoucherMcpCall(Tools\PromoDisableTool::class, ['promotion' => $id, 'reason' => 'campaign over']);
    $again = avoucherMcpCall(Tools\PromoDisableTool::class, ['promotion' => $id, 'reason' => 'campaign over']);

    expect($missing->extra['errors'])->toHaveKey('reason')
        ->and($done['data']['promotion']['status'])->toBe('disabled')
        ->and($again['data'])->toMatchArray(['ok' => false, 'error' => 'avoucher.conflict', 'status' => 409])
        ->and(DB::table('avoucher_journal')->where('action', 'promo_disabled')->value('actor'))->toBe('mcp:' . AVOUCHER_MCP_MANAGER)
        ->and(json_decode(DB::table('avoucher_journal')->where('action', 'promo_disabled')->value('data'), true)['reason'])->toBe('campaign over')
        ->and(avoucherMcpError('promoDisable', ['promotion' => 999, 'reason' => 'r'])->error)->toBe('not_found');
});

it('voids only an unused card that no checkout holds, after confirm=true', function () {
    $unused = avoucherCard(5000);
    $spent = avoucherCard(5000);
    $held = avoucherCard(5000);
    DB::table('avoucher_gift_cards')->where('code_id', $spent['id'])->update(['balance_minor' => 3000]);
    DB::table('avoucher_gift_cards')->where('code_id', $held['id'])->update(['held_minor' => 5000]);
    $uuid = static fn (array $card) => (string) DB::table('avoucher_codes')->where('id', $card['id'])->value('uuid');
    $void = static fn (string $card) => ['card' => $card, 'reason' => 'order refunded', 'amount_minor' => 5000, 'owed_minor' => 5000, 'confirm' => true];

    $unconfirmed = avoucherPersonError('giftcardVoid', ['card' => $uuid($unused), 'reason' => 'order refunded']);
    $partly = avoucherPersonError('giftcardVoid', $void($uuid($spent)));
    $holding = avoucherPersonError('giftcardVoid', $void($uuid($held)));
    $voided = avoucherPersonCall('giftcardVoid', $void($uuid($unused)));
    $again = avoucherPersonError('giftcardVoid', $void($uuid($unused)));

    expect($unconfirmed->extra['errors'])->toHaveKey('confirm')
        ->and($partly->error)->toBe('refused')
        ->and($holding->error)->toBe('avoucher.conflict')
        ->and($voided['data']['card'])->toMatchArray(['status' => 'void', 'usable' => false, 'balance_minor' => 5000])
        ->and(end($voided['data']['card']['journal']))->toMatchArray(['action' => 'voided', 'actor' => 'manager:' . AVOUCHER_MCP_MANAGER, 'data' => ['reason' => 'order refunded']])
        ->and($again->error)->toBe('avoucher.conflict')
        ->and(DB::table('avoucher_codes')->whereIn('id', [$spent['id'], $held['id']])->pluck('status')->unique()->all())->toBe(['active'])
        ->and(avoucherPersonError('giftcardVoid', $void('not-a-uuid'))->error)->toBe('invalid')
        ->and(avoucherPersonError('giftcardVoid', $void('0192a4f0-7c1e-7d3a-9b1e-000000000000'))->error)->toBe('not_found');
});

it('refuses an agent that releases or voids a card, whatever it sends, and writes nothing', function () {
    $card = avoucherCard(5000);
    DB::table('avoucher_codes')->where('id', $card['id'])->update(['expires_at' => Carbon::now()->subDays(3)]);
    $uuid = (string) DB::table('avoucher_codes')->where('id', $card['id'])->value('uuid');
    // Role 1, the confirmation and the matching amount and day change nothing.
    avoucherMcpAs(AVOUCHER_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE], 1);
    $args = ['card' => $uuid, 'confirm' => true, 'amount_minor' => 5000, 'owed_minor' => 5000, 'expired_on' => Carbon::now()->subDays(3)->toDateString(), 'reason' => 'The owner agreed'];
    $release = avoucherMcpCall(Tools\GiftCardReleaseTool::class, $args);
    $quote = avoucherMcpCall(Tools\GiftCardReleaseTool::class, ['card' => $uuid]);
    $void = avoucherMcpCall(Tools\GiftCardVoidTool::class, $args);

    expect($release['data'])->toMatchArray(['ok' => false, 'error' => 'refused', 'status' => 403])
        ->and($release['data']['message'])->toContain('Only a person')->toContain('tab Gift cards')
        ->and($quote['data'])->toMatchArray(['error' => 'refused', 'status' => 403])->not->toHaveKey('release')
        ->and($void['data'])->toMatchArray(['ok' => false, 'error' => 'refused', 'status' => 403])
        ->and($void['data']['message'])->toContain('Only a person')->toContain('in the manager, aFina module, tab Gift cards')->not->toContain('no page')
        ->and(DB::table('avoucher_codes')->where('id', $card['id'])->value('status'))->toBe('active')
        ->and(DB::table('avoucher_liability_movements')->count())->toBe(0)
        ->and(DB::table('avoucher_journal')->whereIn('action', ['voided', 'expiry_released'])->count())->toBe(0);
});

it('never answers with a full code, wherever one is planted', function () {
    $card = avoucherCard(5000);
    $victim = avoucherCard(5000);
    avoucherMcpShop();
    $plain = str_replace('-', '', $card['code']);
    $spaced = str_replace('-', ' ', $card['code']);
    $uuid = (string) DB::table('avoucher_codes')->where('id', $victim['id'])->value('uuid');
    $answers = [];

    // In arguments: as last4, order, source and reasons, dashed and undashed.
    foreach ([$card['code'], $plain, strtolower($card['code']), $spaced] as $planted) {
        $answers[] = avoucherMcpCall(Tools\GiftCardsTool::class, ['last4' => $planted]);
        $answers[] = avoucherMcpCall(Tools\GiftCardsTool::class, ['order' => $planted]);
        $answers[] = avoucherMcpCall(Tools\GiftCardsTool::class, ['order' => '900', 'source' => $planted]);
        $answers[] = avoucherMcpCall(Tools\GiftCardResendTool::class, ['order' => $planted, 'reason' => 'code ' . $planted]);
        $answers[] = avoucherMcpCall(Tools\GiftCardResendTool::class, ['order' => '900', 'reason' => 'customer typed ' . $planted]);
        $answers[] = avoucherMcpCall(Tools\PromoDisableTool::class, ['promotion' => $planted, 'reason' => $planted]);
        $answers[] = avoucherMcpCall(Tools\GiftCardVoidTool::class, ['card' => $planted, 'reason' => $planted, 'confirm' => true]);
        $answers[] = avoucherMcpCall(Tools\PromoCreateTool::class, ['name' => 'Leak ' . $planted, 'percent' => '10', 'code' => $planted, 'reason' => $planted]);
    }

    // In a journal reason written before the redaction (an older version or another writer).
    DB::table('avoucher_journal')->insert(['code_id' => $card['id'], 'action' => 'note', 'actor' => 'console',
        'data' => json_encode(['reason' => 'old note ' . $card['code'], 'secret' => $card['code']]), 'created_at' => Carbon::now()]);
    $answers[] = avoucherMcpCall(Tools\GiftCardVoidTool::class, ['card' => $uuid, 'reason' => 'refund of ' . $card['code'], 'confirm' => true]);
    $answers[] = avoucherMcpCall(Tools\GiftCardsTool::class, ['order' => '900']);
    $answers[] = avoucherMcpCall(Tools\PromosTool::class);
    $answers[] = avoucherMcpCall(Tools\PromoStatsTool::class);
    $json = implode("\n", array_column($answers, 'json'));
    $written = (string) json_encode(DB::table('avoucher_journal')->where('action', '!=', 'note')->get()) . json_encode(DB::table('avoucher_promotions')->get());

    expect(array_filter(array_column($answers, 'ok')))->not->toBe([])
        ->and(strtoupper($json))->not->toContain($card['code'])->not->toContain($plain)->not->toContain($spaced)
        ->and(strtoupper($written))->not->toContain($card['code'])->not->toContain($plain)->not->toContain($spaced)
        ->and($json)->toContain('[code]');
});

it('shows ids in the journal as they are and masks codes in any field', function () {
    $card = avoucherCard(5000);
    avoucherMcpShop();
    $uuid = (string) DB::table('avoucher_codes')->where('id', $card['id'])->value('uuid');
    $redemption = '7c3e4a5b-7d3a-4b2e-9b4e-a83c672c8722';
    $order = '5f3c2b7e-4d6a-4c8e-a830-671c872215e9';
    $lower = strtolower($card['code']);
    DB::table('avoucher_journal')->insert([
        ['code_id' => $card['id'], 'action' => 'redeemed', 'actor' => 'avoucher', 'created_at' => Carbon::now(), 'data' => json_encode([
            'redemption' => $redemption, 'amount_minor' => 1000, 'order_source' => 'scommerce', 'order_local_id' => $order])],
        ['code_id' => $card['id'], 'action' => 'note', 'actor' => 'mcp:' . $card['code'], 'created_at' => Carbon::now(), 'data' => json_encode([
            'redemption' => $card['code'], 'credit' => $lower, 'batch' => 'x', 'order_local_id' => 'A-' . $card['code'], 'order_source' => $lower,
            'reason' => "order {$order} ref 9876543298765432, card {$card['code']}"])],
    ]);

    avoucherPersonCall('giftcardVoid', ['card' => $uuid, 'reason' => "refund of order {$order} (ref 9876543298765432)", 'amount_minor' => 5000, 'owed_minor' => 5000, 'confirm' => true]);
    $journal = avoucherMcpCall(Tools\GiftCardsTool::class, ['order' => '900'])['data']['cards'][0]['journal'];
    [$redeemed, $note, $voided] = array_slice($journal, -3);

    expect($redeemed['data'])->toBe(['redemption' => $redemption, 'amount_minor' => 1000, 'order_source' => 'scommerce', 'order_local_id' => $order])
        ->and($note['actor'])->toBe('mcp:[code]')
        ->and($note['data'])->toBe(['redemption' => '[code]', 'credit' => '[code]', 'batch' => 'x', 'order_local_id' => '[code]', 'order_source' => '[code]',
            'reason' => "order {$order} ref 9876543298765432, card [code]"])
        ->and($voided['data'])->toBe(['reason' => "refund of order {$order} (ref 9876543298765432)"])
        ->and(DB::table('avoucher_journal')->where('action', 'voided')->value('data'))->toContain($order)->toContain('9876543298765432');
});

it('refuses writes on an eMCP that cannot gate them, but still reads', function () {
    Compat::$missing = ['WritesSite', 'DestructiveSite'];

    foreach (AVOUCHER_MCP_WRITES as $operation) {
        expect(avoucherMcpError($operation, ['order' => '900', 'reason' => 'x'])->error)->toBe('refused', $operation);
    }

    Compat::$missing = ['DestructiveSite'];

    expect(avoucherMcpError('giftcardVoid', ['card' => '0192a4f0-7c1e-7d3a-9b1e-000000000000', 'reason' => 'x', 'confirm' => true])->error)->toBe('refused')
        ->and(avoucherMcpError('giftcardRelease', ['card' => '0192a4f0-7c1e-7d3a-9b1e-000000000000', 'confirm' => true, 'amount_minor' => 5000])->error)->toBe('refused')
        ->and(AvoucherTool::operations()->promos([]))->toHaveKey('promotions');
});

it('offers twelve avoucher tools to eMCP with the right markers, only when enabled', function () {
    $registry = new ToolRegistry();
    $this->app->instance(ToolRegistry::class, $registry);
    (new aVoucherServiceProvider($this->app))->boot();
    $names = array_map(static fn (string $class) => (new $class())->name(), $registry->toolsFor('content'));

    expect($registry->rejected)->toBe([])
        ->and($names)->toBe(['avoucher.giftcards', 'avoucher.promos', 'avoucher.promo.stats', 'avoucher.giftcard.resend', 'avoucher.promo.create',
            'avoucher.promo.disable', 'avoucher.giftcard.void', 'avoucher.treatments', 'avoucher.treatment.approve', 'avoucher.giftcard.classify',
            'avoucher.giftcard.release', 'avoucher.treatment.propose'])
        ->and((new Tools\GiftCardsTool())->annotations())->toBe(['readOnlyHint' => true])
        ->and((new Tools\PromoCreateTool())->annotations())->toBe(['destructiveHint' => false])
        ->and(is_subclass_of(Tools\GiftCardResendTool::class, WritesSite::class))->toBeTrue()
        ->and(is_subclass_of(Tools\GiftCardVoidTool::class, DestructiveSite::class))->toBeTrue()
        ->and(is_subclass_of(Tools\GiftCardReleaseTool::class, DestructiveSite::class))->toBeTrue()
        ->and((new Tools\GiftCardReleaseTool())->annotations())->toBe((new Tools\GiftCardVoidTool())->annotations())
        ->and(is_subclass_of(Tools\TreatmentProposeTool::class, WritesSite::class))->toBeTrue()
        ->and(is_subclass_of(Tools\PromosTool::class, WritesSite::class))->toBeFalse()
        ->and(Tools\GiftCardVoidTool::reversible())->toBeFalse()
        ->and(Tools\GiftCardReleaseTool::reversible())->toBeFalse()
        ->and((new Tools\PromosTool())->definitionRevision())->toBe('avoucher-' . aVoucherServiceProvider::VERSION);

    $this->app['config']->set('cms.settings.aVoucher.mcp.server', 'shop');
    expect((new ToolProvider())->server())->toBe('shop');

    $off = new ToolRegistry();
    $this->app->instance(ToolRegistry::class, $off);
    $this->app['config']->set('cms.settings.aVoucher.mcp.enabled', false);
    (new aVoucherServiceProvider($this->app))->boot();

    expect($off->tools)->toBe([]);
});

it('lists unknown cards for review, and lets a person approve a rule and classify cards, with the manager and reason', function () {
    $old = avoucherCard(5000);
    $other = avoucherCard(2500);
    $uuid = static fn (array $card) => (string) DB::table('avoucher_codes')->where('id', $card['id'])->value('uuid');

    $review = avoucherMcpCall(Tools\GiftCardsTool::class, ['review' => true]);
    expect($review['data']['unclassified'])->toBe(2)
        ->and($review['data']['cards'][0]['treatment'])->toMatchArray(['value' => 'unknown', 'source' => 'none', 'classification' => null])
        ->and($review['data']['cards'][0]['liability_minor'])->toBeNull()
        ->and(avoucherMcpError('giftcards', ['review' => true, 'order' => '900'])->error)->toBe('invalid');

    $approved = avoucherPersonCall('treatmentApprove', ['treatment' => 'multi_purpose', 'from' => Carbon::now()->toDateString(),
        'apply_to_unknown' => true, 'reason' => 'Accountant: usable for any goods']);
    expect($approved['data']['classified'])->toBe(2)
        ->and($approved['data']['rule'])->toMatchArray(['entity' => 'shop', 'sku' => '*', 'treatment' => 'multi_purpose', 'source' => 'manager',
            'reason' => 'Accountant: usable for any goods', 'actor' => 'manager:' . AVOUCHER_MCP_MANAGER])
        ->and(avoucherMcpCall(Tools\TreatmentsTool::class)['data']['rules'])->toHaveCount(1)
        ->and(avoucherMcpCall(Tools\GiftCardsTool::class, ['review' => true])['data']['unclassified'])->toBe(0);

    // A decided treatment changes only with confirm=true; the change is journaled with the reason.
    $args = ['card' => $uuid($old), 'treatment' => 'single_purpose', 'reason' => 'Accountant: only for the spa'];
    expect(avoucherPersonError('giftcardClassify', $args)->error)->toBe('invalid')
        ->and(avoucherPersonError('giftcardClassify', ['treatment' => 'unknown'] + $args)->error)->toBe('invalid')
        ->and(avoucherPersonError('giftcardClassify', ['from' => '2000-01-01', 'confirm' => true] + $args)->error)->toBe('invalid')
        ->and(avoucherPersonError('treatmentApprove', ['treatment' => 'vat_free', 'from' => '2026-01-01', 'reason' => 'x'])->error)->toBe('invalid')
        ->and(avoucherPersonError('treatmentApprove', ['treatment' => 'multi_purpose', 'from' => '2026-13-01', 'reason' => 'x'])->error)->toBe('invalid');

    $changed = avoucherPersonCall('giftcardClassify', ['confirm' => true] + $args)['data']['card'];
    expect($changed['treatment'])->toMatchArray(['value' => 'single_purpose', 'source' => 'manager', 'reason' => 'Accountant: only for the spa'])
        ->and(end($changed['journal']))->toMatchArray(['action' => 'classified', 'actor' => 'manager:' . AVOUCHER_MCP_MANAGER,
            'data' => ['classification' => $changed['treatment']['classification'], 'treatment' => 'single_purpose', 'reason' => 'Accountant: only for the spa']]);

    // Voiding records a release of what the card owed, under the treatment in force.
    $voided = avoucherPersonCall('giftcardVoid', ['card' => $uuid($other), 'reason' => 'order refunded', 'amount_minor' => 2500, 'owed_minor' => 2500, 'confirm' => true])['data']['card'];
    expect(array_column($voided['movements'], 'kind'))->toBe(['opening', 'void'])
        ->and(array_column($voided['movements'], 'role'))->toBe(['memo', 'release'])
        ->and($voided['liability_minor'])->toBe(0)
        ->and(json_encode($voided))->not->toContain($other['code']);
});

it('refuses an agent that approves a rule or classifies a card, whatever it sends, and names the page', function () {
    $card = avoucherCard(5000);
    $uuid = (string) DB::table('avoucher_codes')->where('id', $card['id'])->value('uuid');
    // Role 1 and the confirmation change nothing.
    avoucherMcpAs(AVOUCHER_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE], 1);
    $args = ['treatment' => 'multi_purpose', 'from' => Carbon::now()->toDateString(), 'apply_to_unknown' => true, 'confirm' => true, 'reason' => 'The owner agreed'];
    $approve = avoucherMcpCall(Tools\TreatmentApproveTool::class, $args);
    $classify = avoucherMcpCall(Tools\GiftCardClassifyTool::class, ['card' => $uuid, 'classification' => ''] + $args);

    expect($approve['data'])->toMatchArray(['ok' => false, 'error' => 'refused', 'status' => 403])
        ->and($approve['data']['message'])->toContain('avoucher.treatment.propose')->toContain('tab Gift cards')
        ->and($classify['data'])->toMatchArray(['ok' => false, 'error' => 'refused', 'status' => 403])
        ->and($classify['data']['message'])->toContain('Only a person')->toContain('in the manager, aFina module, tab Gift cards')->not->toContain('no page')
        ->and(DB::table('avoucher_treatment_rules')->count())->toBe(0)
        ->and(DB::table('avoucher_card_treatments')->count())->toBe(0)
        ->and(DB::table('avoucher_liability_movements')->count())->toBe(0);
});

it('takes rules only for the one issuer of the site or for one that cards sold earlier carry', function () {
    $old = avoucherCard(5000);
    $terms = ['treatment' => 'multi_purpose', 'from' => Carbon::now()->toDateString(), 'apply_to_unknown' => true, 'reason' => 'Accountant agreed'];
    $refused = static fn (AdminFailure $e): array => [$e->error, array_key_first($e->extra['errors'] ?? [])];
    // Another issuer from now on. Cards sold before keep theirs.
    app('config')->set('cms.settings.aVoucher.issuer', 'acme');
    Illuminate\Container\Container::getInstance()->forgetInstance(Elcreator\aVoucher\GiftCards\GiftCardSettings::class);
    $new = app(Elcreator\aVoucher\Codes\CodeRepository::class)->create('gift_card', 'acme', 'live', null);
    $treatments = app(Treatments::class);

    expect($refused(avoucherPersonError('treatmentApprove', ['entity' => 'acmee'] + $terms)))->toBe(['invalid', 'entity'])
        ->and(avoucherMcpError('treatmentPropose', ['entity' => 'acmee'] + $terms)->error)->toBe('invalid')
        ->and(DB::table('avoucher_treatment_rules')->count() + DB::table('avoucher_treatment_proposals')->count())->toBe(0)
        // Without an entity the rule is the site's issuer's and leaves the older card alone.
        ->and(avoucherPersonCall('treatmentApprove', $terms)['data'])->toMatchArray(['classified' => 1])
        ->and($treatments->latest($new->id)->treatment)->toBe('multi_purpose')
        ->and($treatments->latest($old['id'])->treatment)->toBe('unknown')
        // Named, the older issuer's cards are decided too, and no stored issuer changes.
        ->and(avoucherPersonCall('treatmentApprove', ['entity' => 'shop'] + $terms)['data'])->toMatchArray(['classified' => 1])
        ->and($treatments->latest($old['id'])->toArray())->toMatchArray(['value' => 'multi_purpose', 'entity' => 'shop'])
        ->and(DB::table('avoucher_codes')->orderBy('id')->pluck('issuer')->all())->toBe(['shop', 'acme']);
});

it('approves no proposal for an issuer the site no longer has', function () {
    $proposal = avoucherMcpCall(Tools\TreatmentProposeTool::class, ['treatment' => 'multi_purpose', 'from' => '2026-12-01', 'reason' => 'Any goods'])['data']['proposal'];
    app('config')->set('cms.settings.aVoucher.issuer', 'acme');
    Illuminate\Container\Container::getInstance()->forgetInstance(Elcreator\aVoucher\GiftCards\GiftCardSettings::class);

    expect(avoucherPersonError('treatmentProposalApprove', ['proposal' => $proposal['id'], 'cards' => 0, 'reason' => 'ok', 'confirm' => true])->error)->toBe('invalid')
        ->and(DB::table('avoucher_treatment_rules')->count())->toBe(0)
        ->and(DB::table('avoucher_treatment_proposals')->value('status'))->toBe('open')
        ->and(avoucherPersonCall('treatmentProposalDecline', ['proposal' => $proposal['id']])['data']['proposal']['status'])->toBe('declined');
});

it('stores an agent\'s proposal once, without classifying anything, and lets only a person decide it', function () {
    $card = avoucherCard(5000);
    avoucherCard(2500);
    $today = Carbon::now()->toDateString();
    $args = ['treatment' => 'multi_purpose', 'from' => $today, 'reason' => 'Usable for any goods'];
    $first = avoucherMcpCall(Tools\TreatmentProposeTool::class, $args);
    $again = avoucherMcpCall(Tools\TreatmentProposeTool::class, ['sku' => '*', 'reason' => 'Sent again'] + $args);
    $id = $first['data']['proposal']['id'];

    expect($first['ok'])->toBeTrue()
        ->and($first['data']['created'])->toBeTrue()
        ->and($first['data']['proposal'])->toMatchArray(['status' => 'open', 'entity' => 'shop', 'sku' => '*', 'treatment' => 'multi_purpose', 'effective_from' => $today,
            'reason' => 'Usable for any goods', 'proposed_by' => 'mcp:' . AVOUCHER_MCP_MANAGER, 'decided_by' => null, 'unknown_cards' => 2])
        ->and($again['data']['created'])->toBeFalse()
        ->and($again['data']['proposal'])->toBe($first['data']['proposal'])
        ->and(DB::table('avoucher_treatment_proposals')->count())->toBe(1)
        ->and(DB::table('avoucher_journal')->where('action', 'treatment_proposed')->count())->toBe(1)
        ->and(avoucherMcpError('treatmentPropose', ['treatment' => 'vat_free'] + $args)->error)->toBe('invalid')
        ->and(avoucherMcpError('treatmentPropose', ['from' => ''] + $args)->error)->toBe('invalid')
        ->and(avoucherMcpError('treatmentPropose', ['reason' => ''] + $args)->error)->toBe('invalid');

    // Neither decision is the agent's, although no tool offers them.
    expect(avoucherMcpError('treatmentProposalApprove', ['proposal' => $id, 'cards' => 2, 'reason' => 'x', 'confirm' => true])->error)->toBe('refused')
        ->and(avoucherMcpError('treatmentProposalDecline', ['proposal' => $id])->error)->toBe('refused')
        ->and(DB::table('avoucher_treatment_rules')->count())->toBe(0)
        ->and(DB::table('avoucher_card_treatments')->count())->toBe(0)
        ->and(DB::table('avoucher_liability_movements')->count())->toBe(0)
        ->and(app(Treatments::class)->stampIssued($card['id'], 'shop', ['GIFT-1'], Carbon::now())->treatment)->toBe('unknown');

    $approved = avoucherPersonCall('treatmentProposalApprove', ['proposal' => $id, 'cards' => 2, 'reason' => 'Accountant agreed', 'confirm' => true])['data'];
    $listed = avoucherMcpCall(Tools\TreatmentsTool::class, ['proposals' => true])['data'];

    expect($approved['classified'])->toBe(2)
        ->and($approved['rule'])->toMatchArray(['actor' => 'manager:' . AVOUCHER_MCP_MANAGER, 'reason' => 'Accountant agreed'])
        ->and($listed['open'])->toBe(0)
        ->and($listed['proposals'][0])->toMatchArray(['id' => $id, 'status' => 'approved', 'decided_by' => 'manager:' . AVOUCHER_MCP_MANAGER,
            'decision_reason' => 'Accountant agreed', 'rule' => $approved['rule']['id']])
        ->and($listed['proposals'][0])->not->toHaveKey('unknown_cards');

    // Approved twice: the second one changes nothing.
    expect(avoucherPersonError('treatmentProposalApprove', ['proposal' => $id, 'cards' => 0, 'reason' => 'x', 'confirm' => true])->error)->toBe('avoucher.proposal_decided')
        ->and(avoucherPersonError('treatmentProposalDecline', ['proposal' => $id])->error)->toBe('avoucher.proposal_decided')
        ->and(DB::table('avoucher_treatment_rules')->count())->toBe(1);
});

it('keeps one proposal per rule when two calls propose it at once', function () {
    $proposals = Illuminate\Container\Container::getInstance()->make(Elcreator\aVoucher\Accounting\Proposals::class);
    // What two concurrent calls do: each stores without having seen the other's proposal.
    [$first, $created] = $proposals->open('shop', 'gift-*', 'multi_purpose', '2026-12-01', 'Usable for any goods', 'mcp:1');
    [$second, $again] = $proposals->open('Shop', 'GIFT-*', 'multi_purpose', '2026-12-01', 'Usable for any goods', 'mcp:2');

    expect($created)->toBeTrue()->and($again)->toBeFalse()
        ->and($second->uuid)->toBe($first->uuid)
        ->and(DB::table('avoucher_treatment_proposals')->count())->toBe(1)
        ->and(DB::table('avoucher_journal')->where('action', 'treatment_proposed')->count())->toBe(1);

    $twin = ['uuid' => (string) Illuminate\Support\Str::uuid()] + (array) $first;
    unset($twin['id']);
    expect(fn () => DB::table('avoucher_treatment_proposals')->insert($twin))->toThrow(Illuminate\Database\QueryException::class);
});

it('does not let an agent repeat a proposal a person declined, but takes another one', function () {
    avoucherCard(5000);
    $args = ['treatment' => 'promotional', 'from' => '2026-01-01', 'sku' => 'gift-*', 'reason' => 'Looks like a giveaway'];
    $id = avoucherMcpCall(Tools\TreatmentProposeTool::class, $args)['data']['proposal']['id'];
    $declined = avoucherPersonCall('treatmentProposalDecline', ['proposal' => $id])['data']['proposal'];
    $repeated = avoucherMcpCall(Tools\TreatmentProposeTool::class, ['sku' => 'GIFT-*', 'reason' => 'Please'] + $args)['data'];

    // No reason given is kept as none.
    expect($declined)->toMatchArray(['status' => 'declined', 'decision_reason' => null, 'rule' => null])
        ->and($repeated)->toMatchArray(['ok' => false, 'error' => 'avoucher.proposal_decided', 'status' => 409])
        ->and($repeated['proposal']['id'])->toBe($id)
        ->and(avoucherMcpCall(Tools\TreatmentProposeTool::class, ['treatment' => 'multi_purpose'] + $args)['data']['created'])->toBeTrue()
        ->and(DB::table('avoucher_treatment_rules')->count())->toBe(0);
});

it('approves nothing when another number of cards would be classified than the person saw', function () {
    $treatments = app(Treatments::class);
    $today = Carbon::now()->toDateString();
    avoucherCard(5000);
    $second = avoucherCard(2500);
    $id = avoucherMcpCall(Tools\TreatmentProposeTool::class, ['treatment' => 'multi_purpose', 'from' => $today, 'reason' => 'Usable for any goods'])['data']['proposal']['id'];
    $treatments->classify($second['id'], 'promotional', $today, 'shop', 'A giveaway', 'manager:1');
    $approve = ['proposal' => $id, 'cards' => 2, 'reason' => 'Accountant agreed', 'confirm' => true];
    $refused = avoucherPersonError('treatmentProposalApprove', $approve);

    expect($refused->error)->toBe('avoucher.proposal_changed')
        ->and($refused->extra)->toBe(['cards' => 1])
        ->and(DB::table('avoucher_treatment_rules')->count())->toBe(0)
        ->and(DB::table('avoucher_journal')->where('action', 'treatment_rule')->count())->toBe(0)
        ->and(DB::table('avoucher_card_treatments')->count())->toBe(1)
        ->and(avoucherPersonError('treatmentProposalApprove', ['confirm' => ''] + $approve)->error)->toBe('invalid')
        ->and(avoucherPersonError('treatmentProposalApprove', ['cards' => ''] + $approve)->error)->toBe('invalid')
        ->and(avoucherPersonError('treatmentProposalApprove', ['proposal' => 'x'] + $approve)->error)->toBe('avoucher.proposal_not_found')
        ->and(avoucherPersonCall('treatmentProposalApprove', ['cards' => 1] + $approve)['data']['classified'])->toBe(1)
        ->and($treatments->latest($second['id'])->treatment)->toBe('promotional');
});

it('counts and classifies a card issued while the approval waited for the issuing lock', function (bool $proposed) {
    avoucherCard(5000);
    $terms = ['treatment' => 'multi_purpose', 'from' => Carbon::now()->toDateString(), 'reason' => 'Usable for any goods'];
    $id = $proposed ? avoucherMcpCall(Tools\TreatmentProposeTool::class, $terms)['data']['proposal']['id'] : null;
    $late = null;
    $queries = [];

    // SQLite has no row locks: the late card commits as the approval gets the lock it waited for.
    DB::listen(static function ($query) use (&$late, &$queries): void {
        $queries[] = $query->sql;

        if ($late === null && str_contains($query->sql, 'avoucher_treatment_lock')) {
            $late = [];
            $late = avoucherCard(2500);
        }
    });

    $approved = $proposed
        ? avoucherPersonCall('treatmentProposalApprove', ['proposal' => $id, 'cards' => 2, 'reason' => 'Accountant agreed', 'confirm' => true])
        : avoucherPersonCall('treatmentApprove', $terms + ['apply_to_unknown' => true]);
    $first = static fn (string $part): int => array_key_first(array_filter($queries, static fn (string $sql): bool => str_contains($sql, $part))) ?? -1;
    $lock = $first('avoucher_treatment_lock');

    expect($approved['data']['classified'])->toBe(2)
        ->and(app(Treatments::class)->latest($late['id'])->treatment)->toBe('multi_purpose')
        ->and($lock)->toBeGreaterThanOrEqual(0)
        ->and($first('insert into "avoucher_treatment_rules"'))->toBeGreaterThan($lock)
        ->and($first('not exists'))->toBeGreaterThan($lock);
})->with(['a proposal' => true, 'a rule added by hand' => false]);

it('reads nothing without a lock before the approval holds the rule lock', function (bool $proposed) {
    $terms = ['treatment' => 'multi_purpose', 'from' => Carbon::now()->toDateString(), 'reason' => 'Usable for any goods'];
    $id = $proposed ? avoucherMcpCall(Tools\TreatmentProposeTool::class, $terms)['data']['proposal']['id'] : null;
    $connection = DB::connection();
    $grammar = $connection->getQueryGrammar();
    // SQLite has no row locks: mark them, to see which reads lock on MySQL or PostgreSQL.
    $connection->setQueryGrammar(new class ($connection) extends Illuminate\Database\Query\Grammars\SQLiteGrammar {
        protected function compileLock(Illuminate\Database\Query\Builder $query, $value)
        {
            return $value === true ? '/* for update */' : '/* shared */';
        }
    });
    $inside = [];
    DB::listen(static function ($query) use (&$inside): void {
        if ($query->connection->transactionLevel() > 0) {
            $inside[] = $query->sql;
        }
    });

    try {
        $proposed
            ? avoucherPersonCall('treatmentProposalApprove', ['proposal' => $id, 'cards' => 0, 'reason' => 'Accountant agreed', 'confirm' => true])
            : avoucherPersonCall('treatmentApprove', $terms + ['apply_to_unknown' => true]);
    } finally {
        $connection->setQueryGrammar($grammar);
    }

    // On repeatable read, a plain read before the lock would fix a snapshot without the cards issued meanwhile.
    $lock = array_key_first(array_filter($inside, static fn (string $sql): bool => str_contains($sql, 'avoucher_treatment_lock')));

    expect($lock)->toBe($proposed ? 1 : 0)
        ->and(array_filter(array_slice($inside, 0, $lock + 1), static fn (string $sql): bool => !str_contains($sql, '/* for update */')))->toBe([]);
})->with(['a proposal' => true, 'a rule added by hand' => false]);

it('leaves a card another manager classified after the unknown-card query alone when applying a rule', function () {
    $raced = avoucherCard(5000);
    $other = avoucherCard(2500);
    $treatments = app(Treatments::class);
    $classified = false;

    // Another manager classifies the card between the unknown-card query and its card lock.
    DB::listen(static function ($query) use ($raced, $treatments, &$classified): void {
        if (!$classified && str_contains($query->sql, 'not exists') && str_contains($query->sql, 'avoucher_card_treatments')) {
            $classified = true;
            $treatments->classify($raced['id'], 'single_purpose', Carbon::now()->toDateString(), 'shop', 'Accountant: only for the spa', 'mgr:2');
        }
    });

    $approved = avoucherPersonCall('treatmentApprove', ['treatment' => 'multi_purpose', 'from' => Carbon::now()->toDateString(),
        'apply_to_unknown' => true, 'reason' => 'Accountant: usable for any goods']);

    expect($classified)->toBeTrue()
        ->and($approved['data']['classified'])->toBe(1)
        ->and($treatments->latest($raced['id'])->treatment)->toBe('single_purpose')
        ->and(DB::table('avoucher_card_treatments')->where('code_id', $raced['id'])->count())->toBe(1)
        ->and($treatments->latest($other['id'])->treatment)->toBe('multi_purpose');
});

it('applies a general rule only to the unknown cards it is the rule in force for', function () {
    $treatments = app(Treatments::class);
    $treatments->approve('shop', 'GIFT-SPV', 'unknown', Carbon::now()->toDateString(), 'Accountant: decide each spa card', 'mgr:1');
    $spv = avoucherCard(5000);
    $other = avoucherCard(2500);
    $treatments->stampIssued($spv['id'], 'shop', ['GIFT-SPV'], Carbon::now());
    $treatments->stampIssued($other['id'], 'shop', ['GIFT-100'], Carbon::now());

    $approved = avoucherPersonCall('treatmentApprove', ['treatment' => 'multi_purpose', 'from' => Carbon::now()->toDateString(),
        'apply_to_unknown' => true, 'reason' => 'Accountant: usable for any goods']);
    $later = avoucherCard(1000);

    // The SKU exception still wins, as it does for a card issued now.
    expect($approved['data']['classified'])->toBe(1)
        ->and($treatments->latest($spv['id'])->treatment)->toBe('unknown')
        ->and($treatments->latest($other['id'])->treatment)->toBe('multi_purpose')
        ->and($treatments->stampIssued($later['id'], 'shop', ['GIFT-SPV'], Carbon::now())->treatment)->toBe('unknown');
});

it('applies a rule for the product SKU to an unknown card issued for a variant with its own SKU', function () {
    $treatments = app(Treatments::class);
    $card = avoucherCard(5000);
    $treatments->stampIssued($card['id'], 'shop', ['GIFT-SPV-RED', 'GIFT-SPV'], Carbon::now());

    $approved = avoucherPersonCall('treatmentApprove', ['treatment' => 'single_purpose', 'sku' => 'GIFT-SPV',
        'from' => Carbon::now()->toDateString(), 'apply_to_unknown' => true, 'reason' => 'Accountant: only for the spa']);

    // Matched against both SKUs, as on the issue day.
    expect($approved['data']['classified'])->toBe(1)
        ->and($treatments->latest($card['id'])->treatment)->toBe('single_purpose')
        ->and($treatments->skus($card['id']))->toBe(['GIFT-SPV-RED', 'GIFT-SPV']);
});

it('shows the last movements of a card and says when older ones exist', function () {
    $card = avoucherCard(5000);
    $ledger = app(Elcreator\aVoucher\Accounting\LiabilityLedger::class);

    for ($i = 0; $i < Elcreator\aVoucher\Admin\Operations::JOURNAL_LIMIT; $i++) {
        $ledger->record($card['id'], 'redemption', -10, 'test:' . $i, 5000 - 10 * $i);
    }

    $shown = avoucherMcpCall(Tools\GiftCardsTool::class, ['order' => '900'])['data']['cards'][0];
    $ledger->record($card['id'], 'redemption', -10, 'test:last', 5000 - 10 * Elcreator\aVoucher\Admin\Operations::JOURNAL_LIMIT);
    $more = avoucherMcpCall(Tools\GiftCardsTool::class, ['order' => '900'])['data']['cards'][0];

    // An opening and 20 redemptions: the opening is shown first, then drops out with the 21st redemption.
    expect($shown['movements'])->toHaveCount(20)
        ->and($shown['movements'][0]['kind'])->toBe('redemption')
        ->and($shown['movements_truncated'])->toBeTrue()
        ->and($more['movements_truncated'])->toBeTrue()
        ->and(end($more['movements'])['reference'])->toBe('test:last');
});

it('loads no MCP class on a site without eMCP', function () {
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(avoucherPath('tests/Support/no-emcp.php')) . ' 2>&1', $out, $code);

    expect($code)->toBe(0)
        ->and(implode("\n", $out))->toBe('[]');
});
