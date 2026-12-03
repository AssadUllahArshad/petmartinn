<?php

namespace Tests\Feature;

use App\Domain\Admin\SiteSettings;
use App\Domain\Evidence\TruthPolicy;
use Tests\TestCase;

class PublicationSettingsTest extends TestCase
{
    public function test_read_time_legacy_aliases_defaults_and_custom_settings_match_source_without_rewriting_stored_values(): void
    {
        $vectors = json_decode(file_get_contents(base_path('tests/Fixtures/publication-settings-vectors.json')), false);
        foreach ($vectors as $index => $vector) {
            $original = json_encode($vector->args[0]);
            $actual = app(SiteSettings::class)->{$vector->fn}((array) $vector->args[0]);
            $this->assertSame(app(TruthPolicy::class)->canonical($vector->expected), app(TruthPolicy::class)->canonical($actual), 'Settings source vector '.$index);
            $this->assertSame($original, json_encode($vector->args[0]));
        }
    }
}
