{{-- Paying a placed order, or the rest of it. Posts without JavaScript; a script may post with Accept: application/json instead. --}}
<div class="avoucher-orderpay">
    @if($flash)
        <p class="avoucher-orderpay__message avoucher-orderpay__message--{{ $flash['success'] ? 'ok' : 'error' }}" role="status">{{ $flash['message'] }}</p>
    @endif

    @if($in_progress)
        <p class="avoucher-orderpay__progress">{{ __('aVoucher::global.order_pay_in_progress') }}</p>
    @elseif($due)
        <p class="avoucher-orderpay__due">{{ __('aVoucher::global.order_pay_due', ['amount' => $due['amount'], 'currency' => $due['currency']]) }}</p>

        {!! $giftcard !!}

        @foreach($methods as $method)
            <form method="post" action="{{ $pay_url }}" class="avoucher-orderpay__method">
                @if($token !== '')<input type="hidden" name="_token" value="{{ $token }}">@endif
                <input type="hidden" name="order" value="{{ $order }}">
                <input type="hidden" name="payment_method" value="{{ $method['key'] }}">
                <button type="submit">{{ __('aVoucher::global.order_pay_with', ['method' => $method['title'], 'amount' => $due['amount'], 'currency' => $due['currency']]) }}</button>
            </form>
        @endforeach
    @endif
</div>
