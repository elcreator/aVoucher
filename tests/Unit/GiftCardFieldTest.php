<?php

use Elcreator\aVoucher\aVoucherServiceProvider;
use Elcreator\aVoucher\Redemption\GiftCardRedeemer;
use Elcreator\aVoucher\Storefront\GiftCardController;
use Elcreator\aVoucher\Storefront\GiftCardSnippet;
use Illuminate\Http\Request;

beforeEach(function () {
    $this->app = avoucherBoot();
});

function avoucherPost(string $path, array $input, bool $json = true, string $referer = ''): Request
{
    $server = ['HTTP_HOST' => 'shop.example.test'] + ($json ? ['HTTP_ACCEPT' => 'application/json'] : []) + ($referer !== '' ? ['HTTP_REFERER' => $referer] : []);

    return Request::create('https://shop.example.test/' . $path, 'POST', $input, [], [], $server);
}

it('enters a code and answers with the held card, last 4 characters only', function () {
    $card = avoucherCard(5000);

    $response = app(GiftCardController::class)->apply(avoucherPost('avoucher/giftcard', ['giftcard_code' => $card['code']]));
    $body = json_decode($response->getContent(), true);

    expect($response->getStatusCode())->toBe(200)
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($body['success'])->toBeTrue()
        ->and($body['message'])->toBe('The gift card has been added.')
        ->and($body['cards'][0])->toMatchArray(['card' => '****-' . substr(str_replace('-', '', $card['code']), -4), 'held' => '50.00', 'currency' => 'EUR'])
        ->and($response->getContent())->not->toContain(substr(str_replace('-', '', $card['code']), 0, 8));
});

it('gives an unknown code and a rate-limited valid code the same status and body', function () {
    $card = avoucherCard(5000);
    $controller = app(GiftCardController::class);

    $unknown = $controller->apply(avoucherPost('avoucher/giftcard', ['giftcard_code' => 'ZZZZ-ZZZZ-ZZZZ-ZZZZ']));

    for ($i = 0; $i < 4; $i++) {
        $controller->apply(avoucherPost('avoucher/giftcard', ['giftcard_code' => 'ZZZZ-ZZZZ-ZZZZ-ZZZ' . ($i + 2)]));
    }

    $limited = $controller->apply(avoucherPost('avoucher/giftcard', ['giftcard_code' => $card['code']]));

    expect($unknown->getStatusCode())->toBe(422)
        ->and($limited->getStatusCode())->toBe(422)
        ->and($limited->getContent())->toBe($unknown->getContent())
        ->and(json_decode($unknown->getContent(), true))->toBe(['success' => false, 'message' => 'This gift card code cannot be used. Check the code and try again later.', 'error_code' => 'GIFTCARD_INVALID', 'cards' => []]);
});

it('redirects a form post back to the page of this site with a one-time message', function () {
    $card = avoucherCard(5000);
    $controller = app(GiftCardController::class);

    $back = $controller->apply(avoucherPost('avoucher/giftcard', ['giftcard_code' => $card['code']], false, 'https://shop.example.test/checkout'));
    $html = app(GiftCardSnippet::class)();
    $again = app(GiftCardSnippet::class)();
    $outside = $controller->apply(avoucherPost('avoucher/giftcard', ['giftcard_code' => 'nope'], false, 'https://evil.example/phish'));

    expect($back->getStatusCode())->toBe(303)
        ->and($back->headers->get('Location'))->toBe('https://shop.example.test/checkout')
        ->and($html)->toContain('The gift card has been added.')->toContain('****-')->toContain('name="giftcard_code"')
        ->and($html)->toContain('https://shop.example.test/avoucher/giftcard')
        ->and($html)->not->toContain(substr(str_replace('-', '', $card['code']), 0, 8))
        ->and($again)->not->toContain('The gift card has been added.')
        ->and($outside->headers->get('Location'))->toBe('https://shop.example.test/');
});

it('takes a card off the checkout', function () {
    $card = avoucherCard(5000);
    $hold = avoucherRedeemer()->apply($card['code'])->hold;
    $controller = app(GiftCardController::class);

    $removed = json_decode($controller->remove(avoucherPost('avoucher/giftcard/remove', ['hold' => $hold->uuid]))->getContent(), true);
    $again = $controller->remove(avoucherPost('avoucher/giftcard/remove', ['hold' => $hold->uuid]));

    expect($removed)->toMatchArray(['success' => true, 'cards' => []])
        ->and($again->getStatusCode())->toBe(422)
        ->and(avoucherCardRow($card['id'])->held_minor)->toBe(0);
});

it('refuses a card in another currency than the cart when the shop tells the cart currency', function () {
    $this->app->instance(GiftCardRedeemer::CART_CURRENCY, static fn (): ?string => 'USD');
    $card = avoucherCard(5000);

    $body = json_decode(app(GiftCardController::class)->apply(avoucherPost('avoucher/giftcard', ['giftcard_code' => $card['code']]))->getContent(), true);

    expect($body['error_code'])->toBe('GIFTCARD_CURRENCY');
});

it('registers the gift card snippet, which renders nothing rather than breaking the page', function () {
    (new aVoucherServiceProvider($this->app))->boot();

    expect(AvoucherTestCore::$snippets)->toHaveKey('aVoucherGiftCard')
        ->and((AvoucherTestCore::$snippets['aVoucherGiftCard'])([]))->toContain('avoucher-giftcard');

    $this->app->singleton(Elcreator\aFina\Security\Crypt::class, static fn () => throw new Elcreator\aFina\Security\CryptException('No encryption key is configured.'));
    $this->app->forgetInstance(Elcreator\aVoucher\Codes\Keys::class);
    $this->app->forgetInstance(GiftCardRedeemer::class);
    $_SESSION['aVoucher']['giftcards'] = ['0192a4f0-7c1e-7d3a-9b1e-000000000000'];

    expect((AvoucherTestCore::$snippets['aVoucherGiftCard'])([]))->toBe('');
});
