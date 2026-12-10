<?php

use Carbon\Carbon;
use Elcreator\aVoucher\Codes\CodeRepository;
use Elcreator\aVoucher\Codes\Journal;
use Elcreator\aVoucher\Redemption\GiftCardBalance;
use Elcreator\aVoucher\Redemption\GiftCardRedeemer;
use Elcreator\aVoucher\Redemption\GiftCardRefunds;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->app = avoucherBoot();
    $this->balance = app(GiftCardBalance::class);
});

afterEach(function () {
    Carbon::setTestNow();
});

/** Runs `$competitor` once, right after the first query of `$table` that matches `$sql` has run. */
function avoucherInterleave(string $sql, Closure $competitor): void
{
    $fired = false;
    DB::connection()->listen(function ($query) use (&$fired, $sql, $competitor) {
        if (!$fired && str_contains($query->sql, $sql)) {
            $fired = true;
            $competitor();
        }
    });
}

it('holds the whole available balance for the session and keeps only the hold id in it', function () {
    $card = avoucherCard(5000);

    $result = avoucherRedeemer()->apply(strtolower(str_replace('-', ' ', $card['code'])));

    expect($result->ok())->toBeTrue()
        ->and($result->hold->heldMinor)->toBe(5000)
        ->and($result->hold->last4)->toBe(substr(str_replace('-', '', $card['code']), -4))
        ->and($result->messageKey())->toBe('aVoucher::global.giftcard_applied')
        ->and($_SESSION['aVoucher']['giftcards'])->toBe([$result->hold->uuid])
        ->and(json_encode($_SESSION))->not->toContain(substr($card['code'], 0, 9))
        ->and(avoucherCardRow($card['id'])->held_minor)->toBe(5000)
        ->and(avoucherCardRow($card['id'])->balance_minor)->toBe(5000)
        ->and(array_column(app(Journal::class)->forCode($card['id']), 'action'))->toBe(['issued', 'reserved']);
});

it('returns the same hold when the session enters the same code again', function () {
    $card = avoucherCard();

    $first = avoucherRedeemer()->apply($card['code']);
    $again = avoucherRedeemer()->apply($card['code']);

    expect($again->hold->uuid)->toBe($first->hold->uuid)
        ->and(DB::table('avoucher_redemptions')->count())->toBe(1)
        ->and(avoucherCardRow($card['id'])->held_minor)->toBe(5000);
});

it('answers an unknown, voided, expired and rate-limited code alike, and blocks a valid code after 5 misses in a session', function () {
    $card = avoucherCard();
    $voided = avoucherCard();
    app(CodeRepository::class)->void($voided['id'], 'manager', 'test');
    $expired = avoucherCard(5000, 'live', 'EUR', Carbon::now()->subDay());

    $answers = [];

    foreach (['ZZZZ-ZZZZ-ZZZZ-ZZZZ', $voided['code'], $expired['code'], '', 'nope'] as $wrong) {
        $answers[] = avoucherRedeemer()->apply($wrong)->error;
    }

    // Six entries, five misses (the empty code counts too): the session is limited, a valid code included.
    $limited = avoucherRedeemer()->apply($card['code']);

    expect(array_unique($answers))->toBe([GiftCardRedeemer::INVALID])
        ->and($limited->ok())->toBeFalse()
        ->and($limited->error)->toBe(GiftCardRedeemer::INVALID)
        ->and($limited->messageKey())->toBe('aVoucher::global.giftcard_invalid')
        ->and(avoucherCardRow($card['id'])->held_minor)->toBe(0);

    // Another session on another address is not affected.
    AvoucherVisitor::as('sess-b', '198.51.100.7');
    expect(avoucherRedeemer()->apply($card['code'])->ok())->toBeTrue();
});

it('limits an address across sessions, since a guesser can drop its cookie', function () {
    $card = avoucherCard();

    for ($i = 0; $i < 20; $i++) {
        AvoucherVisitor::as('guess-' . $i, '192.0.2.66');
        avoucherRedeemer()->apply('ZZZZ-ZZZZ-ZZZZ-' . str_pad((string) $i, 4, '2'));
    }

    AvoucherVisitor::as('guess-fresh', '192.0.2.66');
    $blocked = avoucherRedeemer()->apply($card['code']);
    AvoucherVisitor::as('elsewhere', '192.0.2.67');
    $other = avoucherRedeemer()->apply($card['code']);

    expect($blocked->error)->toBe(GiftCardRedeemer::INVALID)
        ->and($other->ok())->toBeTrue()
        // Only keyed hashes are stored: no address, no session id, no code.
        ->and(avoucherDatabaseDump())->not->toContain('192.0.2.66')->not->toContain('guess-')->not->toContain('ZZZZ');
});

