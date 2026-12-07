{{-- The promo code field of the cart or checkout. Posts without JavaScript; a script may post with Accept: application/json instead. --}}
<div class="avoucher-promo">
    @if($flash)
        <p class="avoucher-promo__message avoucher-promo__message--{{ $flash['success'] ? 'ok' : 'error' }}" role="status">{{ $flash['message'] }}</p>
    @endif

    @if($promos)
        <ul class="avoucher-promo__codes">
            @foreach($promos as $promo)
                <li class="avoucher-promo__code">
                    <span>{{ __('aVoucher::global.promo_held', ['code' => $promo['code'], 'offer' => $promo['offer']]) }}</span>
                    @if($promo['discount'] !== null)
                        <span class="avoucher-promo__discount">{{ __('aVoucher::global.promo_discount', ['amount' => $promo['discount'], 'currency' => $promo['currency']]) }}</span>
                    @endif
                    <form method="post" action="{{ $remove_url }}" class="avoucher-promo__remove">
                        @if($token !== '')<input type="hidden" name="_token" value="{{ $token }}">@endif
                        <input type="hidden" name="promo" value="{{ $promo['id'] }}">
                        <button type="submit">{{ __('aVoucher::global.promo_remove') }}</button>
                    </form>
                </li>
            @endforeach
        </ul>
        <p class="avoucher-promo__hint">{{ __('aVoucher::global.promo_hint') }}</p>
    @endif

    <form method="post" action="{{ $apply_url }}" class="avoucher-promo__form" autocomplete="off">
        @if($token !== '')<input type="hidden" name="_token" value="{{ $token }}">@endif
        <label>
            {{ __('aVoucher::global.promo_field') }}
            <input type="text" name="promo_code" required maxlength="64" spellcheck="false" autocapitalize="characters">
        </label>
        <button type="submit">{{ __('aVoucher::global.promo_apply') }}</button>
    </form>
</div>
