<?php

use Elcreator\aFina\Security\Crypt;
use Elcreator\aVoucher\Codes\CodeGenerator;
use Elcreator\aVoucher\Codes\CodeRepository;
use Elcreator\aVoucher\Codes\CodeType;
use Elcreator\aVoucher\Codes\CodeVault;
use Elcreator\aVoucher\Codes\Journal;
use Elcreator\aVoucher\Codes\Keys;
use Elcreator\aVoucher\Codes\KeyStore;
use Elcreator\aVoucher\Manager\ManagerActions;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->app = avoucherBoot();
    $this->codes = $this->app->make(CodeRepository::class);
});

it('generates grouped codes from the unambiguous alphabet', function () {
    $generator = new CodeGenerator();
    $seen = [];

    for ($i = 0; $i < 300; $i++) {
        $code = $generator->generate();
        $seen[$code] = true;

        expect($code)->toMatch('/^[23456789ABCDEFGHJKLMNPQRSTUVWXYZ]{4}(-[23456789ABCDEFGHJKLMNPQRSTUVWXYZ]{4}){3}$/');
    }

    expect($seen)->toHaveCount(300)
        ->and(str_contains(CodeGenerator::ALPHABET, '0') || str_contains(CodeGenerator::ALPHABET, 'O')
            || str_contains(CodeGenerator::ALPHABET, '1') || str_contains(CodeGenerator::ALPHABET, 'I'))->toBeFalse()
        ->and(strlen(CodeGenerator::ALPHABET))->toBe(32)
        ->and((new CodeGenerator(12, 0))->generate('TEST'))->toMatch('/^TEST-[2-9A-HJ-NP-Z]{12}$/')
        ->and(fn () => new CodeGenerator(8))->toThrow(InvalidArgumentException::class);
});

it('refuses to create the key inside a transaction that could roll it back', function () {
    expect(fn () => DB::transaction(fn () => $this->codes->create(CodeType::GIFT_CARD, 'shop', 'live', null)))
        ->toThrow(RuntimeException::class, 'outside a database transaction')
        ->and(DB::table('avoucher_keys')->count())->toBe(0);

    $this->codes->warmUp();

    expect(DB::transaction(fn () => $this->codes->create(CodeType::GIFT_CARD, 'shop', 'live', null))->id)->toBeGreaterThan(0);
});

it('stores no clear code anywhere and finds a code by its keyed hash', function () {
    $this->codes->warmUp();
    $issued = DB::transaction(fn () => $this->codes->create(CodeType::GIFT_CARD, 'shop', 'live', null));
    $dump = avoucherDatabaseDump();
    $row = DB::table('avoucher_codes')->first();

    expect($dump)->not->toContain($issued->code)
        ->and($dump)->not->toContain(CodeGenerator::normalise($issued->code))
        ->and($dump)->not->toContain(substr(CodeGenerator::normalise($issued->code), 0, 8))
        ->and($row->code_hash)->not->toBe(hash('sha256', CodeGenerator::normalise($issued->code)))
        ->and($row->code_cipher)->toStartWith(Crypt::PREFIX)
        ->and($row->code_last4)->toBe(substr(CodeGenerator::normalise($issued->code), -4))
        ->and($this->codes->findUsable($issued->code, CodeType::GIFT_CARD, 'live')?->id)->toBe($issued->id)
        // Typed by hand: lower case, spaces instead of dashes.
        ->and($this->codes->findUsable(strtolower(str_replace('-', ' ', $issued->code)), CodeType::GIFT_CARD, 'live')?->id)->toBe($issued->id)
        ->and($this->codes->findUsable('AAAA-BBBB-CCCC-DDDD', CodeType::GIFT_CARD, 'live'))->toBeNull()
        ->and($this->codes->findUsable('', CodeType::GIFT_CARD, 'live'))->toBeNull()
        ->and($this->codes->findUsable($issued->code, CodeType::PROMO, 'live'))->toBeNull()
        ->and($this->codes->reveal($row))->toBe($issued->code);
});

it('cannot open an encrypted code copied onto another row', function () {
    $a = $this->codes->create(CodeType::GIFT_CARD, 'shop', 'live', null);
    $b = $this->codes->create(CodeType::GIFT_CARD, 'shop', 'live', null);
    $rowA = DB::table('avoucher_codes')->where('id', $a->id)->first();
    $rowB = DB::table('avoucher_codes')->where('id', $b->id)->first();
    $rowB->code_cipher = $rowA->code_cipher;

    expect(fn () => $this->codes->reveal($rowB))->toThrow(Elcreator\aFina\Security\CryptException::class);
});