it('frees the limit when the window has passed', function () {
    $card = avoucherCard();

    for ($i = 0; $i < 5; $i++) {
        avoucherRedeemer()->apply('ZZZZ-ZZZZ-ZZZZ-ZZZ' . ($i + 2));
    }

    expect(avoucherRedeemer()->apply($card['code'])->ok())->toBeFalse();

    Carbon::setTestNow(Carbon::now()->addMinutes(16));

    expect(avoucherRedeemer()->apply($card['code'])->ok())->toBeTrue();
});

it('refuses a card held by another checkout, and offers it again once released', function () {
    $card = avoucherCard();
    $first = avoucherRedeemer()->apply($card['code']);

    AvoucherVisitor::as('sess-b', '198.51.100.7');
    $second = avoucherRedeemer()->apply($card['code']);
    // A foreign session cannot release the hold.
    $foreign = avoucherRedeemer()->remove($first->hold->uuid);

    AvoucherVisitor::as('sess-a');
    $removed = avoucherRedeemer()->remove($first->hold->uuid);

    AvoucherVisitor::as('sess-b', '198.51.100.7');
    $retry = avoucherRedeemer()->apply($card['code']);

    expect($second->error)->toBe(GiftCardRedeemer::NO_BALANCE)
        ->and($foreign)->toBeFalse()
        ->and($removed)->toBeTrue()
        ->and($retry->ok())->toBeTrue()
        ->and(avoucherCardRow($card['id'])->held_minor)->toBe(5000)
        ->and(DB::table('avoucher_redemptions')->orderBy('id')->pluck('status')->all())->toBe(['released', 'held']);
});

it('refuses a card in another currency than the cart, and more cards than allowed', function () {
    $usd = avoucherCard(5000, 'live', 'USD');

    expect(avoucherRedeemer()->apply($usd['code'], 'EUR')->error)->toBe(GiftCardRedeemer::CURRENCY);

    foreach ([avoucherCard(), avoucherCard(), avoucherCard()] as $card) {
        expect(avoucherRedeemer()->apply($card['code'], 'EUR')->ok())->toBeTrue();
    }

    expect(avoucherRedeemer()->apply(avoucherCard()['code'], 'EUR')->error)->toBe(GiftCardRedeemer::TOO_MANY);
});

it('expires an abandoned hold and frees the money', function () {
    $card = avoucherCard();
    $hold = avoucherRedeemer()->apply($card['code'])->hold;

    Carbon::setTestNow(Carbon::now()->addMinutes(31));

    expect(avoucherRedeemer()->holds())->toBe([])
        ->and($_SESSION['aVoucher']['giftcards'])->toBe([])
        ->and(DB::table('avoucher_redemptions')->where('uuid', $hold->uuid)->value('status'))->toBe('expired')
        ->and(avoucherCardRow($card['id'])->held_minor)->toBe(0)
        ->and($this->balance->capture($hold->uuid, 1000, null, 'scommerce', '1', 'final'))->toBeNull()
        ->and(array_column(app(Journal::class)->forCode($card['id']), 'action'))->toBe(['issued', 'reserved', 'expired']);
});

it('expires holds of all cards in the release command', function () {
    $a = avoucherCard();
    $b = avoucherCard();
    avoucherRedeemer()->apply($a['code']);
    AvoucherVisitor::as('sess-b', '198.51.100.7');
    avoucherRedeemer()->apply($b['code']);

    Carbon::setTestNow(Carbon::now()->addHour());
    $command = new Elcreator\aVoucher\Console\ReleaseHoldsCommand();
    $command->setLaravel($this->app);
    $output = new Symfony\Component\Console\Output\BufferedOutput();
    $command->run(new Symfony\Component\Console\Input\ArrayInput([]), $output);

    expect($output->fetch())->toContain('expired 2 hold(s)')
        ->and(DB::table('avoucher_gift_cards')->sum('held_minor'))->toEqual(0);
});

it('captures what is due and releases the rest of the hold', function () {
    $card = avoucherCard(5000);
    $hold = avoucherRedeemer()->apply($card['code'])->hold;

    $capture = $this->balance->capture($hold->uuid, 3000, avoucherRedeemer()->sessionHash(), 'scommerce', '41', 'final');

    $row = DB::table('avoucher_redemptions')->where('uuid', $hold->uuid)->first();
    expect($capture->amountMinor)->toBe(3000)
        ->and($capture->balanceMinor)->toBe(2000)
        ->and(avoucherCardRow($card['id'])->balance_minor)->toBe(2000)
        ->and(avoucherCardRow($card['id'])->held_minor)->toBe(0)
        ->and($row->status)->toBe('captured')
        ->and($row->amount_minor)->toBe(3000)
        ->and($row->order_local_id)->toBe('41')
        ->and(app(Journal::class)->forCode($card['id'])[2]['data'])->toMatchArray(['redemption' => $hold->uuid, 'amount_minor' => 3000, 'balance_minor' => 2000]);
});

