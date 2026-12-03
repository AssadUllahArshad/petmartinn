<?php

namespace App\Console\Commands;

use App\Domain\Editorial\PrivateArtifact;
use App\Domain\PagePlanning\PlanBuilder;
use App\Domain\PagePlanning\PlanningPolicy;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

#[Signature('research:page-plan {--as-of= : Explicit ISO evaluation timestamp} {--output= : New private JSON or CSV artifact path} {--format=json : json or csv}')]
#[Description('Build the private candidate graph and reconciliation plan without changing CMS records, publication or indexing')]
class PagePlanCommand extends Command
{
    public function handle(PlanBuilder $builder, PlanningPolicy $policy, PrivateArtifact $artifacts): int
    {
        try {
            $format = $this->option('format');
            if (! in_array($format, ['json', 'csv'], true)) {
                throw new \InvalidArgumentException('Unknown plan format');
            }$path = $artifacts->prepare($this->option('output'), $format);
            $asOf = $this->option('as-of') ?? now()->utc()->format('Y-m-d\TH:i:s.v\Z');
            $plan = $builder->build($asOf);
            if ($path !== null) {
                if ($format === 'csv') {
                    $artifacts->write($path, $policy->csvManifest($plan['pages']));
                } else {
                    $artifacts->json($path, $plan);
                }
            }$this->line(json_encode(['candidates' => count($plan['pages']), 'edges' => count($plan['edges']), 'eligible_for_brief' => $plan['summary']['eligibleForBrief'], 'cms_mutations' => false, 'public_routes_created' => 0, 'publication_authorized' => false], JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (\InvalidArgumentException|\RuntimeException|\JsonException|ValidationException) {
            $this->error('Private planning failed. Existing records, URLs, publication and indexing remain unchanged.');

            return self::FAILURE;
        }
    }
}
