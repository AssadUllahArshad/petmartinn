<div class="affiliate-workspace">
<h1>Affiliate verification</h1>
<button wire:click="export">Export exact affiliate URLs (CSV)</button>
@can('owner')<details class="admin-card"><summary>Bulk affiliate import</summary><p>Required columns: productId,affiliateUrl. Replacements require replacementApproved=true. Tracking changes require trackingChangeApproved=true. Exact product IDs only.</p><textarea wire:model.live.debounce.300ms="csv" rows="6" aria-label="Affiliate CSV"></textarea><button wire:click="inspectImport">Preview import</button>@error('csv')<p role="alert">{{ $message }}</p>@enderror
@if($preview)<p>{{ count($preview) }} destinations:</p>@foreach($preview as $row)<p style="overflow-wrap:anywhere">{{ $row['productId'] }} → {{ $row['entry']['affiliateUrl'] ?: '(clear)' }}</p>@endforeach<button wire:click="import" wire:loading.attr="disabled">Import reviewed destinations</button>@endif</details>@endcan
<p>{{ $data['total'] }} real products · {{ $data['withLinks'] }} saved links · {{ $data['activeCtas'] }} active purchasing CTAs. Availability is not verified.</p>
@if($notice)<p role="status">{{ $notice }}</p>@endif
<div class="admin-form-grid"><label>Search<input wire:model.live.debounce.300ms="search" type="search"></label><label>Verification queue<select wire:model.live="queue"><option value="">All products</option>@foreach(['WRONG_PRODUCT','WRONG_VARIANT','SUSPECTED_CONFLICT','VERIFICATION_PENDING','OWNER_VERIFIED','OWNER_AUTHORIZED','CATALOG_CORROBORATED'] as $state)<option>{{ $state }}</option>@endforeach</select></label></div>
@if($selected)
<section class="admin-card"><h2>{{ $selected['title'] }}</h2><p>{{ $selected['brand'] }} · {{ $selected['model'] }} · {{ $selected['mapping']['state'] }}</p>
<p>Saved destination: <code style="overflow-wrap:anywhere">{{ $selected['affiliateUrl'] ?: 'Missing' }}</code></p>
<nav aria-label="Affiliate inspection"><button type="button" data-copy-text="{{ $selected['affiliateUrl'] }}">Copy stored URL</button>@if($selected['amazonAsin'])<button type="button" data-copy-text="{{ $selected['amazonAsin'] }}">Copy saved ASIN</button>@endif @if(app(\App\Domain\Affiliate\AffiliatePolicy::class)->valid($selected['affiliateUrl'],$selected['purchase']['merchant']))<a href="{{ $selected['affiliateUrl'] }}" target="_blank" rel="noopener noreferrer sponsored nofollow">Inspect exact saved destination ↗</a>@endif <span data-copy-status role="status" aria-live="polite"></span></nav>
@php($mappingEvidence=$selected['mapping']['evidence'])
@foreach(['manufacturerReferences'=>'Manufacturer references','supportingVerificationSources'=>'Supporting verification sources'] as $key=>$heading)
@if(data_get($mappingEvidence,$key))<h3>{{ $heading }}</h3><ul>@foreach(data_get($mappingEvidence,$key,[]) as $reference)@if(app(\App\Domain\Editorial\ContentBlocks::class)->safeUrl(data_get($reference,'url','')))<li><a href="{{ data_get($reference,'url') }}" target="_blank" rel="noopener noreferrer">{{ data_get($reference,'label') ?: data_get($reference,'url') }}</a> {{ data_get($reference,'state') ?: data_get($reference,'basis') }}</li>@endif @endforeach</ul>@endif
@endforeach
<p role="status">Purchasing safety: {{ $selected['purchase']['state'] }}. Owner bulk authorization is accepted for aligned destinations. Only unresolved identity conflicts remain held; saved URLs and historical clicks are retained.</p>
<p>Inspect the saved Amazon destination and manufacturer reference, then record the observed title, model/variant, source and decision note below. The recorded bulk authorization needs no repeat approval. Use OWNER_VERIFIED only when recording a new individual inspection; clear Hold purchasing CTA only when intentionally enabling it. A replacement needs separate approval. Access restrictions alone do not prove a mismatch.</p>
@if($selected['duplicateMapping'])<p>{{ $selected['purchase']['match']==='OWNER_AUTHORIZED' ? 'Shared ASIN: this record is covered by the recorded bulk authorization. Other unresolved records remain independent.' : 'Shared ASIN: resolve this product independently. An aligned record can be released without approving the other product.' }}</p>@endif
@foreach($selected['purchase']['reasons'] as $reason)<p>{{ $reason }}</p>@endforeach
@if($selected['reviewPath'])<a href="{{ $selected['reviewPath'] }}" target="_blank" rel="noopener">Read coverage</a>@endif
@foreach($selected['mapping']['proposedCandidates'] as $proposal)<details><summary>Historical proposed candidate — never automatically selected</summary><pre style="white-space:pre-wrap;overflow-wrap:anywhere">{{ json_encode($proposal,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES) }}</pre></details>@endforeach
@if($selected['mapping']['evidence'])<details><summary>Historical mapping evidence — prior audit scope</summary><pre style="white-space:pre-wrap;overflow-wrap:anywhere">{{ json_encode($selected['mapping']['evidence'],JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES) }}</pre></details>@endif
@can('owner')
<details><summary>Merchant, ASIN and CTA entry</summary><form wire:submit="saveEntry" class="admin-form"><label>Merchant *<input wire:model="merchant" required></label>@error('merchant')<p role="alert">{{ $message }}</p>@enderror<label>Saved ASIN<input wire:model="amazonAsin" maxlength="10"></label>@error('amazonAsin')<p role="alert">{{ $message }}</p>@enderror<label>CTA label *<input wire:model="buttonText" maxlength="120" required></label>@error('buttonText')<p role="alert">{{ $message }}</p>@enderror<p>Exact destination and hold/approval controls are shared with the verification form below.</p><label><input type="checkbox" wire:model="matchConfirmed"> I checked that this exact saved URL matches this product, model and variant. Known conflicts require the full verification form below; this checkbox alone cannot resolve them.</label><button type="submit" wire:loading.attr="disabled">Save affiliate entry</button></form></details>
<form wire:submit="save" class="admin-form">
<p>Fields marked * are mandatory. Observed title, variant, evidence and attestation are required only for OWNER_VERIFIED. A hold needs no replacement URL or verification claims.</p>
@error('affiliate')<p role="alert">{{ $message }}</p>@enderror
<label>Exact destination URL (leave the saved URL unchanged to hold)<textarea wire:model="affiliateUrl" rows="3" spellcheck="false"></textarea></label>
@error('affiliateUrl')<p role="alert">{{ $message }}</p>@enderror
<label><input type="checkbox" wire:model="disabled"> Hold purchasing CTA</label>
@error('disabled')<p role="alert">{{ $message }}</p>@enderror
<button type="button" wire:click="holdCurrent" wire:loading.attr="disabled">Hold current CTA without replacement</button>
<label>Verification decision *<select wire:model.live="verification.state">@foreach(['VERIFICATION_PENDING','OWNER_VERIFIED','WRONG_PRODUCT','WRONG_VARIANT','SUSPECTED_CONFLICT'] as $state)<option>{{ $state }}</option>@endforeach</select></label>
@error('verification.state')<p role="alert">{{ $message }}</p>@enderror
@foreach(['destinationTitle'=>'Observed destination title','checkedVariant'=>'Checked variant, size and model','evidenceUrl'=>'HTTPS evidence reference'] as $key=>$label)
<label>{{ $label }} {{ $verification['state']==='OWNER_VERIFIED' ? '* required to verify' : '(optional while held)' }}<input wire:model="verification.{{ $key }}" @if($key==='evidenceUrl') type="url" @endif></label>
@error('verification.'.$key)<p role="alert">{{ $message }}</p>@enderror
@endforeach
<p>Decision-note templates — replace bracketed prompts with real observations; a template is not evidence.</p>
<button type="button" wire:click="decisionTemplate('WRONG_PRODUCT')">Wrong product note template</button><button type="button" wire:click="decisionTemplate('WRONG_VARIANT')">Wrong variant note template</button><button type="button" wire:click="decisionTemplate('UNAVAILABLE')">Unavailable listing note template</button>
<label>Decision note * (required when saving verification)<textarea wire:model="verification.note"></textarea></label>
@error('verification.note')<p role="alert">{{ $message }}</p>@enderror
<label><input type="checkbox" wire:model="verification.exactMatchChecked"> I checked the exact brand, model and variant against the destination. * required for OWNER_VERIFIED</label>
@error('verification.exactMatchChecked')<p role="alert">{{ $message }}</p>@enderror
<label><input type="checkbox" wire:model="replacementApproved"> Approve replacing or clearing the saved URL.</label>
@error('replacementApproved')<p role="alert">{{ $message }}</p>@enderror
<label><input type="checkbox" wire:model="trackingChangeApproved"> Approve changing tracking parameters.</label>
@error('trackingChangeApproved')<p role="alert">{{ $message }}</p>@enderror
<button type="submit" wire:loading.attr="disabled">Save verification</button><button type="button" wire:click="saveAndNext" wire:loading.attr="disabled">Save and proceed</button></form>
@endcan
<livewire:admin.alternative-products :product-id="$selected['id']" :key="'alternative-editor-'.$selected['id']" />
<details><summary>Verification history ({{ count($selected['mapping']['history']) }})</summary>@foreach(array_reverse($selected['mapping']['history']) as $entry)<pre style="white-space:pre-wrap;overflow-wrap:anywhere">{{ json_encode($entry,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES) }}</pre>@endforeach</details>
</section>
@endif
<div class="admin-table-wrap"><table class="admin-table"><thead><tr><th>Product</th><th>Mapping</th><th>CTA</th><th></th></tr></thead><tbody>
@foreach($rows as $row)<tr wire:key="affiliate-{{ $row['id'] }}"><td>{{ $row['title'] }}<br><small>{{ $row['brand'] }}</small></td><td>{{ $row['mapping']['state'] }}</td><td>{{ $row['purchase']['state'] }}</td><td><button wire:click="select(@js($row['id']))">Review</button></td></tr>@endforeach
</tbody></table></div>
</div>
