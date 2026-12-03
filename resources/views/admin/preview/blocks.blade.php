@foreach($previewBlocks as $rawBlock)
@php($block=(object)$rawBlock)
@if($block->type==='product')
@php($row=collect($products)->first(fn($r)=>$r['product']['id']===($block->productId??null)))
@if($row)@include('admin.preview.recommendation',['product'=>$preview->override($row['product'],$block),'label'=>$block->label??null,'reason'=>$block->text??null,'quickVerdict'=>$block->quickVerdict??null,'placement'=>'recommendation-'.$loop->index])@endif
@elseif($block->type==='comparison')
@php($ids=array_values(array_unique($block->productIds??[])))
@php($comparisonItems=array_values(array_filter(array_map(fn($id)=>collect($products)->first(fn($r)=>$r['product']['id']===$id)['product']??null,$ids))))
@include('admin.preview.comparison')
@elseif($block->type==='link')
@php($href=$block->url??'')@php($rel=app(\App\Domain\SchemaAffiliate\LinkQualification::class)->qualifiedLinkRel((array)$block,array_column(array_column($products,'product'),'affiliateUrl')))
@if($href&&app(\App\Domain\Editorial\ContentBlocks::class)->safeUrl($href,true)&&!in_array('sponsored',preg_split('/\s+/',$rel??''),true))<p><a href="{{ $href }}" @if($rel)rel="{{ $rel }}"@endif>{{ ($block->text??'')?:$href }}</a></p>@endif
@else
@include('public.blocks',['blocks'=>[$block]])
@endif
@endforeach
