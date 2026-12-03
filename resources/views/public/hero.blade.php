<div class="rp-hero"><div><p class="rp-kicker">{{ $eyebrow }}</p><h1>{{ $heading }}</h1><p class="rp-lede">{{ $description }}</p></div>
@if($visual??null)@include('public.visual',['visualPath'=>$visual,'small'=>false])@endif</div>
