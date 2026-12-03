@php($imagePath=is_string($imageUrl)?$present->localImage($imageUrl):null)
@php($local=$imagePath!==null&&preg_match('~\.(?:jpe?g|png|webp)$~i',$imageUrl))
@php($version=$local?substr(hash_file('sha256',$imagePath),0,16):null)
<img src="{{ $local?'/media/image?'.http_build_query(['src'=>$imageUrl,'w'=>$imageWidth<=480?'480':'1440','v'=>$version]):$imageUrl }}" @if($local)srcset="{{ implode(', ',array_map(fn($w)=>'/media/image?'.http_build_query(['src'=>$imageUrl,'w'=>$w,'v'=>$version]).' '.$w.'w',[320,480,768,1024,1440])) }}" sizes="{{ $imageSizes??'(max-width:760px) 94vw, 30vw' }}"@endif alt="{{ $imageAlt }}" width="{{ $imageWidth }}" height="{{ $imageHeight }}" loading="{{ $imageLoading??'lazy' }}">
