{{-- Brief E §2–§3: one theme everywhere. /theme.css holds the site colours an admin set (CSS variables only);
     tickabo-ui.css is the shared look (header, sidebar, cards, buttons, forms, tables) in the home page's style.
     With ['ui' => false] (the public marketplace pages, which keep their own layout) only the colours and the brand mark
     load. Include LAST in <head>, after the page's own stylesheet, so the shared look wins. --}}
<link rel="stylesheet" href="/theme.css?v={{ \App\Modules\Marketplace\Services\BrandTheme::version() }}">
<link rel="stylesheet" href="/css/tickabo-brand.css?v={{ \App\Support\AssetVersion::for('css/tickabo-brand.css') }}">
@if ($ui ?? true)
<link rel="stylesheet" href="/css/tickabo-ui.css?v={{ \App\Support\AssetVersion::for('css/tickabo-ui.css') }}">
@endif
