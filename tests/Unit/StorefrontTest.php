<?php

use Elcreator\aVoucher\Codes\Keys;
use Elcreator\aVoucher\Delivery\GuestLinks;
use Elcreator\aVoucher\Storefront\CodesSnippet;
use Elcreator\aVoucher\Storefront\GuestLinkController;
use Elcreator\aVoucher\Storefront\Storefront;

beforeEach(function () {
    $this->app = avoucherBoot();
    $this->storefront = $this->app->make(Storefront::class);
});

/** The guest link from the last email. */
function avoucherMailedToken(AvoucherFakeMailer $mailer): string
{
    preg_match('~/avoucher/codes/([A-Za-z0-9_.-]+)"~', end($mailer->sent)['html'], $m);

    return $m[1] ?? '';
}

it('signs guest links and refuses altered, foreign and expired ones', function () {
    $now = 1_800_000_000;
    $links = new GuestLinks(Keys::fromRaw(str_repeat('k', 32)), static function () use (&$now) {
        return $now;
    });
    $token = $links->token('scommerce', '1001', 'live', 3600);
    [$payload, $signature] = explode('.', $token);
    $forged = rtrim(strtr(base64_encode(json_encode(['v' => 1, 's' => 'scommerce', 'o' => '1002', 'e' => 'live', 'x' => $now + 3600])), '+/', '-_'), '=');

    expect($links->verify($token))->toBe(['source' => 'scommerce', 'order' => '1001', 'environment' => 'live', 'expires' => $now + 3600])
        ->and($token)->not->toContain('@')
        ->and($links->verify($forged . '.' . $signature))->toBeNull()
        ->and($links->verify($payload . '.' . strrev($signature)))->toBeNull()
        ->and($links->verify($payload))->toBeNull()
        ->and($links->verify(''))->toBeNull()
        ->and((new GuestLinks(Keys::fromRaw(str_repeat('x', 32))))->verify($token))->toBeNull();

    $now += 3601;

    expect($links->verify($token))->toBeNull();
});

it('shows the codes behind the emailed guest link and refuses anything else alike', function () {
    avoucherShop($this->app, avoucherOrder([avoucherLine('GIFT-25')]), avoucherOrder([avoucherLine('GIFT-50', '1', 5000)], '1002'));
    avoucherDeliver($this->app, avoucherCapture('1001'));
    $token = avoucherMailedToken(avoucherMailer($this->app));
    avoucherDeliver($this->app, avoucherCapture('1002'));
    $code = $this->storefront->thankYou(['orderNumber' => '1001'])['cards'][0]['code'];
    $otherCode = $this->storefront->thankYou(['orderNumber' => '1002'])['cards'][0]['code'];
    $controller = $this->app->make(GuestLinkController::class);

    $ok = $controller($token);
    $bad = $controller(substr($token, 0, -2) . 'xx');
    $expired = $controller((new GuestLinks($this->app->make(Keys::class), static fn () => time() - 90 * 86400))->token('scommerce', '1001', 'live', 3600));

    expect($ok->getStatusCode())->toBe(200)
        ->and($ok->getContent())->toContain($code)->not->toContain($otherCode)
        ->and($ok->headers->get('Cache-Control'))->toContain('no-store')
        ->and($ok->headers->get('Referrer-Policy'))->toBe('no-referrer')
        ->and($ok->headers->get('X-Robots-Tag'))->toContain('noindex')
        ->and($bad->getStatusCode())->toBe(404)
        ->and($bad->getContent())->toContain('invalid or has expired')->not->toContain($code)
        ->and($expired->getStatusCode())->toBe(404)
        ->and($expired->getContent())->toBe($bad->getContent());
});

it('matches the guest route only for well-formed tokens', function () {
    $route = file_get_contents(avoucherPath('routes/web.php'));
    preg_match("~->where\('token', '([^']+)'\)~", $route, $m);
    $token = (new GuestLinks(Keys::fromRaw(str_repeat('k', 32))))->token('scommerce', '1001', 'live', 3600);

    expect(preg_match('~^' . $m[1] . '$~', $token))->toBe(1)
        ->and(preg_match('~^' . $m[1] . '$~', '../etc/passwd'))->toBe(0);
});

