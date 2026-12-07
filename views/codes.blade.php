{{-- Gift card codes of an order. Override in views/vendor/aVoucher/codes.blade.php. --}}
@if(!empty($cards))
<section class="avoucher-codes">
    <h2 class="avoucher-codes__title">{{ __('aVoucher::global.codes_title') }}</h2>
    <ul class="avoucher-codes__list">
        @foreach($cards as $card)
        <li class="avoucher-codes__item{{ $card['test'] ? ' avoucher-codes__item--test' : '' }}{{ $card['status'] !== 'active' ? ' avoucher-codes__item--void' : '' }}">
            <code class="avoucher-codes__code">{{ $card['code'] }}</code>
            <span class="avoucher-codes__amount">{{ __('aVoucher::global.codes_value') }}: {{ $card['amount_text'] }}</span>
            @if($card['balance_minor'] !== $card['amount_minor'])
            <span class="avoucher-codes__balance">{{ __('aVoucher::global.codes_balance') }}: {{ $card['balance_text'] }}</span>
            @endif
            @if($card['expires_at'])
            <span class="avoucher-codes__expiry">{{ __('aVoucher::global.codes_valid_until', ['date' => $card['expires_at']]) }}</span>
            @endif
            @if($card['status'] !== 'active')
            <span class="avoucher-codes__status">{{ __('aVoucher::global.codes_void') }}</span>
            @endif
            @if($card['test'])
            <span class="avoucher-codes__test">{{ __('aVoucher::global.codes_test') }}</span>
            @endif
        </li>
        @endforeach
    </ul>
</section>
@elseif(!empty($pending))
<p class="avoucher-codes avoucher-codes--pending">{{ __('aVoucher::global.codes_pending') }}</p>
@endif
