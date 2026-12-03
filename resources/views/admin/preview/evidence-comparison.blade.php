@if(count($evidenceProducts)>1)
@php($attributeMaps=[])
@foreach($evidenceProducts as $product)
@php($attributes=[])
@foreach(explode("\n",data_get($product,'research.comparisonAttributes','')) as $line)
@php($position=strpos($line,':'))
@if($position!==false&&$position>0)@php($attributes[strtolower(trim(substr($line,0,$position)))]=trim(substr($line,$position+1)))@endif
@endforeach
@php($attributeMaps[]=$attributes)
@endforeach
@php($keys=array_slice(array_values(array_filter(array_values(array_unique(array_merge(...array_map('array_keys',$attributeMaps)))),fn($key)=>collect($attributeMaps)->every(fn($map)=>!empty($map[$key])))),0,30))
<div class="table-scroll editorial-comparison" tabindex="0" role="region" aria-label="Verified comparison attributes"><table><caption>Verified comparison attributes</caption><thead><tr><th scope="col">Feature</th>@foreach($evidenceProducts as $product)<th scope="col">{{ $product['title'] }}</th>@endforeach</tr></thead><tbody>
<tr><th scope="row">Best for</th>@foreach($evidenceProducts as $product)<td>{{ $product['bestFor'] }}</td>@endforeach</tr>
@foreach($keys as $key)<tr><th scope="row">{{ $key }}</th>@foreach($attributeMaps as $map)<td>{{ $map[$key] }}</td>@endforeach</tr>@endforeach
</tbody></table></div>
@endif
