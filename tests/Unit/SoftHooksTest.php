<?php

use Elcreator\aFina\Privacy\SharedSubject;
use Elcreator\aVoucher\aVoucherServiceProvider;
use Elcreator\aVoucher\Delivery\GuestLinks;
use Elcreator\aVoucher\Hooks\CodeRejected;
use Elcreator\aVoucher\Hooks\EdgeBypass;
use Elcreator\aVoucher\Privacy\Recipient;
use Elcreator\aVoucher\Privacy\RecipientData;
use Elcreator\aVoucher\Privacy\SubjectListener;
use Elcreator\aVoucher\Promo\PromoRedeemer;
use Elcreator\aVoucher\Promo\PromoRepository;
use Elcreator\aVoucher\Storefront\GuestLinkController;
use Elcreator\aVoucher\Storefront\Storefront;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Routing\CallableDispatcher;
use Illuminate\Routing\Contracts\CallableDispatcher as CallableDispatcherContract;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;

beforeEach(function () {
    $this->app = avoucherBoot();
    $this->app->instance('events', new Dispatcher($this->app));
    (new aVoucherServiceProvider($this->app))->boot();
    $this->rejected = [];
    $this->app->make('events')->listen(CodeRejected::EVENT, function (array $payload) {
        $this->rejected[] = $payload;
    });
});

/** Logs nothing anywhere; keeps what it was given. */
final class AvoucherLogSpy extends AbstractLogger
{
    /** @var list<array{level: mixed, message: string, context: array}> */
    public array $records = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
    }
}

/** A gift card with recipient data for this email; returns its code id. */
function avoucherRecipientCard(string $email = 'ann@example.test'): int
{
    $card = avoucherCard();
    app(RecipientData::class)->store($card['id'], new Recipient('Ann', $email, 'Enjoy'));

    return $card['id'];
}

function avoucherSharing(bool $on): void
{
    app('config')->set(SharedSubject::SETTING, $on);
}

// 1. aCloudflare.CollectBypass

it('answers aCloudflare.CollectBypass with everything under avoucher/, cache bypassed and the WAF kept on', function () {
    $answers = $this->app->make('events')->dispatch('aCloudflare.CollectBypass', [[]]);

    expect($answers)->toContain(['paths' => ['/avoucher/*'], 'cookies' => [], 'query_params' => [], 'waf_skip' => false])
        ->and((new EdgeBypass('/shop/'))())->toBe(['paths' => ['/shop/avoucher/*'], 'cookies' => [], 'query_params' => [], 'waf_skip' => false])
        ->and((new EdgeBypass(''))()['paths'])->toBe(['/avoucher/*']);
});

it('registers its soft listeners once per container and not at all without an event dispatcher', function () {
    (new aVoucherServiceProvider($this->app))->boot();

    $bare = avoucherBoot();
    (new aVoucherServiceProvider($bare))->boot();

    expect($this->app->make('events')->getListeners('aCloudflare.CollectBypass'))->toHaveCount(1)
        ->and($this->app->make('events')->getListeners('evo.SubjectData'))->toHaveCount(1)
        ->and($bare->bound('events'))->toBeFalse()
        ->and($bare->bound(EdgeBypass::class))->toBeFalse();
});

// 2. aVoucher.CodeRejected

it('fires CodeRejected for refused gift card entries without the code or any part of it', function () {
    $card = avoucherCard(5000, 'live', 'USD');
    $empty = avoucherCard(1000);
    DB::table('avoucher_gift_cards')->where('code_id', $empty['id'])->update(['balance_minor' => 0]);
    Carbon\Carbon::setTestNow('2026-12-07 10:00:00');

    avoucherRedeemer()->apply('ZZZZ-ZZZZ-ZZZZ-ZZZZ');
    avoucherRedeemer()->apply($card['code'], 'EUR');
    avoucherRedeemer()->apply($empty['code']);
    Carbon\Carbon::setTestNow();

    $last4 = DB::table('avoucher_codes')->whereIn('id', [$card['id'], $empty['id']])->pluck('code_last4')->all();
    $json = json_encode($this->rejected);

    expect($this->rejected)->toBe([
        ['kind' => 'giftcard', 'reason' => 'unknown', 'ip' => '203.0.113.10', 'at' => '2026-12-07T10:00:00.000Z'],
        ['kind' => 'giftcard', 'reason' => 'currency', 'ip' => '203.0.113.10', 'at' => '2026-12-07T10:00:00.000Z'],
        ['kind' => 'giftcard', 'reason' => 'no_balance', 'ip' => '203.0.113.10', 'at' => '2026-12-07T10:00:00.000Z'],
    ]);

    foreach ([$card['code'], $empty['code'], 'ZZZZ', ...$last4] as $secret) {
        expect($json)->not->toContain($secret);
    }
});

