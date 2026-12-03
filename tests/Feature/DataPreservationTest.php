<?php

namespace Tests\Feature;

use App\Casts\JsonNull;
use App\Models\EvidenceSource;
use App\Models\UseCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DataPreservationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_root_json_null_and_sql_null_remain_distinct_in_mysql(): void
    {
        $case = UseCase::factory()->create(['decisionModel' => new JsonNull]);

        $this->assertInstanceOf(JsonNull::class, $case->fresh()->decisionModel);
        $this->assertSame('null', DB::table('UseCase')->where('id', $case->id)->value('decisionModel'));
        $case->decisionModel = null;
        $case->save();

        $this->assertNull($case->fresh()->decisionModel);
        $this->assertNull(DB::table('UseCase')->where('id', $case->id)->value('decisionModel'));
    }

    public function test_application_writes_keep_millisecond_timestamp_precision(): void
    {
        $this->travelTo(new \DateTimeImmutable('2026-11-28T12:34:56.789Z'));
        $author = EvidenceSource::factory()->create();

        $this->assertSame('2026-11-28 12:34:56.789', DB::table('EvidenceSource')->where('id', $author->id)->selectRaw('CAST(`createdAt` AS CHAR) AS value')->value('value'));
        $this->travelBack();
    }
}
