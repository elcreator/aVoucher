{{-- The guest link page. Override in views/vendor/aVoucher/guest.blade.php to use the site layout. --}}
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ __('aVoucher::global.guest_title') }}</title>
</head>
<body class="avoucher-guest">
@if($valid)
    @include('aVoucher::codes', ['cards' => $cards, 'pending' => $pending])
@else
    <p class="avoucher-guest__invalid">{{ __('aVoucher::global.guest_invalid') }}</p>
@endif
</body>
</html>
