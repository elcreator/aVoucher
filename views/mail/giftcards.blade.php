{{-- The gift card email. Override in views/vendor/aVoucher/mail/giftcards.blade.php. Everything is escaped. --}}
<!DOCTYPE html>
<html>
<head><meta charset="utf-8"></head>
<body>
@if($recipient !== null && $recipient->name !== null)
<p>{{ __('aVoucher::global.mail_greeting', ['name' => $recipient->name]) }}</p>
@endif
<p>{{ $recipient !== null ? __('aVoucher::global.mail_intro_recipient') : __('aVoucher::global.mail_intro') }}</p>
@if($recipient !== null && $recipient->message !== null)
<p>{{ __('aVoucher::global.mail_message') }}</p>
<blockquote>{!! nl2br(e($recipient->message)) !!}</blockquote>
@endif
<table cellpadding="6" cellspacing="0">
@foreach($cards as $card)
    <tr>
        <td><strong style="font-family: monospace; font-size: 18px; letter-spacing: 1px;">{{ $card['code'] }}</strong></td>
        <td>{{ $card['amount_text'] }}</td>
        <td>
            @if($card['expires_at']){{ __('aVoucher::global.codes_valid_until', ['date' => $card['expires_at']]) }}@endif
            @if($card['test']) {{ __('aVoucher::global.codes_test') }}@endif
        </td>
    </tr>
@endforeach
</table>
<p>{{ __('aVoucher::global.mail_link', ['days' => $linkDays]) }} <a href="{{ $link }}">{{ __('aVoucher::global.mail_link_text') }}</a></p>
<p>{{ __('aVoucher::global.mail_keep') }}</p>
<p>{{ $siteName }}</p>
</body>
</html>
