@php
$slug=basename($visualPath);$icon=match($slug){'beds'=>'BedDouble','harnesses'=>'ShieldCheck','collars','leashes'=>'Link2','paw-protection'=>'Footprints','grooming'=>'Brush','car-safety','carriers'=>'Car','dental-care'=>'Smile','toys'=>str_starts_with($visualPath,'/cats')?'CircleDot':'Bone','food','treats'=>'Utensils','trees-scratchers'=>'TreePine','cats'=>'Cat','dogs'=>'Dog',default=>str_contains($slug,'litter')?'Box':'BookOpen'};$tone=in_array($slug,['beds','food','treats'])?'sand':(in_array($slug,['toys','trees-scratchers','paw-protection'])?'rose':'green');
@endphp
<div class="rp-visual {{ ($small ?? false) ? 'rp-visual-small ' : '' }}rp-tone-{{ $tone }}" data-visual="{{ $visualPath }}" aria-label="Illustrative category icon: {{ $present->label($visualPath) }}"><span class="rp-orbit"></span>
@include('public.icons.'.$icon,['size'=>($small??false)?30:55,'stroke'=>1.25])<span>{{ $present->label($visualPath) ?: 'Editorial research' }}</span></div>
