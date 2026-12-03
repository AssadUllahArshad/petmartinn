<?php

namespace App\Domain\Media;

use App\Models\AuditLog;
use App\Models\Media;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MediaService
{
    public function upload(UploadedFile $file, string $alt): Media
    {
        Gate::authorize('editor');
        $metadata = @getimagesize($file->getRealPath());
        if (! $metadata || $file->getSize() > 5 * 1024 * 1024 || ! in_array($metadata[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true) || $metadata[0] * $metadata[1] > 40000000) {
            throw ValidationException::withMessages(['file' => 'Upload a decoded PNG, JPEG, or WebP under 5 MB and 40 megapixels.']);
        }
        $image = new \Imagick;
        try {
            $image->setResourceLimit(\Imagick::RESOURCETYPE_MEMORY, 128 * 1024 * 1024);
            $image->setResourceLimit(\Imagick::RESOURCETYPE_MAP, 256 * 1024 * 1024);
            $image->readImage($file->getRealPath().'[0]');
            $image->setIteratorIndex(0);
            $image->autoOrient();
            if ($image->getImageWidth() > 2000 || $image->getImageHeight() > 2000) {
                $image->thumbnailImage(2000, 2000, true);
            }
            $image->stripImage();
            $image->setImageFormat('webp');
            $image->setImageCompressionQuality(85);
            $bytes = $image->getImageBlob();
            $width = $image->getImageWidth();
            $height = $image->getImageHeight();
        } catch (\ImagickException) {
            throw ValidationException::withMessages(['file' => 'The image could not be safely decoded.']);
        } finally {
            $image->clear();
        }
        $key = Str::uuid().'.webp';
        $url = $this->store($key, $bytes);
        try {
            return DB::transaction(function () use ($file, $alt, $key, $url, $bytes, $width, $height) {
                $media = new Media;
                $media->forceFill(['filename' => mb_substr(basename($file->getClientOriginalName()), 0, 200), 'url' => $url, 'storageKey' => $key, 'mimeType' => 'image/webp', 'alt' => mb_substr($alt, 0, 500), 'title' => mb_substr(basename($file->getClientOriginalName()), 0, 200), 'width' => $width, 'height' => $height, 'bytes' => strlen($bytes)])->save();
                $this->audit('uploaded', $media->id);

                return $media;
            });
        } catch (\Throwable $exception) {
            $this->removeObject($key);
            throw $exception;
        }
    }

    public function update(string $id, array $data): Media
    {
        Gate::authorize('editor');
        Validator::make($data, ['alt' => 'present|string|max:1000', 'title' => 'present|string|max:1000', 'caption' => 'present|string|max:1000'])->validate();

        return DB::transaction(function () use ($id, $data) {
            $media = Media::lockForUpdate()->findOrFail($id);
            $media->forceFill(Arr::only($data, ['alt', 'title', 'caption']))->save();
            $this->audit('updated', $id);

            return $media;
        });
    }

    public function delete(string $id): void
    {
        Gate::authorize('editor');
        DB::transaction(function () use ($id) {
            $media = Media::lockForUpdate()->findOrFail($id);
            foreach (['Product', 'ProductImage', 'Content', 'Category', 'Brand', 'Author', 'SiteSetting', 'EditorialRecord'] as $table) {
                $columns = collect(json_decode(file_get_contents(database_path('schema/model-map.json')), true)[$table]['fields'])->pluck('name');
                foreach (DB::table($table)->orderBy($columns->contains('id') ? 'id' : 'key')->cursor() as $row) {
                    if (str_contains(json_encode($row, JSON_UNESCAPED_SLASHES), $media->url)) {
                        throw ValidationException::withMessages(['media' => 'This image is in use. Remove its references before deleting it.']);
                    }
                }
            }
            $this->removeObject($media->storageKey);
            $media->delete();
            $this->audit('deleted', $id);
        });
    }

    private function store(string $key, string $bytes): string
    {
        if (config('media.provider') === 'supabase') {
            $url = $this->base();
            $response = Http::connectTimeout(5)->timeout(20)->withHeaders(['Authorization' => 'Bearer '.config('media.supabase_key'), 'apikey' => config('media.supabase_key'), 'x-upsert' => 'false'])->withBody($bytes, 'image/webp')->post($url.'/'.$key);
            if (! $response->successful()) {
                throw new \RuntimeException('Storage upload failed.');
            }

            return rtrim(config('media.supabase_url'), '/').'/storage/v1/object/public/'.rawurlencode(config('media.bucket')).'/'.$key;
        }
        if (app()->isProduction()) {
            throw new \RuntimeException('Configure persistent media storage before production uploads.');
        }
        if (! Storage::disk('media')->put($key, $bytes)) {
            throw new \RuntimeException('Storage upload failed.');
        }

        return '/uploads/'.$key;
    }

    private function removeObject(string $key): void
    {
        if (! preg_match('/^[a-f0-9-]+\.(webp|png|jpg)$/D', $key)) {
            throw new \RuntimeException('Invalid storage key.');
        }
        if (config('media.provider') === 'supabase') {
            $response = Http::connectTimeout(5)->timeout(20)->withHeaders(['Authorization' => 'Bearer '.config('media.supabase_key'), 'apikey' => config('media.supabase_key')])->delete($this->base(), ['prefixes' => [$key]]);
            if (! $response->successful()) {
                throw new \RuntimeException('Storage deletion failed.');
            }

            return;
        }
        Storage::disk('media')->delete($key);
    }

    private function base(): string
    {
        if (! config('media.supabase_url') || ! config('media.supabase_key')) {
            throw new \RuntimeException('Storage is not configured.');
        }

        return rtrim(config('media.supabase_url'), '/').'/storage/v1/object/'.rawurlencode(config('media.bucket'));
    }

    private function audit(string $action, string $id): void
    {
        $audit = new AuditLog;
        $audit->forceFill(['adminId' => Auth::id(), 'action' => $action, 'entity' => 'media', 'entityId' => $id])->save();
    }
}
