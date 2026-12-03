@php($decision=app(\App\Domain\Affiliate\AffiliatePolicy::class)->purchase($purchaseProduct,$frame['products']->all()))
@if($decision['active'] || !($compact??false))
<div class="{{ ($compact??false)?'purchase-compact':'purchase-product' }}" data-purchase-product="{{ data_get($purchaseProduct,'id') }}">
@if(!($compact??false))<p class="purchase-eyebrow">Explore your options</p><h2>{{ data_get($purchaseProduct,'title') }}</h2>
@endif
@if($decision['active'])<a class="purchase-button" href="{{ '/go/'.data_get($purchaseProduct,'id').'?'.http_build_query(['placement'=>($compact??false)?'product-card':'purchase-panel',...(!empty($articleId)?['article'=>$articleId]:[])]) }}" target="_blank" rel="sponsored noopener noreferrer">{{ $decision['merchant']==='Amazon'?'Check Price on Amazon':'View at '.$decision['merchant'] }}<span aria-hidden="true"> ↗</span></a><p class="purchase-note">{{ $decision['merchant']==='Amazon'?'Check Amazon for current price, options and availability.':'Check the merchant for current options and availability.' }}</p><p class="purchase-disclosure">{{ $decision['merchant']==='Amazon'?'As an Amazon Associate, we earn from qualifying purchases.':'We may earn a commission from qualifying purchases.' }}</p>
@else<p class="purchase-note">Explore the product details and buying considerations below.</p>
@endif</div>

@endif
