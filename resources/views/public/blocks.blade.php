<div class="prose">
@foreach($blocks as $block)@switch($block->type)
@case('h2')<h2>{{ $block->text??'' }}</h2>
@break
@case('h3')<h3>{{ $block->text??'' }}</h3>
@break
@case('paragraph')<p class="preserve-lines">{{ $block->text??'' }}</p>
@break
@case('list')<ul>
@foreach($block->items??[] as $item)<li>{{ $item }}</li>
@endforeach</ul>
@break
@case('quote')<blockquote>{{ $block->text??'' }}</blockquote>
@break
@case('callout')<aside class="answer-block">{{ $block->text??'' }}</aside>
@break
@case('table')<div class="table-scroll" tabindex="0" role="region" aria-label="Scrollable article table"><table><tbody>
@foreach($block->rows??[] as $row)<tr>
@foreach($row as $cell)@if($loop->parent->first)<th scope="col">{{ $cell }}</th>
@else<td>{{ $cell }}</td>
@endif
@endforeach</tr>
@endforeach</tbody></table></div>
@break
@case('image')@php($image=$present->image($frame,$block->url??'','ARTICLE_BODY'))@if($image)<figure>@include('public.image',['imageUrl'=>$block->url,'imageAlt'=>$block->alt??'','imageWidth'=>900,'imageHeight'=>600,'imageSizes'=>'90vw'])<figcaption>{{ $image['caption'] ?: ($block->text??'') }}</figcaption></figure>
@endif
@break
@case('link')@if(!empty($block->url)&&$present->allowed($block->url,$frame)&&!$present->paid($block))<p><a href="{{ $block->url }}" @if(!empty($block->rel))rel="{{ implode(' ',array_intersect(preg_split('/\s+/',$block->rel),['sponsored','nofollow','noopener','noreferrer','ugc'])) }}"@endif>{{ $block->text??$block->url }}</a></p>
@endif
@break
@endswitch
@endforeach</div>
