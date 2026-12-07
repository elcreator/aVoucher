<?php

namespace Elcreator\aVoucher\Storefront;

use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\Http\Response;

/** The page behind the emailed guest link. Every refusal looks the same, whatever the reason. */
final class GuestLinkController
{
    public const VIEW = 'aVoucher::guest';

    public function __construct(private Storefront $storefront, private ViewFactory $views)
    {
    }

    public function __invoke(#[\SensitiveParameter] string $token): Response
    {
        $data = $this->storefront->guest($token);
        $html = $this->views->make(self::VIEW, ['valid' => $data !== null, 'cards' => $data['cards'] ?? [], 'pending' => $data['pending'] ?? false])->render();

        return new Response($html, $data === null ? 404 : 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store, private',
            'X-Robots-Tag' => 'noindex, nofollow',
            // The token is in the URL: keep it out of Referer headers.
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