it('does not find a voided or expired code', function () {
    $void = $this->codes->create(CodeType::GIFT_CARD, 'shop', 'live', null);
    $expired = $this->codes->create(CodeType::GIFT_CARD, 'shop', 'live', Carbon\Carbon::now()->subDay());

    expect($this->codes->void($void->id, 'manager-1', 'refunded'))->toBeTrue()
        ->and($this->codes->void($void->id, 'manager-1', 'again'))->toBeFalse()
        ->and($this->codes->findUsable($void->code, CodeType::GIFT_CARD, 'live'))->toBeNull()
        ->and($this->codes->findUsable($expired->code, CodeType::GIFT_CARD, 'live'))->toBeNull()
        ->and(array_column($this->app->make(Journal::class)->forCode($void->id), 'action'))->toBe(['issued', 'voided']);
});

it('records the issuer of every code for a future marketplace', function () {
    $code = $this->codes->create(CodeType::GIFT_CARD, 'seller-42', 'live', null);

    expect(DB::table('avoucher_codes')->where('id', $code->id)->value('issuer'))->toBe('seller-42')
        ->and(DB::table('avoucher_codes')->where('id', $code->id)->value('type'))->toBe('gift_card')
        ->and(fn () => $this->codes->create('coupon', 'shop', 'live', null))->toThrow(InvalidArgumentException::class);
});

it('keeps a generated master key encrypted and stable', function () {
    $store = new KeyStore($this->app->make(Crypt::class));
    $first = $store->master();

    expect(strlen($first))->toBe(32)
        ->and($store->master())->toBe($first)
        ->and(DB::table('avoucher_keys')->count())->toBe(1)
        ->and(DB::table('avoucher_keys')->value('value'))->toStartWith(Crypt::PREFIX)
        ->and(avoucherDatabaseDump())->not->toContain(base64_encode($first));
});

it('derives different keys per purpose and uses a configured key when set', function () {
    $key = base64_encode(str_repeat("\x07", 32));
    $keys = Keys::fromEncoded($key);

    expect($keys->lookup())->not->toBe($keys->links())
        ->and($keys->links())->not->toBe($keys->recipients())
        ->and(Keys::fromEncoded(bin2hex(str_repeat("\x07", 32)))->lookup())->toBe($keys->lookup())
        ->and(fn () => Keys::fromEncoded('short'))->toThrow(InvalidArgumentException::class);

    $app = avoucherBoot(['key' => $key]);
    $app->make(CodeRepository::class)->create(CodeType::GIFT_CARD, 'shop', 'live', null);

    expect(DB::table('avoucher_keys')->count())->toBe(0);
});

it('hashes under the package key, so another key finds nothing', function () {
    $issued = $this->codes->create(CodeType::GIFT_CARD, 'shop', 'live', null);
    $other = new CodeVault(Keys::fromRaw(random_bytes(32)), $this->app->make(Crypt::class));

    expect($other->hash($issued->code))->not->toBe(DB::table('avoucher_codes')->value('code_hash'));
});

it('shows managers only the last 4 characters', function () {
    avoucherShop($this->app, avoucherOrder([avoucherLine('GIFT-25', '2')]));
    avoucherDeliver($this->app, avoucherCapture());
    $clear = array_column($this->app->make(Elcreator\aVoucher\Storefront\Storefront::class)->thankYou(['orderNumber' => '1001'])['cards'], 'code');

    $rows = $this->app->make(ManagerActions::class)->list('scommerce', '1001');
    $text = json_encode($rows);

    expect($rows)->toHaveCount(2)
        ->and($rows[0]['code'])->toBe(CodeVault::mask(substr(CodeGenerator::normalise($clear[0]), -4)))
        ->and($rows[0]['code'])->toMatch('/^\*{4}-[2-9A-HJ-NP-Z]{4}$/')
        ->and($rows[0])->toHaveKeys(['uuid', 'last4', 'amount_text', 'status', 'environment', 'mailed'])
        ->and($rows[0]['amount_text'])->toBe('25.00 EUR');

    foreach ($clear as $code) {
        expect(CodeGenerator::normalise($text))->not->toContain(substr(CodeGenerator::normalise($code), 0, 8));
    }

    $journal = json_encode(DB::table('avoucher_journal')->get());
    foreach ($clear as $code) {
        expect(CodeGenerator::normalise((string) $journal))->not->toContain(substr(CodeGenerator::normalise($code), 0, 8))
            ->and($journal)->not->toContain('buyer@example.test');
    }
});
