@php($bodyBlocks=$present->blocks($article,$frame))
@include('public.blocks',['blocks'=>array_slice($bodyBlocks,0,1)])
@if(!in_array($present->scope($article),['CATEGORY','SPECIES_HUB','TRUST_DRAFT','RESEARCH_METHOD'])&&$article->products->isNotEmpty())<section class="purchase-panel" aria-label="Product purchasing options">
@foreach($article->products->unique(fn($recommendation) => $recommendation->product->amazonAsin ?: $recommendation->productId) as $recommendation)
@php($effective=$recommendation->product->attributesToArray())@php($effective['primaryAffiliateUrl']=$recommendation->product->affiliateUrl)@php($override=collect($article->blocks)->first(fn($b)=>data_get($b,'type')==='product'&&data_get($b,'productId')===$recommendation->productId))
@foreach(['affiliateUrl','merchant','buttonText'] as $key)@if(isset($override->{$key}))@php($effective[$key]=$override->{$key})@endif
@endforeach
@include('public.cta',['purchaseProduct'=>$effective,'articleId'=>$article->id,'compact'=>false])@endforeach</section>
@endif
@include('public.alternatives', ['alternatives'=>$reviewAlternatives ?? collect()])
@php($hero=$present->hero($frame,$article))@if($path===$frame['routePaths'][$article->id]&&$hero)<figure class="rp-article-hero">@include('public.image',['imageUrl'=>$article->image,'imageAlt'=>$article->imageAlt ?: $hero['alt'],'imageWidth'=>1440,'imageHeight'=>960,'imageLoading'=>'eager','imageSizes'=>'(max-width:760px) 94vw, 960px'])<figcaption>{{ $hero['caption'] }}</figcaption></figure>
@endif
@include('public.blocks',['blocks'=>array_slice($bodyBlocks,1)])
@if($article->faqs->isNotEmpty())<section class="rp-article-faq"><h2>Questions and answers</h2>
@foreach($article->faqs as $faq)<div><h3>{{ $faq->question }}</h3><p>{{ $faq->answer }}</p></div>
@endforeach</section>
@endif
@if($article->sources->isNotEmpty())<section class="rp-sources"><h2>Sources</h2><ul>
@foreach($article->sources as $source)<li><a href="{{ $source->url }}" rel="noopener noreferrer">{{ $source->title }}</a>
@if($source->accessedAt) · Checked {{ $source->accessedAt->format('Y-m-d') }}@endif</li>
@endforeach</ul></section>
@endif
