<section class="admin-card" aria-label="Alternative affiliate products">
<h3>Alternative affiliate products — separate destinations</h3>
<p>Alternatives never verify or replace the original reviewed product. Only verified, owner-approved and enabled alternatives appear on published review pages. Fields marked * are mandatory; verification fields become mandatory when verifying.</p>
@if($notice)<p role="status">{{ $notice }}</p>@endif
@foreach($alternatives as $alternative)
<div wire:key="alternative-{{ $alternative->id }}" data-alternative-record="{{ $alternative->id }}"><strong>{{ $alternative->title }}</strong> · {{ data_get($alternative->data,'verificationStatus') }} · {{ data_get($alternative->data,'ownerApproved') ? 'OWNER APPROVED' : 'NOT APPROVED' }} · {{ data_get($alternative->data,'enabled') ? 'ENABLED' : 'DISABLED' }}
<button type="button" wire:click="selectAlternative(@js($alternative->id))">Edit alternative</button>
@can('owner')@if(data_get($alternative->data,'enabled'))<button type="button" wire:click="disableAlternative(@js($alternative->id))" wire:loading.attr="disabled">Disable alternative CTA</button>@endif @endcan
</div>
@endforeach
<button type="button" wire:click="newAlternative">New alternative</button>
@if($productId==='master-product-catit-fluffy-bed')
<p class="notice">Historical bed-example record: Bedsure is a proposed alternative brand only; it does not identify or replace the current primary product. No exact Bedsure product, model, ASIN, affiliate URL or licensed image has been verified or selected.</p>
@can('owner')<button type="button" wire:click="proposeBedsure">Start Bedsure proposal (unverified)</button>@endcan
@endif
@error('alternative')<p role="alert">{{ $message }}</p>@enderror
<form wire:submit="saveAlternative" class="admin-form">
<fieldset @disabled(!$canEdit)><legend>{{ $alternativeId ? 'Edit separate alternative' : 'Propose a separate alternative' }}</legend>
@foreach(['name'=>'Alternative product name *','brand'=>'Brand (required to verify)','model'=>'Exact model number (required to verify)','asin'=>'ASIN (required with a URL or verification)','affiliateUrl'=>'Owner-supplied Amazon US affiliate URL (required to verify)','reason'=>'Reason for recommending this alternative (required to verify)','verificationReference'=>'Actual HTTPS product-verification source (required to verify)','verificationNote'=>'Verification notes and variant checked (required to verify)'] as $field=>$label)
<label wire:key="alternative-field-{{ $field }}" for="alternative-{{ $productId }}-{{ $field }}">{{ $label }}</label>
<input id="alternative-{{ $productId }}-{{ $field }}" wire:model.live.blur="form.{{ $field }}" @required($field==='name') @if(in_array($field,['affiliateUrl','verificationReference'])) type="url" @else type="text" @endif maxlength="{{ in_array($field,['affiliateUrl','verificationReference']) ? 4096 : (in_array($field,['reason','verificationNote']) ? 2000 : 240) }}">
@error('form.'.$field)<p role="alert">{{ $message }}</p>@enderror
@endforeach
<label>Product image (optional; use Media with permission, or leave imageless)<select wire:model.live="form.mediaId"><option value="">No image</option>@foreach($media as $asset)<option value="{{ $asset->id }}" wire:key="alternative-media-{{ $asset->id }}">{{ $asset->title ?: $asset->id }}</option>@endforeach</select></label>
@error('form.mediaId')<p role="alert">{{ $message }}</p>@enderror
<label>Image usage rights<select wire:model.live="form.imageRights"><option>UNRESOLVED</option><option>OWNER_OWNED</option><option>LICENSED</option></select></label>
@error('form.imageRights')<p role="alert">{{ $message }}</p>@enderror
<label>Image permission / license reference (HTTPS, required with an approved image)<input type="url" wire:model.live.blur="form.imageRightsReference"></label>
@error('form.imageRightsReference')<p role="alert">{{ $message }}</p>@enderror
<label>Image rights notes (identify this alternative image and actual permission; required with an approved image)<textarea wire:model.live.blur="form.imageRightsNotes"></textarea></label>
@error('form.imageRightsNotes')<p role="alert">{{ $message }}</p>@enderror
<label>Alternative verification status *<select wire:model.live="form.verificationStatus"><option>PENDING</option><option>OWNER_VERIFIED</option><option>REJECTED</option></select></label>
@error('form.verificationStatus')<p role="alert">{{ $message }}</p>@enderror
<label><input type="checkbox" wire:model="form.exactMatchChecked"> I checked this alternative’s exact brand, model, US ASIN, size/color/variant and source evidence. Any selected image depicts this alternative and has the recorded permission. This is not an exact match to the original reviewed product.</label>
@error('form.exactMatchChecked')<p role="alert">{{ $message }}</p>@enderror
<label><input type="checkbox" wire:model="form.ownerApproved"> I explicitly approve this separate alternative, recommendation and exact supplied affiliate URL for this review.</label>
@error('form.ownerApproved')<p role="alert">{{ $message }}</p>@enderror
<label><input type="checkbox" wire:model="form.enabled"> Enable this verified and approved alternative purchasing CTA.</label>
@error('form.enabled')<p role="alert">{{ $message }}</p>@enderror
<p>Fill product/evidence fields first, then verify and approve. Changed details reset local approval controls. Saved URL history remains in the audit log. No price or rating is assumed.</p>
<button type="submit" wire:loading.attr="disabled">Save alternative</button></fieldset></form>
</section>
