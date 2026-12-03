@extends('layouts.public')
@section('content')
@if($path==='/')
@include('public.hero',['eyebrow'=>'Pet products, considered','heading'=>'A clearer choice. A happier everyday.','description'=>'Explore real product research, useful comparisons and guides that start with what you and your pet need.'])
<nav class="rp-topic-rail" aria-label="Quick product topics">
@foreach($topics as $topic)<a href="{{ $topic['path'] }}">{{ $topic['species']==='cats'?'Cat':'Dog' }} {{ $present->label($topic['path']) }}</a>
@endforeach</nav>
@foreach([['dogs','Featured Dog Products','/dogs',true],['cats','Featured Cat Products','/cats',true],['reviews','Latest Reviews','/reviews',false],['comparisons','Latest Comparisons','/comparisons',false],['dogGuides','Dog Buying Guides','/guides?species=dogs',false],['catGuides','Cat Buying Guides','/guides?species=cats',false],['journal','Pet Journal','/blog',false]] as [$key,$heading,$href,$isProduct])<section class="rp-section"><div class="rp-section-heading"><h2>{{ $heading }}</h2><a href="{{ $href }}">View all ↗</a></div>
@include($isProduct?'public.product-cards':'public.editorial-cards',['cards'=>$home[$key]])</section>
@endforeach
<section class="rp-section"><div class="rp-section-heading"><h2>How We Choose Products</h2><a href="/how-we-choose-products">View all ↗</a></div><div class="rp-method-intro"><p>Sources establish facts. Editorial judgment explains the choice. Explore the prepared methods behind dog and cat product research.</p>
@foreach(['dogs'=>'Dog','cats'=>'Cat'] as $species=>$label)@include('public.topic',['topicPath'=>'/how-we-choose/'.$species,'topicTitle'=>'How We Choose '.$label.' Products'])@endforeach</div></section>
@elseif(in_array($path,['/reviews','/comparisons','/compare','/guides','/buying-guides','/best']))
@include('public.hero',['eyebrow'=>'Explore the research','heading'=>$archiveTitle,'description'=>$archiveDescription])
<form class="rp-filters"><label>Pet<select name="species"><option value="">Dogs & Cats</option><option value="dogs" @selected($species==='dogs')>Dogs</option><option value="cats" @selected($species==='cats')>Cats</option></select></label><label>Topic<select name="category"><option value="">All researched topics</option>
@foreach($topics as $topic)<option value="{{ $topic['path'] }}" @selected($category===$topic['path'])>{{ $topic['species']==='cats'?'Cat':'Dog' }} {{ $present->label($topic['path']) }}</option>
@endforeach</select></label><button type="submit">Apply filters</button></form>
<p class="rp-results">{{ $selected->count() }} {{ $path==='/reviews'?'reviews':(in_array($path,['/comparisons','/compare'])?'comparisons':'guides') }}</p>
@include('public.editorial-cards',['cards'=>$selected])
@if($selected->isEmpty())<p>No articles match these filters. <a href="{{ $path }}">Show all</a></p>
@endif
@if($path==='/best')@if($filteredComparisons->isNotEmpty())<section class="rp-section"><div class="rp-section-heading"><h2>Decide between designs</h2><a href="/comparisons">View all ↗</a></div>
@include('public.editorial-cards',['cards'=>$filteredComparisons])</section>
@endif<section class="rp-section"><div class="rp-section-heading"><h2>Explore product review clusters</h2></div><div class="rp-topic-grid">
@foreach($filteredTopics as $topic)@include('public.topic',['topicPath'=>$topic['path'],'topicTitle'=>explode(':',$topic['title'])[0]])@endforeach</div></section>
@endif
@elseif($path==='/brands')
@include('public.hero',['eyebrow'=>'The researched library','heading'=>'Brands in Our Research','description'=>'Explore the actual manufacturers represented in the current product library.'])
<div class="rp-brand-grid">
@foreach($frame['brands'] as $brand)<a class="rp-brand-card" href="/brands/{{ $brand->slug }}"><span>{{ $brand->name }}</span><small>{{ $frame['products']->where('brandId',$brand->id)->count() }} researched products · View coverage ↗</small></a>
@endforeach</div>
@elseif(str_starts_with($path,'/brands/'))
@include('public.hero',['eyebrow'=>'Brand research','heading'=>$brand->name,'description'=>'Coverage in this library includes '.$brandCategories.'. Explore documented designs, comparisons and selection guides for these product decisions.'])
<section class="rp-section"><div class="rp-section-heading"><h2>Products and review destinations</h2></div>
@include('public.product-cards',['cards'=>$brandProducts])</section>
@foreach([['Comparisons',['COMPARISON']],['Guides involving this brand',['HOW_TO','BUYING_GUIDE']]] as [$heading,$types])@php($cards=$brandRelated->whereIn('type',$types))@if($cards->isNotEmpty())<section class="rp-section"><div class="rp-section-heading"><h2>{{ $heading }}</h2></div>
@include('public.editorial-cards')</section>
@endif
@endforeach
@elseif($path==='/search')
@include('public.hero',['eyebrow'=>'Find your next decision','heading'=>'Search Petsmartinn','description'=>$query!==''?'Results for “'.$q.'”':'Search by product, real brand, category or buying question.'])
<form class="rp-search rp-search-large"><label for="results-search">Search the researched library</label><input id="results-search" name="q" value="{{ $q }}"><button>Search</button></form>
@if($query!=='')<p>{{ $hits->count() }} matching articles and topics</p>
@include('public.editorial-cards',['cards'=>$hits])@if($brandHits->isNotEmpty())<section class="rp-section"><div class="rp-section-heading"><h2>Brands</h2></div><div class="rp-brand-grid">
@foreach($brandHits as $brand)<a class="rp-brand-card" href="/brands/{{ $brand->slug }}">{{ $brand->name }} ↗</a>
@endforeach</div></section>
@endif
@endif
@elseif($path==='/pet-health')
@include('public.hero',['eyebrow'=>'Evidence comes first','heading'=>'Pet Health','description'=>'Product research and veterinary medical review serve different purposes. Individual health questions belong with your veterinarian.'])
<article class="rp-article rp-compact"><h2>Our prepared medical-review standards</h2>
@if($medical)@include('public.source-body',['article'=>$medical])@endif<a class="rp-read" href="{{ in_array('/medical-review-policy',$frame['paths'])?'/medical-review-policy':'#main' }}">Medical review policy ↗</a><a class="rp-read" href="{{ in_array('/fact-checking-policy',$frame['paths'])?'/fact-checking-policy':'#main' }}">Sources and fact checking ↗</a></article>
@elseif($path==='/blog')
@include('public.hero',['eyebrow'=>'Pet Journal','heading'=>'Small Details. Useful Everyday Ideas.','description'=>'Practical editorial reading from the current researched library.'])<div class="rp-compact">
@include('public.editorial-cards',['cards'=>$frame['pages']->where('type','BLOG')])</div>
@else
@include('public.hero',['eyebrow'=>$scope==='RESEARCH_METHOD'?'Our prepared research methods':($isTopic||$isHub?'Explore the real library':'Editorial Research'),'heading'=>$article?->title??$surface['title']??'Editorial research','description'=>$present->excerpt($article?->excerpt??$surface['description']??'',40),'visual'=>$isTopic||$isHub?$path:null])
@if($isHub)<nav class="rp-topic-rail" aria-label="Choose a category">
@foreach($topics->filter(fn($t)=>str_starts_with($t['path'],$path.'/')) as $topic)<a href="{{ $topic['path'] }}">{{ $present->label($topic['path']) }}</a>
@endforeach</nav>
@endif
@if($isTopic||$isHub)
@if($topicProducts->isNotEmpty())<section class="rp-section"><div class="rp-section-heading"><h2>{{ $isTopic?'Products & Review Research':'Explore '.($path==='/dogs'?'Dog':'Cat').' Products' }}</h2></div>
@include('public.product-cards',['cards'=>$topicProducts])</section>
@elseif($topicReviews->isNotEmpty())<section class="rp-section"><div class="rp-section-heading"><h2>Product Reviews</h2></div>
@include('public.editorial-cards',['cards'=>$topicReviews])</section>
@endif
@foreach([['Buying & Selection Guides',$topicGuides],['Compare the Options',$topicComparisons]] as [$heading,$cards])@if($cards->isNotEmpty())<section class="rp-section"><div class="rp-section-heading"><h2>{{ $heading }}</h2></div>
@include('public.editorial-cards')</section>
@endif
@endforeach
@endif
<article class="rp-article">
@if($article&&$path==='/dogs/leashes')<section id="crag-research" class="rp-research-note">
@foreach($article->blocks as $index=>$block)@if($block->type==='h2'&&str_contains($block->text??'','Crag'))<div><h2>{{ $block->text }}</h2><p>{{ $article->blocks[$index+1]->text??'' }}</p></div>
@endif
@endforeach</section>
@endif
@if($article)@include('public.source-body')@else<p class="preserve-lines">{{ $surface['body'] ?: $surface['description'] }}</p>
@endif</article>
@if($isTopic)<section class="rp-section"><div class="rp-section-heading"><h2>Related Categories</h2></div><div class="rp-topic-grid">
@foreach($topics->filter(fn($t)=>$t['species']===($article?->species??explode('/',$path)[1])&&$t['id']!==$article?->id) as $topic)@include('public.topic',['topicPath'=>$topic['path'],'topicTitle'=>explode(':',$topic['title'])[0]])@endforeach</div></section>
@endif
@endif
@endsection
