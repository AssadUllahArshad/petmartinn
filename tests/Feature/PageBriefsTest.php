<?php

namespace Tests\Feature;

use App\Domain\Evidence\TruthPolicy;
use App\Domain\PageBriefs\BriefEngine;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PageBriefsTest extends TestCase
{
    public function test_source_brief_generation_and_rejections_match(): void
    {
        $path = base_path('.runtime/page-brief-vectors.json');
        if (! is_file($path)) {
            $this->markTestSkipped('Private source brief fixtures absent');
        }
        $vectors = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        foreach ($vectors as $index => $vector) {
            try {
                $actual = app(BriefEngine::class)->{$vector['function']}(...$vector['args']);
                $this->assertFalse($vector['error'], 'Expected rejection '.$index);
                foreach ($vector['expected'] as $key => $value) {
                    $this->assertSame(app(TruthPolicy::class)->canonical($value), app(TruthPolicy::class)->canonical($actual[$key]), $index.' '.$key);
                }
            } catch (\InvalidArgumentException|ValidationException $e) {
                $this->assertTrue($vector['error'], $index.' '.$e->getMessage());
            }
        }
    }

    public function test_factual_audit_rejects_tampered_claims_cells_and_references(): void
    {
        $path = base_path('.runtime/page-brief-vectors.json');
        if (! is_file($path)) {
            $this->markTestSkipped('Private source brief fixtures absent');
        }
        $fixture = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR)[0];
        $input = $fixture['args'][0];
        $engine = app(BriefEngine::class);
        $brief = $engine->generateBrief($input);
        $this->assertTrue($engine->auditBriefFacts($brief, $input));
        $mutations = [
            fn (&$b) => $b['claims_allowed'][0]['claim'] = 'Unsupported superior performance',
            fn (&$b) => $b['claims_allowed'][0]['observation_ids'] = ['invented-observation'],
            fn (&$b) => $b['table_rows'][0]['cells'][0]['source_ids'] = ['unrelated-source'],
            fn (&$b) => $b['table_rows'][0]['cells'][0]['value'] = 'fabricated value',
            fn (&$b) => $b['quick_answer_claim_ids'][] = 'unknown-claim',
        ];
        foreach ($mutations as $mutate) {
            $copy = $brief;
            $mutate($copy);
            $this->assertFalse($engine->auditBriefFacts($copy, $input));
        }
        foreach ($brief['table_rows'] as $rowIndex => $row) {
            if ($row['cells'][0]['status'] === 'NOT VERIFIED') {
                $copy = $brief;
                $copy['table_rows'][$rowIndex]['cells'][0]['value'] = 0;
                $this->assertFalse($engine->auditBriefFacts($copy, $input));
                break;
            }
        }
        $changedSource = $input;
        $sourceId = $brief['claims_allowed'][0]['source_ids'][0];
        foreach ($changedSource['source_records'] as &$source) {
            if ($source['id'] === $sourceId) {
                $source['status'] = 'BLOCKED';
            }
        }
        unset($source);
        $this->assertFalse($engine->auditBriefFacts($brief, $changedSource));
        $this->assertFalse($brief['handoff']['content_generation_allowed']);
        $this->assertSame('BRIEF_BLOCKED', $brief['brief_status']);
    }
}
