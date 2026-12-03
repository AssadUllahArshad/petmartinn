<?php

namespace Tests\Feature;

use App\Domain\Editorial\ClusterPolicy;
use App\Domain\Editorial\ClusterWorkspace;
use App\Livewire\Admin\RecordEditor;
use App\Models\AdminUser;
use App\Models\Content;
use App\Models\ContentCluster;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Tests\TestCase;

class ClusterWorkspaceTest extends TestCase
{
    use DatabaseTransactions;

    public function test_progress_and_prioritized_suggestions_match_preserved_source_vectors(): void
    {
        foreach (json_decode(file_get_contents(base_path('tests/Fixtures/cluster-vectors.json')), true) as $index => $vector) {
            $method = $vector['fn'] === 'clusterProgress' ? 'progress' : 'suggestions';
            $this->assertSame($vector['expected'], app(ClusterPolicy::class)->{$method}(...$vector['args']), 'Source cluster vector '.$index);
        }
    }

    public function test_editor_planning_is_read_only_and_suggestions_require_an_explicit_save(): void
    {
        $this->actingAs(AdminUser::factory()->owner()->create());
        $cluster = ContentCluster::forceCreate(['name' => 'Synthetic planning cluster', 'slug' => 'synthetic-planning-cluster', 'primaryTopic' => 'Planning', 'targets' => (object) ['supporting' => 1]]);
        $pillar = Content::factory()->create(['title' => 'Synthetic pillar', 'clusterId' => $cluster->id, 'status' => 'PUBLISHED']);
        $support = Content::factory()->create(['title' => 'Synthetic support', 'clusterId' => $cluster->id]);
        $cluster->forceFill(['pillarId' => $pillar->id])->save();
        $originalVersion = $cluster->fresh()->getRawOriginal('updatedAt');
        $planning = app(ClusterWorkspace::class)->editor('clusters', $cluster->id, []);
        $this->assertSame(67, $planning['progress']['percent']);
        Livewire::test(RecordEditor::class, ['resource' => 'clusters', 'id' => $cluster->id])->set('tab', 'Research')->assertSee('Cluster planning progress')->assertSee('67%');
        Livewire::test(RecordEditor::class, ['resource' => 'blog', 'id' => $support->id])->set('tab', 'Relationships')->assertSee('Suggested internal links')->assertSee('Synthetic pillar')->assertSee('Cluster pillar');
        $this->assertSame($originalVersion, $cluster->fresh()->getRawOriginal('updatedAt'));
        $this->assertSame('DRAFT', $support->fresh()->status);
        $this->assertSame(0, $support->relatedFrom()->count());
        $editor = Livewire::test(RecordEditor::class, ['resource' => 'blog', 'id' => $support->id])
            ->call('selectSuggestedLink', $pillar->id)
            ->assertSet('form.relatedContentIds', [$pillar->id]);
        $this->assertSame(0, $support->relatedFrom()->count());
        $this->assertSame('/blog/'.$pillar->slug, $editor->get('blocks')[0]['url']);
        $editor->call('selectSuggestedLink', $pillar->id);
        $this->assertCount(1, $editor->get('blocks'));
        $editor->call('save')->assertHasNoErrors();
        $this->assertSame('DRAFT', $support->fresh()->status);
        $this->assertSame([$pillar->id], $support->relatedFrom()->pluck('toId')->all());
        $this->assertSame([], app(ClusterWorkspace::class)->editor('products', null, [])['suggestions']);
    }

    public function test_cluster_planning_rejects_invalid_targets_and_truthy_forged_qualifications(): void
    {
        $this->actingAs(AdminUser::factory()->owner()->create());
        $base = ['name' => 'Synthetic cluster contract', 'slug' => 'synthetic-cluster-contract', 'primaryTopic' => 'Planning'];
        foreach ([['targets' => ['supporting' => -1]], ['targets' => ['reviews' => 101]], ['targets' => ['howTo' => 1.5]], ['targets' => ['products' => '1']], ['qualification' => ['meaningfulDemand' => 'false']], ['planning' => ['notes' => [false]]]] as $patch) {
            $this->postJson('/api/admin/clusters', [...$base, ...$patch])->assertStatus(400);
        }
        $qualification = array_fill_keys(['meaningfulDemand', 'brandDemand', 'comparisonDemand', 'reviewIntent', 'commercialUsefulness'], true);
        $this->postJson('/api/admin/clusters', [...$base, 'kind' => 'PRODUCT', 'demandEvidence' => 'Synthetic demand evidence', 'qualification' => [...$qualification, 'reviewIntent' => 'true']])->assertStatus(400);
        $this->postJson('/api/admin/clusters', [...$base, 'kind' => 'PRODUCT', 'demandEvidence' => 'Synthetic demand evidence', 'qualification' => $qualification, 'targets' => ['supporting' => 0, 'products' => 100], 'planning' => ['notes' => ['one', 'two']]])->assertOk();
    }
}
