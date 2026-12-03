@if($alternatives->isNotEmpty())
<section class="purchase-panel" aria-label="Alternative Products on Amazon">
<h2>Alternative Products on Amazon</h2>
<p>These are separately recommended alternatives, not the original reviewed product or verified exact matches for it.</p>
<p class="purchase-disclosure">As an Amazon Associate, we earn from qualifying purchases.</p>
@foreach($alternatives as $alternative)
<article class="purchase-product" data-alternative-product="{{ $alternative->id }}">
<h3>{{ data_get($alternative->data,'name') }}</h3>
<p>{{ data_get($alternative->data,'brand') }} · Model {{ data_get($alternative->data,'model') }}</p>
@if(data_get($alternative->data,'mediaId'))<img src="{{ data_get($alternative->data,'imageUrl') }}" alt="{{ data_get($alternative->data,'name') }} — alternative product" loading="lazy" width="320" style="max-width:100%;height:auto">@endif
<p>{{ data_get($alternative->data,'reason') }}</p>
<a class="purchase-button" href="{{ route('affiliate.alternative.redirect', ['alternativeId'=>$alternative->id,'articleId'=>$article->id], false) }}" rel="sponsored nofollow noopener noreferrer" target="_blank">Check Alternative on Amazon</a>
<p class="purchase-note">See Amazon for this alternative’s current options and availability. This button does not purchase the original reviewed product.</p>
</article>
@endforeach
</section>
@endif
