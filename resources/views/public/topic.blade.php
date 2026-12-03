@if(in_array(explode('?',explode('#',$topicPath)[0])[0],$frame['paths'],true))<a class="rp-topic" href="{{ $topicPath }}">
@include('public.visual',['visualPath'=>$topicPath,'small'=>true])<span>{{ $topicTitle }}@include('public.icons.Sparkles',['size'=>15])</span></a>
@endif
