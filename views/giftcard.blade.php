{{-- The gift card field of the cart or checkout. Posts without JavaScript; a script may post with Accept: application/json instead. --}}
<div class="avoucher-giftcard">
    @if($flash)
        <p class="avoucher-giftcard__message avoucher-giftcard__message--{{ $flash['success'] ? 'ok' : 'error' }}" role="status">{{ $flash['message'] }}</p>
    @endif

    @if($cards)
        <ul class="avoucher-giftcard__cards">
            @foreach($cards as $card)
                <li class="avoucher-giftcard__card">
                    <span>{{ __('aVoucher::global.giftcard_held', ['card' => $card['card'], 'amount' => $card['held'], 'currency' => $card['currency']]) }}</span>
                    <form method="post" action="{{ $remove_url }}" class="avoucher-giftcard__remove">
                        @if($token !== '')<input type="hidden" name="_token" value="{{ $token }}">@endif
                        <input type="hidden" name="hold" value="{{ $card['id'] }}">
                        <button type="submit">{{ __('aVoucher::global.giftcard_remove') }}</button>
                    </form>
                </li>
            @endforeach
        </ul>
        <p class="avoucher-giftcard__hint">{{ __('aVoucher::global.giftcard_hint') }}</p>
    @endif

    <form method="post" action="{{ $apply_url }}" class="avoucher-giftcard__form" autocomplete="off">
        @if($token !== '')<input type="hidden" name="_token" value="{{ $token }}">@endif
        <label>
            {{ __('aVoucher::global.giftcard_field') }}
            <input type="text" name="giftcard_code" required maxlength="64" spellcheck="false" autocapitalize="characters">
        </label>
        <button type="submit">{{ __('aVoucher::global.giftcard_apply') }}</button>
    </form>
</div>