it('tells a rate-limited and a sessionless gift card entry apart from an unknown code, and stays silent on success', function () {
    $card = avoucherCard();

    avoucherRedeemer()->apply($card['code']);
    AvoucherVisitor::as('', '198.51.100.7');
    avoucherRedeemer()->apply($card['code']);
    AvoucherVisitor::as('sess-b', '198.51.100.8');

    for ($i = 0; $i < 6; $i++) {
        avoucherRedeemer()->apply('ZZZZ-ZZZZ-ZZZZ-ZZZ' . $i);
    }

    expect(array_column($this->rejected, 'reason'))->toBe(['no_session', 'unknown', 'unknown', 'unknown', 'unknown', 'unknown', 'rate_limited'])
        ->and($this->rejected[0]['ip'])->toBe('198.51.100.7')
        ->and($this->rejected[6]['ip'])->toBe('198.51.100.8');
});

it('fires CodeRejected for refused promo codes with a reason, never the code', function () {
    $promos = app(PromoRepository::class);
    $promotion = $promos->create(['name' => 'Summer', 'type' => 'percent', 'percent_bp' => 1000, 'min_subtotal_minor' => 10000, 'currency' => 'EUR'], 'test');
    $promos->addChosenCode((int) $promotion->id, 'SUMMER10', 'test');
    $ended = $promos->create(['name' => 'Spring', 'type' => 'percent', 'percent_bp' => 1000], 'test');
    $promos->addChosenCode((int) $ended->id, 'SPRING10', 'test');
    $promos->disable((int) $ended->id, 'test');
    $redeemer = app(PromoRedeemer::class);

    $redeemer->apply('NOPE-NOPE-1234');
    $redeemer->apply('SPRING10');
    $redeemer->apply('SUMMER10', new Elcreator\aVoucher\Promo\Basket('EUR', [new Elcreator\aVoucher\Promo\BasketLine('1:0', ['SHIRT'], 2000)]));
    $ok = $redeemer->apply('SUMMER10');

    $json = json_encode($this->rejected);

    expect($ok->ok())->toBeTrue()
        ->and(array_column($this->rejected, 'kind'))->toBe(['promo', 'promo', 'promo'])
        ->and(array_column($this->rejected, 'reason'))->toBe(['unknown', 'unavailable', 'min_subtotal'])
        ->and(array_keys($this->rejected[0]))->toBe(['kind', 'reason', 'ip', 'at'])
        ->and($json)->not->toContain('SUMMER')->not->toContain('SPRING')->not->toContain('NOPE')->not->toContain('ER10');
});

it('answers the customer the same when a CodeRejected listener throws', function () {
    $this->app->make('events')->listen(CodeRejected::EVENT, static function (): void {
        throw new RuntimeException('listener down');
    });
    $after = [];
    $this->app->make('events')->listen(CodeRejected::EVENT, static function (array $payload) use (&$after): void {
        $after[] = $payload;
    });

    $result = avoucherRedeemer()->apply('ZZZZ-ZZZZ-ZZZZ-ZZZZ');

    expect($result->error)->toBe('GIFTCARD_INVALID')
        ->and($this->rejected)->toHaveCount(1)
        ->and($after)->toHaveCount(1);
});

// 3. evo.SubjectData

it('answers evo.SubjectData find for the recipient email through the aFina kernel, switch on or off', function () {
    avoucherRecipientCard();
    avoucherRecipientCard();
    avoucherRecipientCard('bob@example.test');
    $subject = SharedSubject::subject('ANN@example.test', null, []);

    avoucherSharing(false);
    $off = (new SharedSubject())->ask('find', $subject, false);
    avoucherSharing(true);
    $on = (new SharedSubject())->ask('find', $subject, false);
    $nobody = (new SharedSubject())->ask('find', SharedSubject::subject('nobody@example.test', '42', ['cus_1']), false);
    $noEmail = (new SharedSubject())->ask('find', SharedSubject::subject(null, '42', []), false);

    expect($off)->toBe([['package' => 'aVoucher', 'locations' => ['avoucher_recipients'], 'found' => 2]])
        ->and($on)->toBe($off)
        ->and($nobody)->toBe([])
        ->and($noEmail)->toBe([]);
});

