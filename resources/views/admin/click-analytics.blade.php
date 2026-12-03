@extends('layouts.admin', ['title'=>'Affiliate click analytics'])
@section('content')
<div class="admin-heading"><div><span class="eyebrow">Affiliate reporting</span><h1>Affiliate click analytics</h1></div></div>
<form class="list-filters" method="get"><label>From<input name="from" type="date" value="{{ $start->format('Y-m-d') }}"></label><label>To<input name="to" type="date" value="{{ $to?->format('Y-m-d') }}"></label><label>Article type<select name="contentType"><option value="">All articles and legacy clicks</option>@foreach(['REVIEW','BEST_GUIDE','COMPARISON','BUYING_GUIDE'] as $option)<option value="{{ $option }}" @selected($type === $option)>{{ str_replace('_',' ',$option) }}</option>@endforeach</select></label><button class="button">Apply date range</button></form>
<div class="stats-grid"><article><span>Clicks in selected range</span><strong>{{ $count }}</strong></article></div>
<p class="notice">Local development/validation traffic — not business performance. These are tracked outbound clicks, not Amazon sales, conversions or earnings. Historic clicks without article IDs retain their source paths.</p>
<div class="admin-panels">
@foreach(['Top articles by affiliate clicks'=>[$articles,'contentTitle'],'Most clicked products'=>[$products,'productTitle'],'Most clicked brands'=>[$brands,'brandName']] as $heading=>[$rows,$field])
<section class="admin-panel"><h2>{{ $heading }}</h2>@forelse($rows as $row)<div class="data-row"><span>{{ $row->$field ?: 'Unassigned' }}</span><strong>{{ $row->total }}</strong></div>@empty<p>No clicks in this range.</p>@endforelse</section>
@endforeach
<section class="admin-panel"><h2>CTA performance by article</h2>@forelse($placements as $row)<div class="data-row"><span>{{ $row->contentTitle }} · {{ $row->ctaPlacement ?: 'Unspecified' }}</span><strong>{{ $row->total }} clicks</strong></div>@empty<p>No attributed clicks.</p>@endforelse</section>
<section class="admin-panel"><h2>Categories · latest 100 clicks</h2>@forelse($categories as $name=>$total)<div class="data-row"><span>{{ $name }}</span><strong>{{ $total }}</strong></div>@empty<p>No categories recorded.</p>@endforelse</section>
</div>
<div class="table-scroll"><table><thead><tr>@foreach(['Product','Time (UTC)','Source article / page','Merchant / CTA','Tracking label','CTA placement','Referrer host','Device','Campaign'] as $column)<th>{{ $column }}</th>@endforeach</tr></thead><tbody>
@forelse($recent as $click)<tr><td>{{ $click->productTitle }}</td><td>{{ $click->createdAt->utc()->format('Y-m-d\TH:i:s.v\Z') }}</td><td>{{ $click->contentTitle ?: ($click->sourcePage ?: '—') }}</td><td>{{ $click->merchant }} · {{ $click->ctaText ?: 'Legacy CTA' }}</td><td>{{ $click->trackingLabel ?: '—' }}</td><td>{{ $click->ctaPlacement ?: '—' }}</td><td>{{ $click->referrer ?: '—' }}</td><td>{{ $click->device }}</td><td>{{ $click->campaign ?: ($click->utmCampaign ?: '—') }}</td></tr>@empty<tr><td colspan="9">No clicks in this range.</td></tr>@endforelse
</tbody></table></div>
<section class="admin-panel"><h2>Alternative product clicks — separate from primary clicks</h2><p>Latest 100 alternative outbound events, not sales, conversions or earnings. Primary click totals above are unchanged.</p>
<div class="table-scroll"><table><thead><tr><th>Alternative</th><th>Reviewed product ID</th><th>Article</th><th>Time (UTC)</th></tr></thead><tbody>
@forelse($alternativeClicks as $event)<tr><td>{{ data_get($event->data,'alternativeName') }}</td><td>{{ data_get($event->data,'reviewedProductId') }}</td><td>{{ data_get($event->data,'articleTitle') }}</td><td>{{ data_get($event->data,'clickedAt') }}</td></tr>@empty<tr><td colspan="4">No alternative clicks recorded.</td></tr>@endforelse
</tbody></table></div></section>
@endsection
