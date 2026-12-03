@php($siteIcons = app(\App\Domain\Media\SiteIcon::class)->links())
<link rel="icon" href="{{ $siteIcons['favicon.ico'] }}" sizes="32x32 48x48" type="image/vnd.microsoft.icon">
<link rel="icon" href="{{ $siteIcons['favicon.svg'] }}" sizes="any" type="image/svg+xml">
@foreach([32,48,192,512] as $size)
<link rel="icon" href="{{ $siteIcons['favicon-'.$size.'x'.$size.'.png'] }}" sizes="{{ $size }}x{{ $size }}" type="image/png">
@endforeach
<link rel="apple-touch-icon" href="{{ $siteIcons['apple-touch-icon.png'] }}" sizes="180x180">
