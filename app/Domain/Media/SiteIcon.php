<?php

namespace App\Domain\Media;

use App\Models\Media;
use App\Models\SiteSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class SiteIcon
{
    public const FILES = ['favicon.ico' => 48, 'favicon.svg' => 512, 'favicon-32x32.png' => 32, 'favicon-48x48.png' => 48, 'apple-touch-icon.png' => 180, 'favicon-192x192.png' => 192, 'favicon-512x512.png' => 512];

    public function media(string $url): ?Media
    {
        if ($url === '') {
            return null;
        }

        return Media::where('url', $url)->where('width', '>=', 512)->where('width', '<=', 2000)->whereColumn('width', 'height')->whereIn('mimeType', ['image/png', 'image/jpeg', 'image/webp'])->first();
    }

    public function allowed(string $url): bool
    {
        return in_array($url, ['', '/icon.svg', '/favicon.svg', '/favicon.ico'], true) || $this->media($url) !== null;
    }

    public function links(): array
    {
        $media = $this->media((string) data_get(SiteSetting::find('site')?->value, 'favicon', ''));
        $version = $media ? hash('sha256', $media->url.'|'.$media->updatedAt?->format('c')) : hash_file('sha256', public_path('favicon.svg'));

        return collect(self::FILES)->mapWithKeys(fn ($size, $file) => [$file => ($media ? '/site-icon/' : '/').$file.'?v='.substr($version, 0, 16)])->all();
    }

    public function asset(string $file): array
    {
        abort_unless(array_key_exists($file, self::FILES), 404);
        $media = $this->media((string) data_get(SiteSetting::find('site')?->value, 'favicon', ''));
        $mime = $file === 'favicon.svg' ? 'image/svg+xml' : ($file === 'favicon.ico' ? 'image/vnd.microsoft.icon' : 'image/png');
        if (! $media) {
            return ['bytes' => file_get_contents(public_path($file)), 'mime' => $mime];
        }
        $key = 'site-icon:'.hash('sha256', $media->url.'|'.$media->updatedAt?->format('c')).':'.$file;
        $bytes = Cache::remember($key, 86400, function () use ($media, $file): string {
            $imageBytes = $this->source($media);
            $info = @getimagesizefromstring($imageBytes);
            abort_unless($info && $info[0] === $info[1] && $info[0] >= 512 && $info[0] <= 2000 && in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP], true), 422);
            $source = imagecreatefromstring($imageBytes);
            abort_unless($source, 422);
            try {
                if ($file === 'favicon.ico') {
                    return $this->ico([32 => $this->png($source, 32), 48 => $this->png($source, 48)]);
                }
                $png = $this->png($source, self::FILES[$file]);

                return $file === 'favicon.svg' ? '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 512 512"><image width="512" height="512" xlink:href="data:image/png;base64,'.base64_encode($png).'"/></svg>' : $png;
            } finally {
                imagedestroy($source);
            }
        });

        return compact('bytes', 'mime');
    }

    private function source(Media $media): string
    {
        abort_unless(preg_match('~^(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_.-]+\.(webp|png|jpe?g)$~D', $media->storageKey), 422);
        if (config('media.provider') === 'local') {
            abort_unless($media->url === '/uploads/'.$media->storageKey && Storage::disk('media')->exists($media->storageKey), 404);
            $bytes = Storage::disk('media')->get($media->storageKey);
        } else {
            $base = rtrim((string) config('media.supabase_url'), '/').'/storage/v1/object/public/'.rawurlencode((string) config('media.bucket')).'/';
            abort_unless(str_starts_with($base, 'https://') && $media->url === $base.$media->storageKey, 422);
            $response = Http::connectTimeout(3)->timeout(10)->withoutRedirecting()->get($media->url);
            abort_unless($response->successful(), 502);
            $bytes = $response->body();
        }
        abort_unless(strlen($bytes) <= 5 * 1024 * 1024, 422);

        return $bytes;
    }

    private function png(\GdImage $source, int $size): string
    {
        $image = imagecreatetruecolor($size, $size);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        imagecopyresampled($image, $source, 0, 0, 0, 0, $size, $size, imagesx($source), imagesy($source));
        ob_start();
        imagepng($image);
        $bytes = ob_get_clean();
        imagedestroy($image);

        return $bytes;
    }

    private function ico(array $images): string
    {
        $directory = pack('vvv', 0, 1, count($images));
        $offset = 6 + count($images) * 16;
        foreach ($images as $size => $bytes) {
            $directory .= pack('CCCCvvVV', $size, $size, 0, 0, 1, 32, strlen($bytes), $offset);
            $offset += strlen($bytes);
        }

        return $directory.implode('', $images);
    }
}
