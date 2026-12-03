<?php

namespace Tests\Feature;

use App\Domain\Media\SiteIcon;
use App\Livewire\Admin\RecordEditor;
use App\Models\AdminUser;
use App\Models\Media;
use App\Models\SiteSetting;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class SiteIconTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('petsmartinn_laravel_test', DB::selectOne('select current_database() as name')->name);
    }

    public function test_original_artwork_and_all_sizes_are_present_and_publicly_crawlable(): void
    {
        $this->assertSame(file_get_contents(base_path('../app/icon.svg')), file_get_contents(public_path('favicon.svg')));
        $this->assertSame(file_get_contents(public_path('icon.svg')), file_get_contents(public_path('favicon.svg')));
        $ico = file_get_contents(public_path('favicon.ico'));
        $this->assertSame(['reserved' => 0, 'type' => 1, 'count' => 2], unpack('vreserved/vtype/vcount', substr($ico, 0, 6)));
        foreach (SiteIcon::FILES as $file => $size) {
            $response = $this->get('/site-icon/'.$file)->assertOk();
            $this->assertNull($response->headers->get('X-Robots-Tag'));
            if (str_ends_with($file, '.png')) {
                $info = getimagesize(public_path($file));
                $this->assertSame([$size, $size], [$info[0], $info[1]]);
                $response->assertHeader('Content-Type', 'image/png');
            }
        }
        $this->get('/robots.txt')->assertOk()->assertDontSee('Disallow: /favicon')->assertDontSee('Disallow: /site-icon');
        $this->get('/site-icon/not-an-icon.png')->assertNotFound()->assertSee('/favicon.svg?v=', false);
    }

    public function test_shared_icons_are_in_public_admin_and_login_heads_without_changing_settings(): void
    {
        $before = SiteSetting::findOrFail('site')->getRawOriginal();
        foreach (['/', '/reviews', '/admin/login'] as $url) {
            $this->get($url)->assertOk()->assertSee('rel="apple-touch-icon"', false)->assertSee('/favicon.svg?v=', false)->assertSee('sizes="512x512"', false);
        }
        $this->actingAs(AdminUser::factory()->owner()->create())->get('/admin')->assertOk()->assertSee('/favicon.svg?v=', false);
        $this->assertSame($before, SiteSetting::findOrFail('site')->getRawOriginal());
    }

    public function test_owner_can_upload_and_save_icon_with_consistent_derived_formats_and_other_settings_preserved(): void
    {
        Storage::fake('media');
        config(['media.provider' => 'local']);
        $before = json_decode(json_encode(SiteSetting::findOrFail('site')->value), true);
        $owner = AdminUser::factory()->owner()->create();
        $component = Livewire::actingAs($owner)->test(RecordEditor::class, ['resource' => 'settings'])
            ->assertSee('Branding')->assertSee('Site Icon / Favicon')
            ->set('siteIconUpload', UploadedFile::fake()->image('site-icon.png', 512, 512))
            ->call('uploadSiteIcon')->assertHasNoErrors();
        $url = $component->get('structured.value.favicon');
        $this->assertSame($before, json_decode(json_encode(SiteSetting::findOrFail('site')->value), true));
        $component->call('save')->assertHasNoErrors();
        $after = json_decode(json_encode(SiteSetting::findOrFail('site')->value), true);
        $this->assertSame($url, $after['favicon']);
        unset($before['favicon'], $after['favicon']);
        $this->assertSame($before, $after);
        $this->assertDatabaseHas('Media', ['url' => $url, 'width' => 512, 'height' => 512]);
        foreach (SiteIcon::FILES as $file => $size) {
            $response = $this->get('/site-icon/'.$file)->assertOk();
            if (str_ends_with($file, '.png')) {
                $info = getimagesizefromstring($response->getContent());
                $this->assertSame([$size, $size], [$info[0], $info[1]]);
            }
        }
        $this->get('/admin/login')->assertOk()->assertSee('/site-icon/favicon.svg?v=', false);
        $svg = $this->get('/site-icon/favicon.svg')->getContent();
        $this->assertStringContainsString('data:image/png;base64,', $svg);
        $this->assertStringNotContainsString('<script', $svg);
    }

    public function test_invalid_upload_and_unsafe_setting_are_rejected_and_editor_cannot_upload(): void
    {
        Storage::fake('media');
        $owner = AdminUser::factory()->owner()->create();
        $count = Media::count();
        Livewire::actingAs($owner)->test(RecordEditor::class, ['resource' => 'settings'])
            ->set('siteIconUpload', UploadedFile::fake()->image('small.png', 48, 48))->call('uploadSiteIcon')->assertHasErrors('siteIconUpload');
        Livewire::actingAs($owner)->test(RecordEditor::class, ['resource' => 'settings'])
            ->set('structured.value.favicon', 'http://127.0.0.1/private.png')->call('save')->assertHasErrors();
        Livewire::actingAs(AdminUser::factory()->create())->test(RecordEditor::class, ['resource' => 'settings'])->assertForbidden();
        $this->assertSame($count, Media::count());
        Http::assertNothingSent();
    }
}
