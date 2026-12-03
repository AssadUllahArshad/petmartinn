@if($cards->isNotEmpty())<div class="rp-grid">
@foreach($cards as $card)
@php($product=$card->products->first()?->product)@php($visualPath=data_get($product?->research,'featuredCategory')?:'/'.$card->species)@php($hero=$present->hero($frame,$card))@php($href=$frame['routePaths'][$card->id])
<article class="rp-card" data-card="{{ $card->type }}"><a href="{{ $href }}" aria-label="{{ $card->title }}">
@if($hero)@include('public.image',['imageUrl'=>$card->image,'imageAlt'=>$card->imageAlt ?: $hero['alt'],'imageWidth'=>480,'imageHeight'=>320])
@else@include('public.visual',['small'=>false])@endif</a><div class="rp-card-copy"><span class="rp-kicker">{{ $product?->brand?->name ?? ($card->type==='BLOG'?'Pet Journal':$card->species) }} · {{ $present->label($visualPath) }}</span><h3><a href="{{ $href }}">{{ $card->title }}</a></h3>
@if($card->type==='COMPARISON' && $card->products->count()===2)<p class="rp-pair">{{ $card->products->map(fn($r)=>$r->product->title)->join(' vs ') }}</p>
@endif<p>{{ $present->excerpt($card->excerpt,35) }}</p>
@if($hero)<small class="rp-status">Generated editorial context · not product photography</small>
@endif<a class="rp-read" href="{{ $href }}">{{ match($card->type){'REVIEW'=>'Read Review','COMPARISON'=>'Read Comparison','BLOG'=>'Read Article','PAGE'=>'Explore Topic',default=>'Read Guide'} }} <span aria-hidden="true">↗</span></a></div></article>
@endforeach</div>
@endif
