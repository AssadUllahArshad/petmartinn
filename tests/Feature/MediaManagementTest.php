<?php

namespace Tests\Feature;

use App\Domain\Media\MediaService;
use App\Models\AdminUser;
use App\Models\Content;
use App\Models\Media;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MediaManagementTest extends TestCase
{
    use DatabaseTransactions;

    public function test_image_upload_is_reencoded_resized_and_metadata_can_be_edited(): void
    {
        Storage::fake('media');
        $this->actingAs(AdminUser::factory()->create());
        $response = $this->post('/api/media', ['file' => UploadedFile::fake()->image('camera.png', 2400, 1200), 'alt' => 'Descriptive alternative text'])->assertOk();
        $media = Media::findOrFail($response->json('id'));
        $this->assertSame('image/webp', $media->mimeType);
        $this->assertSame(2000, $media->width);
        $this->assertSame(1000, $media->height);
        Storage::disk('media')->assertExists($media->storageKey);
        $this->patchJson('/api/media', ['id' => $media->id, 'alt' => 'Changed alt', 'title' => 'Photo title', 'caption' => 'Photo caption'])->assertOk();
        $this->assertDatabaseHas('Media', ['id' => $media->id, 'alt' => 'Changed alt']);
        $this->deleteJson('/api/media', ['id' => $media->id])->assertOk();
        $this->assertDatabaseMissing('Media', ['id' => $media->id]);
        Storage::disk('media')->assertMissing($media->storageKey);
    }

    public function test_active_formats_and_referenced_media_cannot_be_deleted(): void
    {
        Storage::fake('media');
        $this->actingAs(AdminUser::factory()->create());
        $this->postJson('/api/media', ['file' => UploadedFile::fake()->createWithContent('payload.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>')])->assertStatus(422);
        $media = app(MediaService::class)->upload(UploadedFile::fake()->image('used.png'), 'Used image');
        Content::factory()->create(['image' => $media->url]);
        $this->deleteJson('/api/media', ['id' => $media->id])->assertStatus(422);
        $this->assertDatabaseHas('Media', ['id' => $media->id]);
        Storage::disk('media')->assertExists($media->storageKey);
    }

    public function test_guests_cannot_upload_and_large_or_broken_images_are_rejected(): void
    {
        $this->post('/api/media', ['file' => UploadedFile::fake()->image('guest.png')])->assertStatus(401);
        $this->actingAs(AdminUser::factory()->create());
        $this->postJson('/api/media', ['file' => UploadedFile::fake()->create('too-large.png', 6000, 'image/png')])->assertStatus(422);
        $this->postJson('/api/media', ['file' => UploadedFile::fake()->createWithContent('broken.png', 'not a decoded image')])->assertStatus(422);
    }
}