it('never lets two checkouts hold more than the balance (interleaved)', function () {
    $card = avoucherCard(5000);
    $competitor = null;

    // Checkout A has read the card (5000 available) when checkout B holds the whole balance.
    avoucherInterleave('from "avoucher_gift_cards"', function () use ($card, &$competitor) {
        $row = DB::table('avoucher_codes')->where('id', $card['id'])->first();
        $competitor = app(GiftCardBalance::class)->hold($row, 'session-b', 30);
    });

    $code = DB::table('avoucher_codes')->where('id', $card['id'])->first();
    $mine = $this->balance->hold($code, 'session-a', 30);

    expect($competitor?->heldMinor)->toBe(5000)
        ->and($mine)->toBeNull()
        ->and(avoucherCardRow($card['id'])->held_minor)->toBe(5000)
        ->and(DB::table('avoucher_redemptions')->where('status', 'held')->count())->toBe(1);
});

it('captures a hold once when the same checkout is submitted twice (interleaved)', function () {
    $card = avoucherCard(5000);
    $hold = avoucherRedeemer()->apply($card['code'])->hold;
    $competitor = null;

    // Both submissions found the hold still held; the second debits while the first is about to.
    avoucherInterleave('select "r".*', function () use ($hold, &$competitor) {
        $competitor = app(GiftCardBalance::class)->capture($hold->uuid, 4000, null, 'scommerce', '41', 'final');
    });

    $mine = $this->balance->capture($hold->uuid, 4000, null, 'scommerce', '41', 'final');

    expect($competitor?->amountMinor)->toBe(4000)
        ->and($mine)->toBeNull()
        ->and(avoucherCardRow($card['id'])->balance_minor)->toBe(1000)
        ->and(avoucherCardRow($card['id'])->held_minor)->toBe(0);
});

it('rolls a debit back when the balance changed under it, keeping the hold for a retry', function () {
    $card = avoucherCard(5000);
    $hold = avoucherRedeemer()->apply($card['code'])->hold;

    // Another writer (e.g. a manual correction) takes 4500 after the debit read the card row.
    avoucherInterleave('from "avoucher_gift_cards"', function () use ($card) {
        DB::table('avoucher_gift_cards')->where('code_id', $card['id'])->update(['balance_minor' => 500]);
    });

    $capture = $this->balance->capture($hold->uuid, 5000, null, 'scommerce', '41', 'final');

    // On one test connection the competing write shares the rolled-back transaction; what counts
    // is that the stale debit of 5000 never applied (the balance would be -4500).
    expect($capture)->toBeNull()
        ->and(avoucherCardRow($card['id'])->balance_minor)->toBe(5000)
        ->and(avoucherCardRow($card['id'])->held_minor)->toBe(5000)
        ->and(DB::table('avoucher_redemptions')->where('uuid', $hold->uuid)->value('status'))->toBe('held')
        ->and(array_column(app(Journal::class)->forCode($card['id']), 'action'))->not->toContain('redeemed');
});

it('rolls the debit back when the shop ledger refuses the payment', function () {
    $card = avoucherCard(5000);
    $hold = avoucherRedeemer()->apply($card['code'])->hold;

    $e = avoucherCaught(fn () => $this->balance->capture($hold->uuid, 2000, null, 'scommerce', '41', 'final', static fn () => throw new RuntimeException('refused')));
    $retry = $this->balance->capture($hold->uuid, 2000, null, 'scommerce', '41', 'final');

    expect($e->getMessage())->toBe('refused')
        ->and($retry->uuid)->toBe($hold->uuid)
        ->and(avoucherCardRow($card['id'])->balance_minor)->toBe(3000);
});

it('refuses to capture a card voided or a hold of another session mid-checkout', function () {
    $card = avoucherCard();
    $hold = avoucherRedeemer()->apply($card['code'])->hold;

    expect($this->balance->capture($hold->uuid, 1000, 'other-session-hash', 'scommerce', '41', 'final'))->toBeNull();

    app(CodeRepository::class)->void($card['id'], 'manager', 'fraud');

    expect($this->balance->capture($hold->uuid, 1000, null, 'scommerce', '41', 'final'))->toBeNull()
        ->and(DB::table('avoucher_redemptions')->where('uuid', $hold->uuid)->value('status'))->toBe('released')
        ->and(avoucherCardRow($card['id'])->balance_minor)->toBe(5000)
        ->and(avoucherCardRow($card['id'])->held_minor)->toBe(0);
});

