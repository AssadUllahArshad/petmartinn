<?php

namespace Tests\Feature;

use Illuminate\Support\Str;
use Tests\TestCase;

class EditorialImageTest extends TestCase
{
    public function test_local_image_is_resized_cached_and_served_with_a_versioned_etag(): void
    {
        $name = 'migration-image-test-'.Str::uuid().'.png';
        $relative = '/uploads/'.$name;
        $path = public_path(ltrim($relative, '/'));
        $image = imagecreatetruecolor(800, 600);
        imagepng($image, $path);
        $version = substr(hash_file('sha256', $path), 0, 16);
        $url = '/media/image?'.http_build_query(['src' => $relative, 'w' => '320', 'v' => $version]);
        try {
            $response = $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/webp')->assertHeader('Cache-Control', 'immutable, max-age=31536000, public');
            $file = $response->baseResponse->getFile()->getPathname();
            $size = getimagesize($file);
            $this->assertSame(320, $size[0]);
            $this->assertSame(240, $size[1]);
            $etag = $response->headers->get('ETag');
            $this->withHeader('If-None-Match', $etag)->get($url)->assertStatus(304);
            $this->assertSame(800, getimagesize($path)[0]);
            unlink($file);
        } finally {
            unlink($path);
        }
    }

    public function test_remote_sources_traversal_invalid_width_and_non_images_are_refused(): void
    {
        foreach ([['src' => 'https://127.0.0.1/private', 'w' => '320'], ['src' => '/uploads/../../.env', 'w' => '320'], ['src' => '/uploads/missing.png', 'w' => '1'], ['src' => '/uploads/missing.png', 'w' => '320']] as $input) {
            $response = $this->get('/media/image?'.http_build_query($input));
            $this->assertContains($response->status(), [400, 404]);
        }
    }
}
