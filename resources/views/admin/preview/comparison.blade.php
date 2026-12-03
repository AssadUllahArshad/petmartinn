@if(count($comparisonItems))
@php($columns=['Product'])
@foreach(['bestFor'=>'Best for','features'=>'Key feature','specifications'=>'Comparison details'] as $key=>$label)@if(collect($comparisonItems)->every(fn($p)=>!empty($p[$key])))@php($columns[]=$label)@endif @endforeach
@if(collect($comparisonItems)->every(fn($p)=>$p['ratingVerified']&&$p['rating']!==null))@php($columns[]='Verified customer rating')@endif
@if(collect($comparisonItems)->every(fn($p)=>$p['price']!==null))@php($columns[]='Price')@endif
@if(collect($comparisonItems)->every(fn($p)=>!empty($p['affiliateUrl'])))@php($columns[]='Merchant')@endif
@if(count($columns)>1)<div class="table-scroll editorial-comparison" tabindex="0" role="region" aria-label="Product comparison"><table><caption>Product comparison</caption><thead><tr>@foreach($columns as $column)<th scope="col">{{ $column }}</th>@endforeach</tr></thead><tbody>
@foreach($comparisonItems as $product)<tr>@foreach($columns as $column)@if($column==='Product')<th scope="row">{{ $product['title'] }}</th>@else<td data-label="{{ $column }}">@switch($column)
@case('Best for'){{ $product['bestFor'] }}@break
@case('Key feature'){{ $product['features'][0] }}@break
@case('Comparison details')<span class="preserve-lines">{{ $product['specifications'] }}</span>@break
@case('Verified customer rating'){{ $product['rating'] }}/5@break
@case('Price'){{ $preview->money($product['price'],$product['currency']) }}@break
@case('Merchant')@include('admin.preview.cta',['placement'=>'quick-comparison-'.$product['id']])@break
@endswitch</td>@endif @endforeach</tr>@endforeach
</tbody></table></div>@endif
@endif