it('shows only the order this session placed on the thank-you page', function () {
    avoucherShop($this->app, avoucherOrder([avoucherLine('GIFT-25')]), avoucherOrder([avoucherLine('GIFT-50', '1', 5000)], '1002'));
    avoucherDeliver($this->app, avoucherCapture('1001'));
    avoucherDeliver($this->app, avoucherCapture('1002'));

    expect($this->storefront->thankYou(['orderNumber' => 1001])['cards'])->toHaveCount(1)
        ->and($this->storefront->thankYou(['orderNumber' => 1001])['cards'][0]['amount_minor'])->toBe(2500)
        ->and($this->storefront->thankYou([])['cards'])->toBe([])
        ->and($this->storefront->thankYou(['orderNumber' => '1001 OR 1=1'])['cards'])->toBe([])
        ->and($this->storefront->thankYou(['orderNumber' => ['1001']])['cards'])->toBe([]);

    // The snippet reads the session, never a request parameter.
    $_GET['order'] = '1002';
    $_SESSION['orderNumber'] = 1001;
    $html = $this->app->make(CodesSnippet::class)(['order' => '1002']);

    expect($html)->toContain('25.00 EUR')->not->toContain('50.00 EUR');
    unset($_GET['order']);
});

it('says the cards are on their way while the payment has not issued them yet', function () {
    avoucherShop($this->app, avoucherOrder([avoucherLine('GIFT-25')]), avoucherOrder([avoucherLine('MUG-1', '1', 900, 'EUR', true)], '1002'));
    $_SESSION['orderNumber'] = 1001;

    expect($this->storefront->thankYou()['pending'])->toBeTrue()
        ->and($this->app->make(CodesSnippet::class)([]))->toContain('being issued')
        ->and($this->storefront->thankYou(['orderNumber' => 1002])['pending'])->toBeFalse();

    avoucherDeliver($this->app, avoucherCapture('1001'));

    expect($this->storefront->thankYou()['pending'])->toBeFalse()
        ->and($this->app->make(CodesSnippet::class)([]))->not->toContain('being issued');
});

it('shows a logged-in customer their own cards in the account', function () {
    avoucherShop($this->app,
        avoucherOrder([avoucherLine('GIFT-25')], '1001', 'live', ['email' => 'a@example.test'], '7'),
        avoucherOrder([avoucherLine('GIFT-50', '1', 5000)], '1002', 'live', ['email' => 'b@example.test'], '8'),
    );
    avoucherDeliver($this->app, avoucherCapture('1001'));
    avoucherDeliver($this->app, avoucherCapture('1002'));

    AvoucherTestCore::$webUser = 7;
    $html = $this->app->make(CodesSnippet::class)(['for' => 'account']);
    AvoucherTestCore::$webUser = 0;

    expect($this->storefront->account('7')['cards'])->toHaveCount(1)
        ->and($this->storefront->account('0')['cards'])->toBe([])
        ->and($this->storefront->account('')['cards'])->toBe([])
        ->and($html)->toContain('25.00 EUR')->not->toContain('50.00 EUR')
        ->and($this->app->make(CodesSnippet::class)(['for' => 'account']))->not->toContain('EUR');
});

it('lets a theme override the codes partial', function () {
    @mkdir(AVOUCHER_TEST_ROOT . '/views/vendor/aVoucher', 0775, true);
    file_put_contents(AVOUCHER_TEST_ROOT . '/views/vendor/aVoucher/codes.blade.php', 'THEME {{ count($cards) }}');
    $views = $this->app->make(Illuminate\Contracts\View\Factory::class);
    // What loadViewsFrom() does with a theme directory under the view paths.
    $views->getFinder()->prependNamespace('aVoucher', AVOUCHER_TEST_ROOT . '/views/vendor/aVoucher');

    try {
        expect($this->app->make(CodesSnippet::class)([]))->toBe('THEME 0');
    } finally {
        avoucherRemoveTree(AVOUCHER_TEST_ROOT . '/views');
    }
});