it('exports the recipient data through evo.SubjectData only while the kernel switch is on, without any part of the code', function () {
    $id = avoucherRecipientCard();
    $code = DB::table('avoucher_codes')->where('id', $id)->first();
    $subject = SharedSubject::subject('ann@example.test', null, []);
    $direct = fn () => $this->app->make('events')->dispatch('evo.SubjectData', [['action' => 'export', 'subject' => $subject, 'dry_run' => false]]);

    avoucherSharing(false);
    $kernelOff = (new SharedSubject())->ask('export', $subject, false);
    $directOff = $direct();
    avoucherSharing(true);
    $on = (new SharedSubject())->ask('export', $subject, false);

    expect($kernelOff)->toBe([])
        ->and(array_filter($directOff))->toBe([])
        ->and($on)->toHaveCount(1)
        ->and($on[0]['package'])->toBe('aVoucher')
        ->and($on[0]['found'])->toBe(1)
        ->and($on[0]['exported'])->toHaveCount(1)
        ->and($on[0]['exported'][0])->toBe(['name' => 'Ann', 'email' => 'ann@example.test', 'message' => 'Enjoy'])
        ->and(json_encode($on))->not->toContain((string) $code->code_last4)
        // The package's own export still names the card by its last 4.
        ->and(app(RecipientData::class)->export('ann@example.test')[0]['code_last4'])->toBe((string) $code->code_last4);
});

it('erases through evo.SubjectData only with the switch on, a forced run, an actor and a reason', function () {
    $id = avoucherRecipientCard();
    avoucherRecipientCard('bob@example.test');
    $subject = SharedSubject::subject('ann@example.test', null, []);
    $direct = fn (array $extra) => array_values(array_filter($this->app->make('events')->dispatch('evo.SubjectData', [['action' => 'erase', 'subject' => $subject] + $extra])));

    avoucherSharing(false);
    $offDirect = $direct(['dry_run' => false, 'actor' => 'dpo', 'reason' => 'subject request']);
    avoucherSharing(true);
    $dry = (new SharedSubject())->ask('erase', $subject, true);
    $noDryRunFlag = $direct(['actor' => 'dpo', 'reason' => 'subject request']);
    $noActor = (new SharedSubject())->ask('erase', $subject, false, ['reason' => 'subject request']);
    $countBefore = DB::table('avoucher_recipients')->count();
    $forced = (new SharedSubject())->ask('erase', $subject, false, ['actor' => 'dpo', 'reason' => 'subject request', 'erasure_id' => 'er-77']);
    $journal = json_decode((string) DB::table('avoucher_journal')->where('code_id', $id)->where('action', 'recipient_erased')->value('data'), true);

    expect($offDirect)->toBe([])
        ->and($dry)->toBe([['package' => 'aVoucher', 'locations' => ['avoucher_recipients'], 'found' => 1]])
        ->and($noDryRunFlag)->toBe([['package' => 'aVoucher', 'locations' => ['avoucher_recipients'], 'found' => 1]])
        ->and($noActor[0])->toMatchArray(['error' => 'listener_failed', 'exception' => InvalidArgumentException::class])
        ->and($countBefore)->toBe(2)
        ->and($forced)->toBe([['package' => 'aVoucher', 'locations' => ['avoucher_recipients'], 'found' => 1, 'erased' => 1]])
        ->and(DB::table('avoucher_recipients')->count())->toBe(1)
        ->and(app(RecipientData::class)->count('bob@example.test'))->toBe(1)
        ->and($journal)->toBe(['reason' => 'subject request', 'erasure_id' => 'er-77'])
        // The card itself stays valid.
        ->and(avoucherCardRow($id)->balance_minor)->toBe(5000);
});

it('ignores evo.SubjectData payloads it cannot read', function () {
    $listener = new SubjectListener(static fn () => throw new LogicException('must not be resolved'));
    avoucherSharing(true);

    expect($listener(null))->toBeNull()
        ->and($listener(['action' => 'find']))->toBeNull()
        ->and($listener(['action' => 'delete', 'subject' => ['email' => 'ann@example.test']]))->toBeNull()
        ->and($listener(['action' => 'find', 'subject' => ['email' => 'not an email']]))->toBeNull()
        ->and($listener(['action' => 'find', 'subject' => ['email' => ['ann@example.test']]]))->toBeNull();
});

