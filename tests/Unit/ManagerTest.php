<?php

use Elcreator\aVoucher\Codes\CodeType;
use Elcreator\aVoucher\Codes\CodeRepository;
use Elcreator\aVoucher\GiftCards\GiftCardVoids;
use Elcreator\aVoucher\Manager\ManagerActions;
use Elcreator\aVoucher\Privacy\RecipientData;
use Elcreator\aVoucher\Storefront\Storefront;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->app = avoucherBoot();
});

it('resends the same codes on a manager request and issues nothing new', function () {
    avoucherShop($this->app, avoucherOrder([avoucherLine('GIFT-25', '2')]));
    avoucherDeliver($this->app, avoucherCapture());
    $codes = array_column($this->app->make(Storefront::class)->thankYou(['orderNumber' => '1001'])['cards'], 'code');

    $sent = $this->app->make(ManagerActions::class)->resend('scommerce', '1001', 'manager-3');
    $mails = avoucherMailer($this->app)->sent;

    expect($sent)->toBe(2)
        ->and($mails)->toHaveCount(2)
        ->and($mails[1]['html'])->toContain($codes[0])->toContain($codes[1])
        ->and(DB::table('avoucher_codes')->count())->toBe(2)
        ->and(DB::table('avoucher_journal')->where('action', 'resent')->pluck('actor')->unique()->all())->toBe(['manager-3'])
        ->and($this->app->make(ManagerActions::class)->resend('scommerce', '404', 'manager-3'))->toBe(0);
});

it('does not resend voided cards', function () {
    avoucherShop($this->app, avoucherOrder([avoucherLine('GIFT-25', '2')]));
    avoucherDeliver($this->app, avoucherCapture());
    $this->app->make(CodeRepository::class)->void((int) DB::table('avoucher_codes')->min('id'), 'manager-3', 'lost');

    expect($this->app->make(ManagerActions::class)->resend('scommerce', '1001', 'manager-3'))->toBe(1);
});

it('voids only unused cards of a refunded order (refund extension point)', function () {
    avoucherShop($this->app, avoucherOrder([avoucherLine('GIFT-25', '2')]));
    avoucherDeliver($this->app, avoucherCapture());
    // One card partly spent (what redemption will do later).
    DB::table('avoucher_gift_cards')->where('unit_index', 2)->update(['balance_minor' => 1000]);

    $result = $this->app->make(GiftCardVoids::class)->voidUnused('scommerce', '1001', 'live', 'refund-subscriber', 'order refunded');

    expect($result)->toBe(['voided' => 1, 'kept' => 1])
        ->and(DB::table('avoucher_gift_cards as g')->join('avoucher_codes as c', 'c.id', '=', 'g.code_id')
            ->orderBy('g.unit_index')->pluck('c.status')->all())->toBe(['void', 'active']);
});

it('exports and erases recipient data on request, keeping the card valid', function () {
    avoucherShop($this->app, avoucherOrder([avoucherLine('GIFT-25')], '1001', 'live', [
        'email' => 'buyer@example.test', 'gift_recipient_name' => 'Ann', 'gift_recipient_email' => 'ann@example.test', 'gift_message' => 'Enjoy',
    ]));
    avoucherDeliver($this->app, avoucherCapture());
    $data = $this->app->make(RecipientData::class);
    $code = $this->app->make(Storefront::class)->thankYou(['orderNumber' => '1001'])['cards'][0]['code'];

    $export = $data->export('ANN@example.test');

    expect($export)->toHaveCount(1)
        ->and($export[0])->toMatchArray(['name' => 'Ann', 'email' => 'ann@example.test', 'message' => 'Enjoy'])
        ->and($export[0]['code_last4'])->toHaveLength(4)
        ->and(fn () => $data->erase('ann@example.test', '', ''))->toThrow(InvalidArgumentException::class)
        ->and($data->erase('ann@example.test', 'dpo', 'subject request'))->toBe(1)
        ->and($data->export('ann@example.test'))->toBe([])
        ->and(DB::table('avoucher_recipients')->count())->toBe(0)
        ->and($this->app->make(CodeRepository::class)->findUsable($code, CodeType::GIFT_CARD, 'live'))->not->toBeNull()
        ->and(DB::table('avoucher_journal')->where('action', 'recipient_erased')->value('actor'))->toBe('dpo');

    // After erasure a resend goes to the buyer.
    $this->app->make(ManagerActions::class)->resend('scommerce', '1001', 'manager-3');

    expect(end(avoucherMailer($this->app)->sent)['to'])->toBe('buyer@example.test');
});

it('stores no buyer email and only encrypted recipient data', function () {
    avoucherShop($this->app, avoucherOrder([avoucherLine('GIFT-25')], '1001', 'live', [
        'email' => 'buyer@example.test', 'gift_recipient_name' => 'Ann Example', 'gift_recipient_email' => 'ann@example.test',
    ]));
    avoucherDeliver($this->app, avoucherCapture());

    $dump = avoucherDatabaseDump();

    expect($dump)->not->toContain('buyer@example.test')
        ->and($dump)->not->toContain('ann@example.test')
        ->and($dump)->not->toContain('Ann Example')
        ->and(DB::table('avoucher_recipients')->value('email_index'))->not->toBe(hash('sha256', 'ann@example.test'));
});

it('lists and resends from the console with the last 4 characters only', function () {
    avoucherShop($this->app, avoucherOrder([avoucherLine('GIFT-25')]));
    avoucherDeliver($this->app, avoucherCapture());
    $code = $this->app->make(Storefront::class)->thankYou(['orderNumber' => '1001'])['cards'][0]['code'];
    $command = new Elcreator\aVoucher\Console\GiftCardsCommand();
    $command->setLaravel($this->app);
    $tester = new Symfony\Component\Console\Tester\CommandTester($command);

    $status = $tester->execute(['order' => '1001', '--resend' => true, '--actor' => 'manager-3']);
    $output = $tester->getDisplay();

    expect($status)->toBe(0)
        ->and($output)->toContain('****-' . substr(str_replace('-', '', $code), -4))->toContain('25.00 EUR')->toContain('Emailed 1 card(s).')
        ->and($output)->not->toContain($code)
        ->and($tester->execute(['order' => '404']))->toBe(1);
});
