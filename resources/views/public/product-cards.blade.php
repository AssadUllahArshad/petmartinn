@if($cards->isEmpty())<p class="rp-status">No products match these filters.</p>
@else<div class="rp-grid">
@foreach($cards as $product)
@php($target=$present->target($product,$frame))@php($destination=$frame['pages']->first(fn($c)=>$frame['routePaths'][$c->id]===explode('#',$target)[0]))@php($photo=$present->photo($product))@php($context=$destination?$present->hero($frame,$destination):null)@php($family=str_contains($target,'/buying-guides/'))@php($held=str_contains($target,'#'))
<article class="rp-card" data-card="PRODUCT" data-product-id="{{ $product->id }}"><a href="{{ $target }}" aria-label="Explore {{ $product->title }}">
@if($photo)@include('public.image',['imageUrl'=>$photo,'imageAlt'=>$product->imageAlt ?: $product->title,'imageWidth'=>400,'imageHeight'=>260])
@elseif($context)@include('public.image',['imageUrl'=>$context['url'],'imageAlt'=>$context['alt'],'imageWidth'=>480,'imageHeight'=>320])
@else@include('public.visual',['visualPath'=>$present->category($product),'small'=>false])@endif</a><div class="rp-card-copy"><span class="rp-kicker">{{ $product->brand?->name }} · {{ $present->label($present->category($product)) }}</span><h3><a href="{{ $target }}">{{ $product->title }}</a></h3><p>{{ $present->excerpt(data_get($product->research,'shortSpecialty')?:$product->shortDescription,17) }}</p>
@if($context&&!$photo)<small class="rp-status">Generated editorial context · not product photography</small>
@endif<p class="rp-verdict">{{ $present->excerpt($destination?->excerpt ?: (data_get($product->research,'shortVerdict')?:$product->editorialSummary),28) }}</p><span class="rp-status">{{ $held?'Research note':($family?'Scoped family guide':'Research review') }}</span><a class="rp-read" href="{{ $target }}">{{ $held?'Read Research Note':($family?'Read Family Guide':'Read Review') }} ↗</a>
@include('public.cta',['purchaseProduct'=>$product,'compact'=>true,'articleId'=>null])</div></article>
@endforeach</div>
@endif
