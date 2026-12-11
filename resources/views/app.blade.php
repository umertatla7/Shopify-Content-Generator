<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        @if (config('services.shopify.public_app_api_key') && request()->boolean('embedded') && request()->filled('shop') && request()->filled('host'))
            <meta name="shopify-api-key" content="{{ config('services.shopify.public_app_api_key') }}">
            <script src="https://cdn.shopify.com/shopifycloud/app-bridge.js"></script>
        @endif
        <title inertia>{{ config('app.name', 'GrowShopHigh') }}</title>
        <link rel="icon" type="image/png" href="/images/growshophigh-app-icon.png">
        <link rel="preconnect" href="https://fonts.googleapis.com">
        <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
        <link href="https://fonts.googleapis.com/css2?family=Raleway:wght@400;500;600;700;800&display=swap" rel="stylesheet">
        @vite(['resources/css/app.css', 'resources/js/app.js'])
        @inertiaHead
    </head>
    <body class="font-sans antialiased">
        @inertia
    </body>
</html>
