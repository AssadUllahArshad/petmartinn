<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Symfony\Component\HttpFoundation\Response;

class EditorialImageController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $src = $request->query('src');
        $width = $request->query('w');
        abort_unless(is_string($src) && is_string($width) && in_array($width, ['320', '480', '768', '1024', '1440'], true), 400);
        abort_unless(preg_match('~^/(uploads|images)/~', $src) && ! str_contains($src, '\\') && ! preg_match('/[\x00-\x1f\x7f?#]/', $src), 400);
        $path = realpath(public_path(ltrim($src, '/')));
        $allowed = false;
        foreach (['uploads', 'images'] as $directory) {
            $root = realpath(public_path($directory));
            if ($root && $path && str_starts_with($path, $root.DIRECTORY_SEPARATOR)) {
                $allowed = true;
            }
        }abort_unless($allowed && is_file($path), 404);
        abort_if(filesize($path) > 10000000, 413);
        $size = @getimagesize($path);
        abort_unless($size && in_array($size[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true), 415);
        abort_if($size[0] * $size[1] > 40000000, 413);
        $version = hash_file('sha256', $path);
        $key = hash('sha256', $version.':'.$width.':webp75');
        $cachePath = storage_path('app/image-cache/'.$key.'.webp');
        if (! is_file($cachePath)) {
            Cache::lock('image:'.$key, 30)->block(30, function () use ($path, $cachePath, $width) {
                if (is_file($cachePath)) {
                    return;
                }File::ensureDirectoryExists(dirname($cachePath));
                $image = new \Imagick;
                $image->setResourceLimit(\Imagick::RESOURCETYPE_MEMORY, 128 * 1024 * 1024);
                $image->setResourceLimit(\Imagick::RESOURCETYPE_MAP, 256 * 1024 * 1024);
                $image->readImage($path.'[0]');
                $image->autoOrient();
                $image->thumbnailImage((int) $width, 0, false, true);
                $image->stripImage();
                $image->setImageFormat('webp');
                $image->setImageCompressionQuality(75);
                $temp = $cachePath.'.'.bin2hex(random_bytes(8));
                try {
                    $image->writeImage($temp);
                    rename($temp, $cachePath);
                } finally {
                    $image->clear();
                    if (is_file($temp)) {
                        unlink($temp);
                    }
                }
            });
        }
        $etag = '"'.$key.'"';
        $cacheControl = $request->query('v') === substr($version, 0, 16) ? 'public, max-age=31536000, immutable' : 'public, max-age=3600';
        if ($request->header('If-None-Match') === $etag) {
            return response('', 304, ['ETag' => $etag, 'Cache-Control' => $cacheControl]);
        }

        return response()->file($cachePath, ['Content-Type' => 'image/webp', 'ETag' => $etag, 'Cache-Control' => $cacheControl, 'X-Content-Type-Options' => 'nosniff']);
    }
}
