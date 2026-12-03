@extends('layouts.admin')
@section('content')
@php($media=app(\App\Domain\Frontend\MediaPolicy::class))
@php($earlyDirectAnswer=!empty($aeo['directAnswer'])&&in_array($c['type'],['REVIEW','COMPARISON'],true))
<aside class="notice">Private editorial preview · Editor approval pending · Not published or index-ready. Product images are optional while rights are unverified. No merchant link is invented.</aside>
<article class="container article-page{{ $best?' best-article':'' }}">
<nav aria-label="Breadcrumb"><a href="/">Home</a>@if($c['type']!=='PAGE'&&in_array($c['species'],['dogs','cats'],true)) / <a href="/{{ $c['species'] }}">{{ $c['species']==='dogs'?'Dog Products':'Cat Products' }}</a>@endif
@foreach(array_slice(array_values(array_filter($c['categories'],fn($r)=>data_get($r,'category.path')!=='/'.$c['species'])),0,1) as $r) / <a href="{{ data_get($r,'category.path') }}">{{ data_get($r,'category.name') }}</a>@endforeach / <span>{{ $c['title'] }}</span></nav>
<header class="article-heading"><span class="eyebrow">{{ strtolower(str_replace('_',' ',$c['type'])) }}</span><h1>{{ data_get($c,'seo.h1')?:$c['title'] }}</h1><p>{{ $c['excerpt'] }}</p><div class="byline">@if($c['author'])<a href="/authors/{{ $c['author']['slug'] }}">By {{ $c['author']['name'] }}</a>@endif <span>Updated {{ \Carbon\CarbonImmutable::parse($c['updatedAt'])->format('F j, Y') }}</span></div>
@if($c['reviewer'])<p class="reviewer">Reviewed by {{ $c['reviewer']['name'] }}{{ $c['reviewer']['credentials']?', '.$c['reviewer']['credentials']:'' }}@if($c['reviewedAt']) · {{ \Carbon\CarbonImmutable::parse($c['reviewedAt'])->format('n/j/Y') }}@endif</p>@elseif($c['reviewedAt'])<p>Last reviewed {{ \Carbon\CarbonImmutable::parse($c['reviewedAt'])->format('n/j/Y') }}</p>@endif</header>
@if($commercial&&app(\App\Domain\SchemaAffiliate\SchemaPolicy::class)->approvedDisclosure($disclosure))<p class="affiliate-note editorial-disclosure">{{ $disclosure['text'] }} <a href="/affiliate-disclosure">How affiliate links work</a>.</p>@endif
@if($earlyDirectAnswer)<aside class="answer-block"><strong>At a glance</strong><p>{{ $aeo['directAnswer'] }}</p></aside>@endif
@if($verifiedReview)
@php($settings=app(\App\Domain\Frontend\DiscoveryPolicy::class)->discoverySettings($primary['research']))
<section class="review-decision" aria-label="Product review summary">@php($photo=$media->productPhoto($primary))@if($photo)@include('public.image',['imageUrl'=>$photo,'imageAlt'=>$primary['imageAlt']?:$primary['title'],'imageWidth'=>520,'imageHeight'=>400,'imageLoading'=>'eager','imageSizes'=>'90vw'])@endif
<div><span class="eyebrow">{{ data_get($primary,'brand.name') }}</span>@if($settings['award'])<span class="award-label">{{ $settings['award'] }}</span>@endif<h2>Quick Verdict</h2>
@php($verdict=($details['quickVerdict']??'')?:(data_get(collect($blocks)->first(fn($b)=>data_get($b,'type')==='product'&&data_get($b,'productId')===$primary['id']),'quickVerdict')?:($settings['verdict']?:$primary['ourTake'])))@if($verdict)<p>{{ $preview->display($verdict) }}</p>@endif
@if($settings['specialty'])<p><strong>{{ $settings['specialty'] }}</strong></p>@endif
@foreach(['bestFor'=>'Best for','notIdealFor'=>'Not ideal for'] as $key=>$heading)@if($primary[$key])<p><strong>{{ $heading }}: </strong>{{ $primary[$key] }}</p>@endif @endforeach
@include('admin.preview.cta',['product'=>$primary,'placement'=>'review-summary'])
@if(data_get($primary,'research.lastVerified'))<small>Product facts last verified: {{ data_get($primary,'research.lastVerified') }}</small>@endif</div></section>
@endif
@if(count($snapshot))<section class="prose"><h2>Verified Product Snapshot</h2><dl>@foreach($snapshot as $fact)<div><dt>{{ str_replace('_',' ',$fact['key']) }}</dt><dd>{{ is_string($fact['value'])?$fact['value']:json_encode($fact['value'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES) }}{{ $fact['unit']?' '.$fact['unit']:'' }} · <a href="{{ $fact['source']['url'] }}" rel="noopener" target="_blank">{{ $fact['source']['title'] }}</a>@if($fact['verifiedAt'])<small> · verified {{ substr($fact['verifiedAt'],0,10) }}</small>@endif</dd></div>@endforeach</dl></section>@endif
@if($best&&count($fitRows)&&collect($fitRows)->contains(fn($f)=>($f['fit']['eligibilityStatus']??null)==='eligible'))<section class="prose"><h2>Verified attribute fit</h2><p>This ranks documented attributes against the stated use-case rules, rather than predicting comfort or real-world performance.</p><ul>@foreach($fitRows as $f)@if(($f['fit']['eligibilityStatus']??null)==='eligible'&&$f['fit']['score']!==null)<li>{{ collect($products)->first(fn($r)=>$r['product']['id']===$f['id'])['product']['title']??'' }}: {{ $f['fit']['score'] }}/100 · rules {{ $f['fit']['methodVersion'] }}</li>@endif @endforeach</ul></section>@endif
@if($c['type']==='REVIEW'&&data_get($primary,'brand.name'))<p class="eyebrow">{{ data_get($primary,'brand.name') }}</p>@endif
@if($cover&&!$commercial)<figure>@include('public.image',['imageUrl'=>$cover,'imageAlt'=>$media->photoAlt($c['image'],$c['imageAlt'],$c['title']),'imageWidth'=>1100,'imageHeight'=>620,'imageLoading'=>'eager','imageSizes'=>'90vw'])</figure>@endif
@if($commercial&&count($related))<nav class="related-discovery" aria-label="Related reviews, comparisons and guides"><strong>Related reading</strong>@foreach($related as $row)<a href="{{ $preview->previewTarget($row) }}"><small>{{ $row['type']==='REVIEW'?'Review':($row['type']==='COMPARISON'?'Compare':'Helpful guide') }}: </small>{{ $row['title'] }} ↗</a>@endforeach</nav>@endif
<div class="article-body"><p class="review-method"><strong>Review method: </strong>{{ $c['reviewMethod']??'Editorial Research' }}</p>
@if($best&&count($products))<nav class="article-jumps" aria-label="In this guide"><a href="#quick-picks">Quick Picks</a><a href="#comparison">Comparison</a><a href="#recommendations">Reviews</a><a href="#how-to-choose">How to Choose</a>@if(count($faqs))<a href="#faq">FAQ</a>@endif</nav>@endif
@if($c['emergencyWarning'])<aside class="emergency">{{ $c['emergencyWarning'] }}</aside>@endif
@if(!$verifiedReview&&in_array($c['type'],['REVIEW','COMPARISON','ALTERNATIVES'],true)&&(($details['quickVerdict']??'')?:($details['quickAnswer']??'')))<aside class="answer-block"><strong>Quick verdict</strong><p>{{ $preview->display(($details['quickVerdict']??'')?:$details['quickAnswer']) }}</p>@if($primary)@include('admin.preview.cta',['product'=>$primary,'placement'=>'top-verdict'])@endif</aside>@endif
<nav class="article-toc" aria-label="Article contents"><strong>In this article</strong> <a href="#recommendations">Recommendations</a> <a href="#how-to-choose">Decision details</a>@if(count($faqs)) <a href="#faq">Questions</a>@endif @if(count($c['sources'])) <a href="#article-sources">Sources</a>@endif</nav>
@if(empty($aeo['directAnswer'])&&!empty($aeo['shortAnswer']))<aside class="answer-block"><p>{{ $aeo['shortAnswer'] }}</p></aside>@endif
@foreach(['definition','comparisonSummary','recommendationSummary'] as $key)@if(!empty($aeo[$key]))<p class="prose">{{ $aeo[$key] }}</p>@endif @endforeach
@if(!empty($aeo['importantFacts']))<section class="prose"><h2>Key facts</h2><ul>@foreach($aeo['importantFacts'] as $fact)<li>{{ $fact }}</li>@endforeach</ul></section>@endif
@if(!empty($aeo['directAnswer'])&&!$earlyDirectAnswer)<aside class="answer-block"><strong>At a glance</strong><p>{{ $aeo['directAnswer'] }}</p></aside>@endif
@if(!empty($aeo['takeaways']))<section class="takeaways"><h2>Key takeaways</h2><ul>@foreach($aeo['takeaways'] as $value)<li>{{ $value }}</li>@endforeach</ul></section>@endif
@if($best&&count($products))<section id="quick-picks"><h2>Quick picks</h2><div class="quick-picks">@foreach(array_slice($products,0,3) as $r)<article><a href="#recommendation-{{ $r['product']['id'] }}"><strong>{{ ($r['label']??'')?:'Pick '.($loop->index+1) }}: {{ $r['product']['title'] }}</strong></a>@if(!empty($r['reason']))<p>{{ $r['reason'] }}</p>@endif @include('admin.preview.cta',['product'=>$r['product'],'placement'=>'quick-pick-'.$r['product']['id']])</article>@endforeach</div></section>@endif
@if($best||(in_array($c['type'],['COMPARISON','ALTERNATIVES'],true)&&!$comparisonBlock))<section id="comparison">@include('admin.preview.comparison',['comparisonItems'=>$comparisonProducts])</section>@endif
<div id="recommendations"></div>
@foreach($introKeys as $key)@if((!$best||!in_array($key,['howWeChose','researchMethod','buyingCriteria'],true))&&!(in_array($c['type'],['REVIEW','COMPARISON','ALTERNATIVES'],true)&&in_array($key,['quickVerdict','quickAnswer'],true))&&!empty($details[$key]))@include('admin.preview.detail',['detailKey'=>$key,'detailValue'=>$details[$key]])@endif @endforeach
@include('admin.preview.blocks',['previewBlocks'=>$visibleBlocks])
@foreach($products as $r)@if(!collect($blocks)->contains(fn($b)=>data_get($b,'type')==='product'&&data_get($b,'productId')===$r['product']['id']))@include('admin.preview.recommendation',['product'=>$r['product'],'label'=>$r['label']??null,'reason'=>$r['reason']??null,'quickVerdict'=>null,'placement'=>'selected-product-'.$loop->index])@endif @endforeach
<div id="how-to-choose"></div>
@if($best)@foreach(['howWeChose','researchMethod','buyingCriteria'] as $key)@if(!empty($details[$key]))@include('admin.preview.detail',['detailKey'=>$key,'detailValue'=>$details[$key]])@endif @endforeach @endif
@php($extraDetails=array_filter($details,fn($value,$key)=>!in_array($key,[...$introKeys,'researchBrief','testingEvidence','workflowStatus','showComparisonTable'],true)&&!($c['type']==='REVIEW'&&$key==='finalVerdict')&&(is_string($value)||is_array($value))&&!empty($value),ARRAY_FILTER_USE_BOTH))
@php(uksort($extraDetails,fn($a,$b)=>(array_search($a,$sectionOrder,true)===false?999:array_search($a,$sectionOrder,true))<=>(array_search($b,$sectionOrder,true)===false?999:array_search($b,$sectionOrder,true))))
@foreach($extraDetails as $key=>$value)@include('admin.preview.detail',['detailKey'=>$key,'detailValue'=>$value])@endforeach
@if($verifiedReview)@include('admin.preview.cta',['product'=>$primary,'placement'=>'after-detailed-review'])@endif
@if($c['type']==='REVIEW'&&$primary)
@if(data_get($primary,'research.specialties'))<section class="prose"><h2>What Makes This Product Different?</h2><p class="preserve-lines">{{ data_get($primary,'research.specialties') }}</p></section>@endif
@foreach(['bestFor'=>['whoShouldBuy','Who Should Buy It?'],'notIdealFor'=>['whoShouldSkip','Who Should Skip It?']] as $key=>[$detail,$heading])@if($primary[$key]&&empty($details[$detail]))<section class="prose"><h2>{{ $heading }}</h2><p>{{ $primary[$key] }}</p></section>@endif @endforeach
@if(count($evidenceProducts)>1)<section id="review-comparison"><h2>How It Compares</h2>@include('admin.preview.evidence-comparison')@include('admin.preview.comparison',['comparisonItems'=>$evidenceProducts])</section>@endif
@if(count($alternatives))<section><h2>Other Products to Consider</h2>@foreach($alternatives as $alternative)<article><h3>{{ $alternative['product']['title'] }}</h3><a href="{{ $preview->previewTarget($alternative['review']) }}">{{ data_get($alternative['review'],'title') }} ↗</a></article>@endforeach</section>@endif
@endif
@if(count($faqs))<section class="prose" id="faq"><h2>Common questions</h2>@foreach($faqs as $faq)<details class="faq"><summary>{{ $faq['question'] }}</summary><p>{{ $faq['answer'] }}</p></details>@endforeach</section>@endif
@if($c['type']==='REVIEW'&&!empty($details['finalVerdict']))@include('admin.preview.detail',['detailKey'=>'finalVerdict','detailValue'=>$details['finalVerdict']])@endif
@if($c['type']==='REVIEW'&&$primary)@include('admin.preview.cta',['product'=>$primary,'placement'=>'final-verdict'])@endif
@if(!empty($aeo['whoFor']))<p><strong>Who this is for: </strong>{{ $aeo['whoFor'] }}</p>@endif
@if(!empty($aeo['importantFacts']))<section><h2>Important facts</h2><ul>@foreach($aeo['importantFacts'] as $fact)<li>{{ $fact }}</li>@endforeach</ul></section>@endif
@if($c['author'])<section class="author-bio"><h2>About the author</h2><a href="/authors/{{ $c['author']['slug'] }}">{{ $c['author']['name'] }}</a><p>{{ $c['author']['bio'] }}</p></section>@endif
@if(count($c['sources']))<section class="sources" id="article-sources"><h2>Sources and references</h2><ul>@foreach($c['sources'] as $source)<li><a href="{{ $source['url'] }}" rel="noopener" target="_blank">{{ $source['title'] }}</a></li>@endforeach</ul></section>@endif
@if($c['disclaimer'])<p class="notice">{{ $c['disclaimer'] }}</p>@endif
@if(count($c['categories']))<section><h2>Explore related topics</h2><div class="subcategory-links">@foreach($c['categories'] as $r)<a href="{{ data_get($r,'category.path') }}">{{ data_get($r,'category.name') }} ↗</a>@endforeach</div></section>@endif
@if(count($c['relatedFrom']))<section><h2>Keep exploring</h2><div class="link-cards">@foreach($c['relatedFrom'] as $r)<a href="{{ $preview->previewTarget($r['to']) }}">{{ $r['to']['title'] }}</a>@endforeach</div></section>@endif
</div></article>
@endsection
