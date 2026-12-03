@php($ctaDecision=$preview->cta($product))
@if($ctaDecision['status']==='CTA_READY')
<span class="affiliate-action"><span class="approved-affiliate-disclosure">{{ data_get($product,'commercialContext.disclosure.text') }}</span><a class="button affiliate" href="{{ '/go/'.rawurlencode($product['id']).'?'.http_build_query(['source'=>$path,'article'=>$c['id'],'placement'=>$placement??'private-preview',...(!empty($product['buttonText'])?['cta'=>$product['buttonText']]:[])]) }}" @if($product['openNewTab'])target="_blank"@endif rel="sponsored nofollow noopener">{{ $ctaDecision['text'] }} ↗</a></span>
@endif
