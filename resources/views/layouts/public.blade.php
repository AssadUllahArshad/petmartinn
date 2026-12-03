<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>{{ $title }}</title><meta name="description" content="{{ $description }}"><meta name="robots" content="{{ $index?'index':'noindex' }}, {{ $follow?'follow':'nofollow' }}">
@if($canonical)<link rel="canonical" href="{{ $canonical }}">
@endif@if(!($legacyMetadata??false))<meta property="og:title" content="{{ $seo['ogTitle']??$seo['title']??$baseTitle }}"><meta property="og:description" content="{{ $seo['ogDescription']??$description }}">
@if($canonical)<meta property="og:url" content="{{ $canonical }}">
@endif<meta property="og:type" content="website">
@if($seo['ogImage']??$site['defaultSocialImage']??null)<meta property="og:image" content="{{ $seo['ogImage']??$site['defaultSocialImage'] }}">
@endif<meta name="twitter:card" content="summary_large_image"><meta name="twitter:title" content="{{ $seo['title']??$baseTitle }}"><meta name="twitter:description" content="{{ $description }}">
@endif
@if($site['searchConsoleVerification']??null)<meta name="google-site-verification" content="{{ $site['searchConsoleVerification'] }}">
@endif
@include('site-icons') @vite(['resources/css/app.css','resources/js/app.js'])</head><body>
@php($navigation=[['Best Product Guides','/best'],['Reviews','/reviews'],['Comparisons','/comparisons'],['Dog Products','/dogs'],['Cat Products','/cats'],['Pet Health','/pet-health'],['Pet Journal','/blog']])
<div class="storefront release-site" data-canonical-frontend="ReleaseRenderer" data-eligibility-scope="PUBLIC_SCOPE">
@if($localDevelopment)<div class="rp-preview-bar">LOCAL DEVELOPMENT</div>
@endif
<header><div class="header-main container"><a class="logo" href="/"><span class="logo-icon">
@include('public.icons.PawPrint',['size'=>27])</span>petsmartinn<span class="logo-dot">.</span></a><form class="rp-search" action="/search"><label class="sr-only" for="release-search">Search product reviews, comparisons and guides</label><input id="release-search" name="q" placeholder="Find a product, brand or buying decision…"><button type="submit">Search</button></form><details class="rp-mobile-nav"><summary aria-label="Open navigation">
@include('public.icons.Menu')</summary><nav aria-label="Mobile release navigation">
@foreach($navigation as [$label,$href])@if(in_array($href,$frame['paths'],true))<div><a href="{{ $href }}">{{ $label }}</a>
@if(in_array($href,['/dogs','/cats']))<div class="rp-mobile-topics">
@foreach($topics->filter(fn($t)=>str_starts_with($t['path'],$href.'/')) as $topic)<a href="{{ $topic['path'] }}">{{ $present->label($topic['path']) }}</a>
@endforeach</div>
@endif</div>
@endif
@endforeach</nav></details></div><nav class="desktop-nav container" aria-label="Main navigation">
@foreach($navigation as [$label,$href])@if(in_array($href,$frame['paths'],true))@if(in_array($href,['/dogs','/cats']))<details class="mega-menu"><summary>{{ $label }}</summary><div><a href="{{ $href }}">Explore all {{ strtolower($label) }} ↗</a>
@foreach($topics->filter(fn($t)=>str_starts_with($t['path'],$href.'/')) as $topic)<a href="{{ $topic['path'] }}">{{ $present->label($topic['path']) }}</a>
@endforeach</div></details>
@else<a href="{{ $href }}">{{ $label }}</a>
@endif
@endif
@endforeach</nav></header>
<main id="main" class="container rp-main">
@if($article?->author?->name)<p class="rp-byline">By {{ $article->author->name }}@if($article->publishedAt) · Published {{ $article->publishedAt->utc()->format('Y-m-d') }}@endif
@if($article->updatedAt) · Updated {{ $article->updatedAt->utc()->format('Y-m-d') }}@endif</p>
@endif
@php($editResource=$article?match($article->type){'REVIEW'=>'reviews','COMPARISON'=>'comparisons','HOW_TO'=>'how-to-guides','BUYING_GUIDE'=>'buying-guides','BLOG'=>'blog','PAGE'=>'pages',default=>null}:null)
@if($ownerControls&&$editResource)<p class="rp-status"><a href="/admin/{{ $editResource }}/{{ $article->id }}">{{ $article->type==='PAGE'?'Edit Page':'Edit Article' }} ↗</a></p>
@endif
@yield('content')</main>
<footer class="rp-footer"><div class="container"><div class="rp-footer-top"><a class="logo" href="/">
@include('public.icons.PawPrint')petsmartinn.</a><p>Documented designs. Clearer decisions. Research for pet people.</p></div><nav aria-label="Footer navigation">
@foreach($frame['pages']->filter(fn($c)=>$present->scope($c)==='TRUST_DRAFT') as $policy)<a href="{{ $frame['routePaths'][$policy->id] }}">{{ $policy->title }}</a>
@endforeach<a href="/brands">Brand research</a></nav>
@if($disclosure)<p>{{ $disclosure }}</p>
@endif<div class="rp-footer-bottom"><span>© {{ date('Y') }} Petsmartinn</span>
@if(in_array('/how-we-choose-products',$frame['paths'],true))<a href="/how-we-choose-products">How we choose products @include('public.icons.ArrowUpRight',['size'=>13])</a>
@endif</div></div></footer>
</div></body></html>