it('credits a refund back onto the card, at most what was paid, once per reference', function () {
    $card = avoucherCard(5000);
    $hold = avoucherRedeemer()->apply($card['code'])->hold;
    $this->balance->capture($hold->uuid, 3000, null, 'scommerce', '41', 'final');
    $refunds = app(GiftCardRefunds::class);

    $partial = $refunds->creditBack($hold->uuid, 1000, 'refund-1', 'manager:7', 'damaged item');
    $replay = $refunds->creditBack($hold->uuid, 1000, 'refund-1', 'manager:7', 'damaged item');
    $rest = $refunds->creditBack($hold->uuid, 9999, 'refund-2', 'manager:7');
    $nothing = $refunds->creditBack($hold->uuid, null, 'refund-3', 'manager:7');

    expect($partial->amountMinor)->toBe(1000)
        ->and($replay->uuid)->toBe($partial->uuid)
        ->and($replay->replayed)->toBeTrue()
        ->and($rest->amountMinor)->toBe(2000)
        ->and($nothing)->toBeNull()
        ->and(avoucherCardRow($card['id'])->balance_minor)->toBe(5000)
        ->and(DB::table('avoucher_credits')->count())->toBe(2)
        ->and(DB::table('avoucher_redemptions')->where('uuid', $hold->uuid)->value('refunded_minor'))->toBe(3000)
        ->and(fn () => $refunds->creditBack((string) Illuminate\Support\Str::uuid(), 100, 'refund-1', 'manager:7'))->toThrow(InvalidArgumentException::class);
});

it('credits every card payment of an order back, newest first up to an amount', function () {
    $a = avoucherCard(2000);
    $b = avoucherCard(2000);
    $holdA = avoucherRedeemer()->apply($a['code'])->hold;
    $holdB = avoucherRedeemer()->apply($b['code'])->hold;
    $this->balance->capture($holdA->uuid, 2000, null, 'scommerce', '41', 'final');
    $this->balance->capture($holdB->uuid, 1500, null, 'scommerce', '41', 'final');

    $credits = app(GiftCardRefunds::class)->creditOrder('scommerce', '41', 2500, 'refund-41', 'manager:7');

    expect(array_map(fn ($c) => [$c->redemptionUuid, $c->amountMinor], $credits))->toBe([[$holdB->uuid, 1500], [$holdA->uuid, 1000]])
        ->and(avoucherCardRow($a['id'])->balance_minor)->toBe(1000)
        ->and(avoucherCardRow($b['id'])->balance_minor)->toBe(2000);
});

it('keeps codes out of the journal, the holds and the attempt log', function () {
    $card = avoucherCard();
    $hold = avoucherRedeemer()->apply($card['code'])->hold;
    avoucherRedeemer()->apply('ZZZZ-ZZZZ-ZZZZ-ZZZZ');
    $this->balance->capture($hold->uuid, 1000, null, 'scommerce', '41', 'final');
    app(GiftCardRefunds::class)->creditBack($hold->uuid, null, 'r', 'manager');

    $normalised = str_replace('-', '', $card['code']);
    $dump = avoucherDatabaseDump();

    expect($dump)->not->toContain($card['code'])
        ->and($dump)->not->toContain($normalised)
        ->and($dump)->not->toContain(substr($normalised, 0, 8));
});

it('releases and forgets the session holds when gift cards are switched off', function () {
    $card = avoucherCard(5000);
    avoucherRedeemer()->apply($card['code']);
    expect(avoucherCardRow($card['id'])->held_minor)->toBe(5000);

    $this->app->instance(GiftCardRedeemer::METHOD_ACTIVE, fn (): bool => false);

    expect(avoucherRedeemer()->holds())->toBe([])
        ->and(avoucherCardRow($card['id'])->held_minor)->toBe(0)
        ->and($_SESSION['aVoucher']['giftcards'] ?? [])->toBe([]);
});

it('frees the holds on every switched-off path, not only when listing them', function (string $path) {
    $card = avoucherCard(5000);
    avoucherRedeemer()->apply($card['code']);
    expect(avoucherCardRow($card['id'])->held_minor)->toBe(5000);

    $this->app->instance(GiftCardRedeemer::METHOD_ACTIVE, fn (): bool => false);

    match ($path) {
        'snippet' => expect(app(Elcreator\aVoucher\Storefront\GiftCardSnippet::class)())->toBe(''),
        'apply' => expect(avoucherRedeemer()->apply('ANY-CODE')->ok())->toBeFalse(),
    };

    expect(avoucherCardRow($card['id'])->held_minor)->toBe(0)
        ->and($_SESSION['aVoucher']['giftcards'] ?? [])->toBe([]);
})->with(['snippet', 'apply']);