// 4. The guest link token stays out of logs and traces

it('keeps the guest link token out of logs and exception traces', function () {
    $logs = new AvoucherLogSpy();
    $this->app->instance(LoggerInterface::class, $logs);
    avoucherShop($this->app, avoucherOrder([avoucherLine('GIFT-25')]));
    avoucherDeliver($this->app, avoucherCapture('1001'));
    preg_match('~/avoucher/codes/([A-Za-z0-9_.-]+)"~', end(avoucherMailer($this->app)->sent)['html'], $m);
    $token = $m[1];
    $controller = $this->app->make(GuestLinkController::class);

    $ok = $controller($token);
    $controller(substr($token, 0, -2) . 'xx');
    Schema::drop('avoucher_gift_cards');
    $failure = avoucherCaught(fn () => $controller($token));

    $args = [];

    foreach ($failure->getTrace() as $frame) {
        foreach ($frame['args'] ?? [] as $arg) {
            $args[] = is_string($arg) ? $arg : get_debug_type($arg);
        }
    }

    expect($ok->getStatusCode())->toBe(200)
        ->and($token)->not->toBe('')
        ->and(json_encode($logs->records))->not->toContain($token)
        ->and((string) $failure)->not->toContain($token)
        ->and($args)->not->toContain($token);

    // With zend.exception_ignore_args on (the production default) traces carry no arguments at all.
    if (!ini_get('zend.exception_ignore_args')) {
        expect($args)->toContain(SensitiveParameterValue::class);
    }

    foreach ([[GuestLinkController::class, '__invoke', 0], [Storefront::class, 'guest', 0], [GuestLinks::class, 'verify', 0], [GuestLinks::class, 'url', 1]] as [$class, $method, $position]) {
        expect((new ReflectionMethod($class, $method))->getParameters()[$position]->getAttributes(SensitiveParameter::class))->toHaveCount(1);
    }

    expect(file_get_contents(avoucherPath('routes/web.php')))->toContain('static fn (#[\SensitiveParameter] string $token)');
});

it('keeps the guest link token out of every frame argument when the router dispatches the link', function () {
    $ignoreArgs = ini_set('zend.exception_ignore_args', '0');
    $router = new Router($this->app->make('events'), $this->app);
    $this->app->instance('router', $router);
    $this->app->singleton(CallableDispatcherContract::class, static fn ($app) => new CallableDispatcher($app));
    (new aVoucherServiceProvider($this->app))->boot();
    avoucherShop($this->app, avoucherOrder([avoucherLine('GIFT-25')]));
    avoucherDeliver($this->app, avoucherCapture('1001'));
    preg_match('~/avoucher/codes/([A-Za-z0-9_.-]+)"~', end(avoucherMailer($this->app)->sent)['html'], $m);
    $token = $m[1];

    try {
        $ok = $router->dispatch(Request::create('/avoucher/codes/' . $token));
        Schema::drop('avoucher_gift_cards');
        $failure = avoucherCaught(fn () => $router->dispatch(Request::create('/avoucher/codes/' . $token)));
    } finally {
        ini_set('zend.exception_ignore_args', (string) $ignoreArgs);
    }

    // Strings and arrays at any depth; the Route and Request objects hold the URL by nature.
    $scalars = [];
    $collect = static function (mixed $value) use (&$collect, &$scalars): void {
        if (is_array($value)) {
            foreach ($value as $k => $v) {
                $collect($k);
                $collect($v);
            }
        } elseif (is_string($value)) {
            $scalars[] = $value;
        }
    };
    $frames = [];

    foreach ($failure->getTrace() as $frame) {
        $collect($frame['args'] ?? []);
        $frames[] = ($frame['class'] ?? '') . '::' . $frame['function'];
    }

    expect($ok->getStatusCode())->toBe(200)
        ->and($frames)->toContain(CallableDispatcher::class . '::dispatch')
        ->and($scalars)->not->toBe([])
        ->and(implode("
", $scalars))->not->toContain($token)
        ->and($failure->getTraceAsString())->not->toContain($token);
});
