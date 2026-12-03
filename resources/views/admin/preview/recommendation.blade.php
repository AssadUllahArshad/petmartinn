@php($photo=app(\App\Domain\Frontend\MediaPolicy::class)->productPhoto($product))
<section id="recommendation-{{ $product['id'] }}" class="editorial-recommendation" aria-label="{{ !empty($label)?$label.': ':'' }}{{ $product['title'] }}">
<div class="recommendation-photo">@if($photo)@include('public.image',['imageUrl'=>$photo,'imageAlt'=>$product['imageAlt']?:$product['title'],'imageWidth'=>480,'imageHeight'=>400,'imageSizes'=>'90vw'])@endif</div>
<div class="recommendation-copy">@if(!empty($label))<span class="award-label">{{ $label }}</span>@endif<span class="eyebrow">{{ data_get($product,'brand.name') }}</span><h3>{{ $product['title'] }}</h3>
@if(!empty($quickVerdict))<p><strong>Quick verdict: </strong>{{ $quickVerdict }}</p>@endif
@if(!empty($reason))<p><strong>Why we chose it: </strong>{{ $reason }}</p>@endif
@if($product['editorialSummary']?:$product['shortDescription'])<p>{{ $product['editorialSummary']?:$product['shortDescription'] }}</p>@endif
@foreach(['bestFor'=>'Best for','notIdealFor'=>'Not ideal for'] as $key=>$heading)@if($product[$key])<p><strong>{{ $heading }}: </strong>{{ $product[$key] }}</p>@endif @endforeach
@if($product['features'])<h4>Why This Product Stands Out</h4><ul>@foreach($product['features'] as $value)<li>{{ $value }}</li>@endforeach</ul>@endif
<div class="two-col">@foreach(['pros'=>'Pros','cons'=>'Cons'] as $key=>$heading)@if($product[$key])<div><h4>{{ $heading }}</h4><ul>@foreach($product[$key] as $value)<li>{{ $value }}</li>@endforeach</ul></div>@endif @endforeach</div>
@foreach(['valueNotes'=>'Value notes','specifications'=>'Specifications','ourTake'=>'Our take'] as $key=>$heading)@if($product[$key])<p class="preserve-lines"><strong>{{ $heading }}: </strong>{{ $product[$key] }}</p>@endif @endforeach
@if($product['ratingVerified']&&$product['rating']!==null)<p>Verified customer rating: {{ number_format((float)$product['rating'],1) }}/5 @if($product['reviewCount']!==null) ({{ number_format($product['reviewCount']) }} reviews)@endif</p>@endif
@if($product['price']!==null)<p>Listed price: {{ $preview->money($product['price'],$product['currency']) }}@if($product['priceVerifiedAt'])<small> · verified {{ substr($product['priceVerifiedAt'],0,10) }}</small>@endif</p>@endif
@include('admin.preview.cta',['product'=>$product])
</div></section>
