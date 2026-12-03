<?php

namespace App\Domain\SearchGrammar;

class GrammarEngine
{
    public function reference(): array
    {
        static $reference;

        return $reference ??= json_decode(file_get_contents(database_path('schema/search-grammar-reference.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    public function regex(array|string $pattern, string $value): bool
    {
        $source = is_array($pattern) ? $pattern['source'] : $pattern;
        $flags = is_array($pattern) ? ($pattern['flags'] ?? '') : '';

        return (bool) preg_match('~'.str_replace('~', '\\~', $source).'~u'.(str_contains($flags, 'i') ? 'i' : ''), $value);
    }

    public function normalize(string $text): string
    {
        $text = \Normalizer::normalize($text, \Normalizer::FORM_KC);
        if ($text === false) {
            throw new \InvalidArgumentException('Invalid research text');
        }
        $text = str_replace(['’', "'"], '', mb_strtolower($text, 'UTF-8'));
        $text = preg_replace('/[^a-z0-9]+/', ' ', $text);

        return preg_replace('/\s+/', ' ', trim($text));
    }

    public function semanticTokens(string $query): string
    {
        $text = $this->normalize($query);
        $text = preg_replace(['/\b(?:non slip|anti slip|grip)\b/', '/\b(?:leads?|leashes)\b/', '/\b(?:small breed|tiny)\b/', '/\b(?:vs|versus)\b/'], ['antislip', 'leash', 'small', 'compare'], $text);
        $words = array_filter(explode(' ', $text), fn ($w) => ! in_array($w, ['a', 'an', 'the', 'for', 'with', 'of', 'best', 'and', 'to'], true));
        $map = ['dogs' => 'dog', 'cats' => 'cat', 'harnesses' => 'harness', 'beds' => 'bed', 'boots' => 'boot', 'socks' => 'sock', 'puppies' => 'puppy', 'reviews' => 'review'];
        $tokens = array_values(array_unique(array_map(fn ($word) => $map[$word] ?? $word, $words)));
        sort($tokens, SORT_STRING);

        return implode(' ', $tokens);
    }

    public function evaluateCombination(array $c): array
    {
        $failures = [];
        $add = function (bool $when, string $decision, string $reason) use (&$failures) {
            if ($when) {
                $failures[] = ['decision' => $decision, 'reason' => $reason];
            }
        };
        $owner = isset($c['duplicateOwner']) && $c['duplicateOwner'] !== '';
        $add($c['irrelevant'], 'DO_NOT_CREATE', 'IRRELEVANT_TO_SITE');
        $add($c['demoProductCount'] > 0, 'DO_NOT_CREATE', 'DEMO_ENTITY');
        $add($c['location'] && ! $c['localityChangesAnswer'], 'DO_NOT_CREATE', 'CITY_TOKEN');
        $add($c['breed'] && ! $c['breedEvidence'], 'DO_NOT_CREATE', 'BREED_UNSUPPORTED');
        $add(in_array($c['risk'], ['MEDICAL', 'YMYL_SENSITIVE'], true) && ! $c['professionalReview'], 'DO_NOT_CREATE', 'MEDICAL_GATE');
        $add($c['variableRelevant'] === false || $c['answerChange'] === 'NO', 'DO_NOT_CREATE', 'NO_ANSWER_CHANGE');
        $add($c['ranking'] && $c['productSetCount'] === 1, 'DO_NOT_CREATE', 'SINGLE_BEST');
        $add($c['bestOverall'], 'DO_NOT_CREATE', 'BEST_OVERALL');
        $add($owner, 'MERGE_LIKELY', 'SAME_INTENT');
        $add($c['utility'], 'NOINDEX_UTILITY', 'SUPPORTING_METADATA_OR_LOCAL_UTILITY');
        $add(! $c['entityValid'] || ! $c['observedEvidence'] || $c['intentPlausible'] !== true, 'HOLD_INTENT', 'ENTITY_OR_OBSERVED_JOB_UNRESOLVED');
        $add($c['comparison'] && ! $c['buyerSubstitution'], 'HOLD_INTENT', 'PAIR_UNQUALIFIED');
        $add($c['requiresProducts'] && $c['productSetCount'] === 0, 'HOLD_DATA', 'EMPTY_SET');
        $add(! $c['dataAvailable'], 'HOLD_DATA', 'DATA_INCOMPLETE');
        $add($c['feature'] && ! $c['featureCoverage'], 'HOLD_DATA', 'FEATURE_UNKNOWN');
        $add($c['budget'] && ! $c['freshPrice'], 'HOLD_DATA', 'PRICE_STALE');
        $add($c['compatibility'] && ! $c['verifiedCompatibility'], 'HOLD_DATA', 'COMPATIBILITY_UNKNOWN');
        $add($c['alternative'] && ! $c['relationshipEvidence'], 'HOLD_DATA', 'ALTERNATIVE_UNKNOWN');
        $add($c['risk'] === 'SAFETY_SENSITIVE' && ! $c['professionalReview'], 'HOLD_DATA', 'SAFETY_REVIEW_REQUIRED');
        $add($c['variableRelevant'] === null || in_array($c['answerChange'], ['UNKNOWN', 'PARTIAL'], true), 'CONDITIONAL', 'MATERIAL_CHANGE_REQUIRES_REVIEW');
        $decision = 'VALID_CANDIDATE';
        foreach (['DO_NOT_CREATE', 'NOINDEX_UTILITY', 'HOLD_INTENT', 'HOLD_DATA', 'MERGE_LIKELY', 'CONDITIONAL'] as $candidate) {
            if (collect($failures)->contains(fn ($f) => $f['decision'] === $candidate)) {
                $decision = $candidate;
                break;
            }
        }
        if ($owner && ! collect($failures)->contains(fn ($f) => in_array($f['decision'], ['DO_NOT_CREATE', 'NOINDEX_UTILITY'], true))) {
            $decision = 'MERGE_LIKELY';
        }

        return ['decision' => $decision, 'reasons' => $failures ? array_column($failures, 'reason') : ['OBSERVED_JOB_AND_CURRENT_DATA_PASS_PRELIMINARY_GATES'], 'violations' => array_column($failures, 'reason'), 'finalPageDecision' => false];
    }
}
