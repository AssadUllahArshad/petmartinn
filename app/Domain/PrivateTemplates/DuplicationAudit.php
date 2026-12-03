<?php

namespace App\Domain\PrivateTemplates;

class DuplicationAudit
{
    private function clean(string $value): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', preg_replace('/&[^;]+;/', ' ', preg_replace('/<[^>]*>/', ' ', $value)))));
    }

    private function shingles(string $value): array
    {
        $words = explode(' ', $this->clean($value));
        $result = [];
        for ($i = 0; $i < count($words) - 4; $i++) {
            $result[] = implode(' ', array_slice($words, $i, 5));
        }

        return array_values(array_unique($result));
    }

    private function ratio(array $a, array $b): ?float
    {
        return $a && $b ? count(array_intersect($a, $b)) / min(count($a), count($b)) : null;
    }

    public function audit(array $previews): array
    {
        return array_map(function ($p) use ($previews) {
            $siblings = array_values(array_filter($previews, fn ($q) => $q['page_id'] !== $p['page_id'] && $q['template_family'] === $p['template_family']));
            $active = array_values(array_filter($p['modules'], fn ($m) => $m['html'] !== ''));
            $text = fn ($modules) => implode(' ', array_column(array_filter($modules, fn ($m) => $m['html'] !== '' && ! in_array($m['module_id'], ['identity', 'breadcrumbs', 'sources'], true)), 'html'));
            $own = $text($active);
            $comparisons = array_map(function ($s) use ($p, $active, $text, $own) {
                $identical = fn ($m) => collect($s['modules'])->contains(fn ($n) => $n['module_id'] === $m['module_id'] && $this->clean($n['html']) === $this->clean($m['html']));

                return ['page_id' => $s['page_id'], 'shared_heading_ratio' => $this->ratio(array_values(array_unique(array_column($active, 'module_id'))), array_values(array_unique(array_column(array_filter($s['modules'], fn ($m) => $m['html'] !== ''), 'module_id')))), 'module_text_five_word_overlap' => $this->ratio($this->shingles($own), $this->shingles($text($s['modules']))), 'identical_table' => collect($p['modules'])->contains(fn ($m) => in_array($m['module_id'], ['snapshot', 'shared_attributes', 'source_context'], true) && $m['html'] !== '' && $identical($m)), 'identical_explanations' => array_values(array_column(array_filter($p['modules'], fn ($m) => in_array($m['module_id'], ['sizing', 'not_ideal', 'limitations'], true) && $m['html'] !== '' && $identical($m)), 'module_id')), 'identical_faq' => collect($p['modules'])->contains(fn ($m) => $m['module_id'] === 'faq' && $m['html'] !== '' && $identical($m)), 'identical_conclusion' => false];
            }, $siblings);
            $high = ! $p['visible_unique_value'] || collect($comparisons)->contains(fn ($c) => $c['module_text_five_word_overlap'] !== null && $c['module_text_five_word_overlap'] > .4);

            return ['page_id' => $p['page_id'], 'status' => $high ? 'HIGH_REPETITION_RISK' : 'REVIEW_CONTEXT_REQUIRED', 'heuristic_threshold' => .4, 'google_rule' => false, 'visible_unique_value' => $p['visible_unique_value'], 'comparisons' => $comparisons, 'remedy' => $high ? 'Keep page held; require data-specific decision analysis, additional verified inputs or merge review. No synonym substitution.' : 'Retain source-backed unique modules; original-body/decision-value review still required.', 'scope' => 'Five-word overlap of visible factual/diagnostic modules, including data text; excludes shared identity/breadcrumb/source chrome. Heading/table/FAQ overlap reported separately. No new conclusion prose exists.'];
        }, $previews);
    }
}
