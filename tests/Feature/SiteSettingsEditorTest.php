<?php

namespace Tests\Feature;

use App\Domain\Admin\RecordService;
use App\Livewire\Admin\RecordEditor;
use App\Models\AdminUser;
use App\Models\AuditLog;
use App\Models\Content;
use App\Models\SiteSetting;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class SiteSettingsEditorTest extends TestCase
{
    use DatabaseTransactions;

    public function test_owner_gets_structured_settings_and_homepage_controls_while_editors_are_denied(): void
    {
        $this->actingAs(AdminUser::factory()->owner()->create());
        $this->get('/admin/settings')->assertOk()->assertSee('Default SEO title')->assertSee('Social profiles (JSON object)');
        $this->get('/admin/homepage')->assertOk()->assertSee('Homepage sections')->assertSee('Choose existing hero media')->assertSee('Move section up');
        $this->actingAs(AdminUser::factory()->create())->get('/admin/settings')->assertForbidden();
        $this->get('/admin/homepage')->assertForbidden();
    }

    public function test_structured_setting_save_preserves_unknown_json_social_profiles_and_untouched_fields(): void
    {
        $this->actingAs(AdminUser::factory()->owner()->create());
        $site = SiteSetting::findOrFail('site');
        $value = $site->value;
        $value->migrationUnknown = (object) ['object' => new \stdClass, 'array' => []];
        $value->socialProfiles = (object) ['example' => 'https://example.com/profile'];
        $site->forceFill(['value' => $value])->save();
        $before = $site->fresh()->value;

        Livewire::test(RecordEditor::class, ['resource' => 'settings'])->set('structured.value.siteName', 'Migration test site')->call('save')->assertHasNoErrors()->assertSee('Saved.');

        $after = $site->fresh()->value;
        $this->assertSame('Migration test site', $after->siteName);
        $this->assertInstanceOf(\stdClass::class, $after->migrationUnknown->object);
        $this->assertSame([], $after->migrationUnknown->array);
        $this->assertSame(json_encode($before->socialProfiles), json_encode($after->socialProfiles));
        $this->assertSame($before->affiliateDisclosure, $after->affiliateDisclosure);
        $this->assertTrue(AuditLog::where('entity', 'settings')->where('entityId', 'site')->exists());
    }

    public function test_homepage_reorder_and_manual_choices_preserve_unknown_section_metadata(): void
    {
        $this->actingAs(AdminUser::factory()->owner()->create());
        $article = Content::factory()->create(['type' => 'REVIEW', 'status' => 'PUBLISHED']);
        $site = SiteSetting::findOrFail('site');
        $value = $site->value;
        $value->homepageSections = [(object) ['id' => 'reviews', 'title' => 'Existing reviews', 'enabled' => true, 'contentIds' => [], 'categoryIds' => [], 'extension' => (object) ['object' => new \stdClass, 'array' => []]], (object) ['id' => 'categories', 'title' => 'Topics', 'enabled' => true, 'contentIds' => [], 'categoryIds' => []]];
        $site->forceFill(['value' => $value])->save();

        Livewire::test(RecordEditor::class, ['resource' => 'homepage'])->set('homeSections.0.title', 'Chosen review articles')->set('homeSections.0.contentIds', [$article->id])->call('moveHomeSection', 0, 1)->call('save')->assertHasNoErrors();

        $sections = $site->fresh()->value->homepageSections;
        $this->assertSame('categories', $sections[0]->id);
        $this->assertSame('reviews', $sections[1]->id);
        $this->assertSame([$article->id], $sections[1]->contentIds);
        $this->assertSame('Chosen review articles', $sections[1]->title);
        $this->assertInstanceOf(\stdClass::class, $sections[1]->extension->object);
        $this->assertSame([], $sections[1]->extension->array);
    }

    public function test_invalid_settings_types_sections_and_destinations_do_not_change_data_or_audit_history(): void
    {
        $this->actingAs(AdminUser::factory()->owner()->create());
        $site = SiteSetting::findOrFail('site');
        $before = json_encode($site->value);
        $audits = AuditLog::count();
        foreach ([['demoMode' => 'false'], ['homepageSections' => 'invalid'], ['homepageSections' => [(object) ['id' => 'made-up', 'title' => 'Wrong', 'enabled' => true, 'contentIds' => [], 'categoryIds' => []]]], ['heroButtonUrl' => 'https://example.com/'], ['socialProfiles' => (object) ['unsafe' => 'javascript:alert(1)']]] as $invalid) {
            try {
                app(RecordService::class)->save('settings', 'site', ['value' => (object) $invalid, 'expectedUpdatedAt' => $site->getRawOriginal('updatedAt')]);
                $this->fail('Invalid settings accepted');
            } catch (ValidationException $e) {
                $this->assertNotEmpty($e->errors());
            }
            $this->assertSame($before, json_encode($site->fresh()->value));
            $this->assertSame($audits, AuditLog::count());
        }
    }
}
