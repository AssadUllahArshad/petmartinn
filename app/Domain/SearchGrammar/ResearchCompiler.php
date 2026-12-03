<?php

namespace App\Domain\SearchGrammar;

class ResearchCompiler
{
    public function __construct(private GrammarEngine $engine) {}

    private function hash(string $value): string
    {
        return substr(hash('sha256', $value), 0, 16);
    }

    private function includes(string $query, string $text): bool
    {
        return str_contains(' '.$this->engine->normalize($query).' ', ' '.$this->engine->normalize($text).' ');
    }

    private function typeWords(string $value): array
    {
        $map = ['dogs' => 'dog', 'cats' => 'cat', 'leads' => 'leash', 'leashes' => 'leash', 'harnesses' => 'harness', 'beds' => 'bed', 'toys' => 'toy', 'boots' => 'boot', 'socks' => 'sock', 'collars' => 'collar', 'brushes' => 'brush', 'carriers' => 'carrier', 'bowls' => 'bowl', 'crates' => 'crate', 'treats' => 'treat', 'chews' => 'chew', 'foods' => 'food', 'clippers' => 'clipper', 'feeders' => 'feeder', 'fountains' => 'fountain', 'mats' => 'mat', 'trees' => 'tree', 'scratchers' => 'scratcher', 'blankets' => 'blanket', 'grinders' => 'grinder', 'shampoos' => 'shampoo', 'ramps' => 'ramp', 'leadsingular' => 'leash'];

        return array_map(fn ($w) => $map[$w] ?? $w, explode(' ', $this->engine->normalize($value)));
    }

    private function demand(array $keywords): array
    {
        $rows = [];
        foreach ($keywords as $keyword) {
            foreach ($keyword['observations'] as $observation) {
                $o = (array) $observation;
                $value = $o['volume'];
                if ($o['record_kind'] === 'SEMRUSH TABLE' && ! is_bool($value) && $value !== null && (is_string($value) || is_int($value) || is_float($value)) && preg_match('/^\d+(?:\.\d+)?$/D', (string) $value)) {
                    $rows[] = ['keyword_id' => $keyword['keyword_id'], 'observation_id' => $o['observation_id'], 'volume' => (float) $value, 'market' => $o['market'], 'date' => $o['collection_date'], 'source' => $o['research_id']];
                }
            }
        }

        return $rows;
    }

    public function classifyType(array $type): string
    {
        if ($type['ambiguous_label']) {
            return 'AMBIGUOUS';
        }
        if ($this->engine->regex('gift cards|clearance|promotional product collections|seasonal product bundles|prescription medications|dewormers', $type['product_type'])) {
            return 'NON_SEO_ENTITY';
        }
        if (in_array($type['product_type'], $this->engine->reference()['primary'], true)) {
            return 'PRIMARY_PRODUCT_FAMILY';
        }
        if ($this->engine->regex('reflective walking accessories|seasonal pet décor', $type['product_type'])) {
            return 'ATTRIBUTE_LIKE';
        }

        return $this->engine->regex('training aids', $type['product_type']) ? 'USE_CASE_LIKE' : 'SUBTYPE';
    }

    public function buildResearch(array $keywords, array $types, array $allTruths): array
    {
        $keywords = array_map(fn ($k) => (array) $k, $keywords);
        $types = array_map(fn ($t) => (array) $t, $types);
        $reference = $this->engine->reference();
        $real = array_values(array_filter($allTruths, fn ($t) => data_get($t, 'readiness.verification_status') === 'VERIFIED'));
        $variables = [];
        $known = fn ($truth, $key) => collect(data_get($truth, 'readiness.facts'))->contains(fn ($f) => data_get($f, 'key') === $key && data_get($f, 'value') !== null && ! data_get($f, 'conflict') && in_array(data_get($f, 'value_state'), ['KNOWN', 'VERIFIED_FALSE'], true));
        $add = function (string $family, string $subtype, string $name, array $ks, array $extra = []) use (&$variables) {
            $observations = collect($ks)->flatMap(fn ($k) => $k['observations'])->values();
            $metrics = $this->demand($ks);
            $v = ['variable_id' => 'var-'.$this->hash($family.'|'.$subtype.'|'.$name), 'family' => $family, 'subtype' => $subtype, 'raw_value' => $ks[0]['display_keyword'] ?? $name, 'normalized_value' => $name, 'species' => null, 'product_family' => null, 'source' => $observations->map(fn ($o) => ['observation_id' => data_get($o, 'observation_id'), 'research_id' => data_get($o, 'research_id'), 'record_kind' => data_get($o, 'record_kind')])->all(), 'evidence_count' => $observations->count(), 'keyword_count' => count($ks), 'known_search_demand' => $metrics ?: null, 'decision_relevance' => 'EDITORIAL_JUDGMENT: requires category-specific requirements', 'data_available' => ['status' => 'UNKNOWN'], 'status' => 'CONDITIONAL', 'notes' => 'Observed research only; no URL or search-demand inference', 'keyword_ids' => array_column($ks, 'keyword_id'), 'material_answer_change' => 'UNKNOWN'];
            $v = array_replace($v, $extra);
            $variables[] = $v;

            return $v;
        };
        $typed = [];
        foreach ($types as $type) {
            if (! $type['ambiguous_label']) {
                $typed[] = ['type' => $type, 'words' => $this->typeWords($type['product_type'])];
            }
        }
        $clean = [];
        foreach ($keywords as $keyword) {
            $q = $this->engine->normalize($keyword['normalized_keyword']);
            $clean[$keyword['keyword_id']] = ['noise' => $this->engine->regex($reference['noise'], $q), 'local' => $this->engine->regex($reference['local'], $q)];
        }
        $cache = [];
        $entityMatches = function (string $q) use (&$cache, $typed) {
            if (array_key_exists($q, $cache)) {
                return $cache[$q];
            }$words = $this->typeWords(preg_replace('/\bdog lead\b/', 'dog leash', $q));
            $scored = [];
            $max = 0;
            foreach ($typed as $entry) {
                $type = $entry['type'];
                $w = $entry['words'];
                if (count($w) >= 2 && ! array_diff($w, $words)) {
                    $scored[] = ['type' => $type, 'count' => count($w)];
                    $max = max($max, count($w));
                }
            }

            return $cache[$q] = array_values(array_map(fn ($s) => $s['type'], array_filter($scored, fn ($s) => $s['count'] === $max)));
        };
        foreach ($types as $type) {
            $ks = array_values(array_filter($keywords, fn ($k) => ! $clean[$k['keyword_id']]['noise'] && ! $clean[$k['keyword_id']]['local'] && collect($entityMatches($k['normalized_keyword']))->contains('normalized_product_type_id', $type['normalized_product_type_id'])));
            $classification = $this->classifyType($type);
            $add('CORE_ENTITIES', 'PRODUCT_TYPE', $type['product_type'], $ks, ['variable_id' => 'entity:'.$type['normalized_product_type_id'], 'raw_value' => $type['product_type'], 'species' => $type['species'], 'product_family' => $type['product_family'], 'source' => [['normalized_product_type_id' => $type['normalized_product_type_id'], 'raw' => $type['raw']]], 'classification' => $classification, 'evidence_count' => 1, 'status' => $type['ambiguous_label'] ? 'UNRESOLVED' : ($classification === 'NON_SEO_ENTITY' ? 'DO_NOT_CREATE' : 'CONDITIONAL'), 'notes' => 'Source subcategory retained as context; missing canonical product family/species are not filled. Research taxonomy is not verified inventory.', 'source_subcategory' => $type['subcategory'], 'material_answer_change' => 'UNKNOWN']);
        }
        foreach ($reference['seeds'] as $seed) {
            $ks = array_values(array_filter($keywords, fn ($k) => ! $clean[$k['keyword_id']]['noise'] && $this->engine->regex($seed['re'], $k['normalized_keyword'])));
            if (! $ks) {
                continue;
            }$set = array_values(array_filter($real, fn ($t) => ! isset($seed['scope']) || data_get($t, 'identity.product_type') === $seed['scope']));
            $coverage = [];
            foreach ($seed['spec'] ?? [] as $key) {
                $count = collect($set)->filter(fn ($t) => $known($t, $key))->count();
                $coverage[] = ['product_spec_key' => $key, 'known' => $count, 'unknown' => count($set) - $count, 'products_evaluated' => count($set)];
            }
            $has = $seed['family'] === 'FEATURES' && count($coverage) > 0 && count($set) > 0 && collect($coverage)->every(fn ($c) => $c['known'] === count($set));
            $add($seed['family'], $seed['subtype'], $seed['name'], $ks, ['product_family' => $seed['scope'] ?? null, 'spec_keys' => $seed['spec'] ?? [], 'category_scope' => $seed['scope'] ?? 'REQUIRES_CATEGORY_REVIEW', 'known_unknown_coverage' => $coverage, 'data_available' => ['status' => $has ? 'KNOWN_STRUCTURED_COVERAGE' : 'INSUFFICIENT_DATA', 'coverage' => $coverage], 'status' => $seed['family'] === 'LOCATIONS' ? 'DO_NOT_CREATE' : 'CONDITIONAL', 'material_answer_change' => $seed['change'], 'risk' => $seed['risk'] ?? 'LOW_RISK_PRODUCT_DECISION', 'professional_review_required' => in_array($seed['risk'] ?? '', ['MEDICAL', 'YMYL_SENSITIVE', 'SAFETY_SENSITIVE'], true), 'product_data_support' => $coverage, 'keyword_support' => array_column($ks, 'keyword_id'), 'future_requirement_definition_status' => 'NOT_DEFINED', 'notes' => $seed['family'] === 'LOCATIONS' ? 'Disabled by default; no approved locations. Service utility is not a city product-page opportunity.' : (in_array($seed['subtype'], ['SIZE', 'LIFE_STAGE'], true) ? 'Only observed terms retained; material_answer_change is category-dependent, never applied to every entity.' : 'Feature presence/claim is not proof of effectiveness. Category applicability and exact subject context require review.')]);
        }
        foreach ($real as $truth) {
            $brand = $this->engine->normalize((string) data_get($truth, 'identity.brand_name', ''));
            $model = $this->engine->normalize((string) data_get($truth, 'identity.model_name', ''));
            $ks = array_values(array_filter($keywords, fn ($k) => $this->includes($k['normalized_keyword'], $brand) && $this->includes($k['normalized_keyword'], $model)));
            $add('CORE_ENTITIES', 'EXACT_PRODUCT', (string) data_get($truth, 'identity.product_name'), $ks, ['variable_id' => 'product:'.data_get($truth, 'product_id'), 'species' => (string) data_get($truth, 'identity.species'), 'product_family' => (string) data_get($truth, 'identity.product_type'), 'source' => [['product_id' => data_get($truth, 'product_id'), 'method' => 'canonicalProductTruth']], 'data_available' => ['identity' => 'VERIFIED', 'image_rights' => data_get($truth, 'readiness.image_pass') ? 'VERIFIED' : 'UNRESOLVED', 'editorial_approval' => data_get($truth, 'editorial.approved_by')], 'status' => 'CONDITIONAL', 'material_answer_change' => 'YES', 'notes' => 'Exact stored variant scope only; broad model query does not verify every variant.']);
        }
        $brands = ['ruffwear', 'kong', 'purina', 'royal canin', 'greenies', 'petsafe', 'nylabone', 'catit', 'petlibro', 'coolaroo'];
        foreach ($brands as $brand) {
            $ks = array_values(array_filter($keywords, fn ($k) => ! $clean[$k['keyword_id']]['noise'] && ! $clean[$k['keyword_id']]['local'] && $this->includes($k['normalized_keyword'], $brand)));
            if (! $ks) {
                continue;
            }$n = collect($real)->filter(fn ($t) => $this->engine->normalize((string) data_get($t, 'identity.brand_name')) === $brand)->count();
            $add('CORE_ENTITIES', 'BRAND_REFERENCE', $brand, $ks, ['classification' => 'BRAND_LIKE', 'material_answer_change' => 'PARTIAL', 'data_available' => ['verified_real_products' => $n], 'notes' => 'Observed brand mention is not brand/category intent evidence or a landing-page approval.']);
        }
        $rows = [];
        foreach ($keywords as $keyword) {
            $q = $this->engine->normalize($keyword['normalized_keyword']);
            $irrelevant = $this->engine->regex($reference['noise'], $q);
            $local = $this->engine->regex($reference['local'], $q);
            $entities = $entityMatches($q);
            $matches = array_values(array_filter($variables, fn ($v) => ! in_array($v['family'], ['CORE_ENTITIES', 'COMPARISON_CANDIDATES'], true) && in_array($keyword['keyword_id'], $v['keyword_ids'], true)));
            $productIds = array_values(array_map(fn ($t) => data_get($t, 'product_id'), array_filter($real, fn ($t) => $this->includes($q, (string) data_get($t, 'identity.brand_name', '')) && $this->includes($q, (string) data_get($t, 'identity.model_name', '')))));
            $grammarIds = [];
            $review = $this->engine->regex('\\breviews?\\b', $q);
            $comparison = $this->engine->regex('\\bvs\\b|\\bversus\\b', $q);
            $guide = $this->engine->regex('^how (?:to|do|does)|^when to', $q);
            $supporting = collect($keyword['observations'])->every(fn ($o) => data_get($o, 'record_kind') === 'EDITORIAL SUPPORTING PHRASE') && ! count($entities) && ! $guide;
            $feature = collect($matches)->contains('family', 'FEATURES');
            $size = collect($matches)->contains('subtype', 'SIZE');
            $life = collect($matches)->contains('subtype', 'LIFE_STAGE');
            $breed = collect($matches)->contains('subtype', 'BREED');
            $problem = collect($matches)->contains('family', 'PROBLEMS');
            $activity = collect($matches)->contains(fn ($v) => in_array($v['subtype'], ['ACTIVITY_ENVIRONMENT', 'ENVIRONMENT'], true));
            $compatibility = collect($matches)->contains('family', 'COMPATIBILITY_TARGETS') && $this->engine->regex('compatib|airline|bench seats|window fit', $q);
            if (! $irrelevant && ! $supporting && ! $local) {
                if ($comparison) {
                    $grammarIds[] = count($productIds) === 2 || $this->engine->regex('ruffwear|kong classic vs|litter robot 4 vs', $q) ? 'B' : 'I';
                } elseif ($review) {
                    $grammarIds[] = 'C';
                } elseif ($this->engine->regex('alternatives?', $q)) {
                    $grammarIds[] = 'G';
                } elseif ($guide) {
                    if ($this->engine->regex('measure|\\bsize\\b|sizing', $q)) {
                        $grammarIds[] = 'K';
                    }if ($this->engine->regex('choose|check.*compatibility', $q)) {
                        $grammarIds[] = 'J';
                    }if ($this->engine->regex('clean|wash|rinse|inspect|replace|store|remove hair|dry and store', $q)) {
                        $grammarIds[] = 'T';
                    }if (! $grammarIds) {
                        $grammarIds[] = 'L';
                    }
                } elseif ($this->engine->regex('^is |^are ', $q) && $this->engine->regex('safe|good|suitable|worth', $q)) {
                    $grammarIds[] = 'Q';
                } elseif ($this->engine->regex('\\b(?:under|within)\\s+(?:\\$?\\d|budget)', $keyword['normalized_keyword'])) {
                    $grammarIds[] = 'M';
                } elseif (count($entities) || count($productIds) || $this->engine->regex('dog socks|dog food|cat litter|dog boots|dog toys|dog leash|cat toys|brushes for', $q)) {
                    foreach ([[$breed, 'O'], [$compatibility, 'N'], [$size, 'D'], [$life, 'E'], [$feature, 'F'], [$problem, 'R'], [$activity, 'H']] as [$when,$id]) {
                        if ($when) {
                            $grammarIds[] = $id;
                        }
                    }
                    if (! $grammarIds && str_contains($q, ' for ')) {
                        $grammarIds[] = 'A';
                    }if (! $grammarIds) {
                        $brand = collect($brands)->first(fn ($b) => $this->includes($q, $b));
                        $grammarIds[] = $brand ? 'P' : 'S';
                    }
                }
            }
            $grammar = $grammarIds ? collect($reference['grammars'])->firstWhere('grammar_id', $grammarIds[0]) : null;
            $entityIds = array_column($entities, 'normalized_product_type_id');
            $context = collect($keyword['observations'])->map(fn ($o) => data_get($o, 'raw.cluster'))->filter(fn ($v) => $v && $v !== 'MISSING SOURCE DATA')->unique()->values()->all();
            $status = $irrelevant ? 'IRRELEVANT' : (! $grammar ? 'UNRESOLVED' : (count($grammarIds) > 1 ? 'MULTI_GRAMMAR' : ($q === $this->engine->normalize($grammar['pattern']) || $review && count($productIds) === 1 ? 'EXACT' : 'NORMALIZED')));
            $rows[] = ['keyword_id' => $keyword['keyword_id'], 'query' => $keyword['normalized_keyword'], 'observation_ids' => array_map(fn ($o) => data_get($o, 'observation_id'), $keyword['observations']), 'evidence_kind' => collect($keyword['observations'])->map(fn ($o) => data_get($o, 'record_kind'))->unique()->values()->all(), 'source_context' => $context, 'grammar_ids' => $grammarIds, 'primary_grammar' => $grammar['grammar_id'] ?? null, 'mapping' => $status, 'entity_ids' => $entityIds, 'exact_product_ids' => $productIds, 'modifier_ids' => array_column($matches, 'variable_id'), 'intent' => $grammar['primary_intent'] ?? null, 'species' => array_values(array_unique(array_filter(array_column($entities, 'species')))), 'product_family' => array_values(array_unique(array_filter(array_column($entities, 'product_family')))), 'source_subcategories' => array_values(array_unique(array_column($entities, 'subcategory'))), 'known_search_demand' => $this->demand([$keyword]), 'material_answer_change' => $matches ? (collect($matches)->contains('material_answer_change', 'YES') ? 'YES' : (collect($matches)->contains('material_answer_change', 'PARTIAL') ? 'PARTIAL' : 'UNKNOWN')) : ($grammar && in_array($grammar['grammar_id'], ['C', 'I', 'J', 'K', 'L', 'T'], true) ? 'YES' : 'UNKNOWN'), 'irrelevant' => $irrelevant, 'isLocal' => $local, 'supporting' => $supporting, 'feature' => $feature, 'size' => $size, 'life' => $life, 'breed' => $breed, 'problem' => $problem, 'activity' => $activity, 'compatibility' => $compatibility, 'reason' => $irrelevant ? 'IRRELEVANT_TO_SITE: explicit non-pet/noise job' : ($supporting ? 'Standalone supporting/specification phrase; not a demonstrated standalone search job' : (! $grammar ? 'No sufficiently explicit controlled user job; retain for review' : (! $entityIds && ! $productIds ? 'Grammar recognizable but canonical entity unresolved; no guessed taxonomy parent' : 'Preliminary user-job mapping; not SERP validation or a page decision')))];
        }
        foreach ($rows as &$row) {
            if (in_array($row['primary_grammar'], ['B', 'I'], true)) {
                $k = collect($keywords)->firstWhere('keyword_id', $row['keyword_id']);
                $v = $add('COMPARISON_CANDIDATES', 'PAIR', $row['query'], [$k], ['candidate_pair' => preg_split('/\s+(?:vs|versus)\s+/i', $row['query']), 'category' => $row['source_subcategories'], 'relationship_evidence' => [], 'query_evidence' => $row['observation_ids'], 'status' => 'HOLD_INTENT', 'material_answer_change' => 'PARTIAL', 'notes' => 'Observed pair only; no buyer substitution, feature overlap, difference or price-proximity qualification performed.']);
                $row['modifier_ids'][] = $v['variable_id'];
            }
        }unset($row);
        foreach ($rows as &$row) {
            if (in_array($row['primary_grammar'], ['J', 'K', 'L', 'T'], true)) {
                $k = collect($keywords)->firstWhere('keyword_id', $row['keyword_id']);
                $v = $add('SUPPORT_TOPICS', $row['primary_grammar'], $row['query'], [$k], ['future_support_family' => $row['primary_grammar'] === 'T' ? 'CARE_GUIDE' : ($row['primary_grammar'] === 'L' ? 'EXPLANATION' : 'GUIDE'), 'material_answer_change' => 'YES', 'notes' => 'Existing question/planning target; no article or brief generated.']);
                $row['modifier_ids'][] = $v['variable_id'];
            }
        }unset($row);
        $groups = [];
        foreach ($rows as $row) {
            if ($row['primary_grammar'] && ! $row['irrelevant'] && ! $row['supporting']) {
                $key = ($row['primary_grammar'] === 'D' ? 'SIZE' : $row['primary_grammar']).'|'.(implode(',', $row['entity_ids']) ?: 'UNRESOLVED_ENTITY').'|'.$this->engine->semanticTokens($row['query']);
                $groups[$key][] = $row;
            }
        }
        $preclusters = [];
        $collator = new \Collator('en_US');
        foreach ($groups as $key => $members) {
            $ranked = $members;
            usort($ranked, function ($a, $b) use ($collator) {
                $clear = fn ($q) => (int) $this->engine->regex('^how |^best |review$', $q);

                return $clear($b['query']) - $clear($a['query']) ?: strlen(mb_convert_encoding($a['query'], 'UTF-16LE', 'UTF-8')) - strlen(mb_convert_encoding($b['query'], 'UTF-16LE', 'UTF-8')) ?: $collator->compare($a['query'], $b['query']);
            });
            $owner = $ranked[0];
            $preclusters[] = ['group_id' => 'intent-'.$this->hash($key), 'status' => count($members) > 1 ? 'LIKELY_SAME_INTENT' : 'NEEDS_SERP_VALIDATION', 'alternative_assessment' => collect($members)->contains('mapping', 'MULTI_GRAMMAR') ? 'POSSIBLY_DISTINCT' : 'DISTINCT_BY_STRUCTURE', 'keyword_ids' => array_column($members, 'keyword_id'), 'queries' => array_column($members, 'query'), 'provisional_query_owner' => $owner['query'], 'owner_keyword_id' => $owner['keyword_id'], 'owner_basis' => 'Clarity, natural wording and job breadth; raw dated/market demand retained, no comparable-metric assumption or summed volume. Editorial provisional judgment.', 'query_evidence' => array_map(fn ($m) => ['keyword_id' => $m['keyword_id'], 'metrics' => $m['known_search_demand']], $members), 'url' => null, 'final_canonical' => null];
        }
        $combinations = [];
        foreach ($rows as $row) {
            $g = $row['primary_grammar'];
            $entityValid = count($row['entity_ids']) > 0 || count($row['exact_product_ids']) > 0;
            $inHarness = in_array('xlsx:sheet1:r26', $row['entity_ids'], true) || count($row['exact_product_ids']) > 0;
            $set = $inHarness ? array_values(array_filter($real, fn ($t) => data_get($t, 'identity.product_type') === 'DOG_HARNESS')) : [];
            $instructional = in_array($g, ['J', 'K', 'L', 'T'], true);
            $instructionKey = match ($g) {
                'T' => 'care','K' => 'measurement_instructions','J' => 'selection_instructions',default => 'usage_instructions'
            };
            $dataAvailable = $instructional && count($set) > 0 && collect($set)->every(fn ($t) => $known($t, $instructionKey));
            $mods = array_values(array_filter($variables, fn ($v) => in_array($v['variable_id'], $row['modifier_ids'], true)));
            $risk = collect($mods)->contains('risk', 'MEDICAL') ? 'MEDICAL' : (collect($mods)->contains('risk', 'YMYL_SENSITIVE') || $this->engine->regex('prescription|gabapentin|bravecto|vet recommended|veterinarian approved|can dogs (?:eat|have)|can cats eat', $row['query']) ? 'YMYL_SENSITIVE' : (collect($mods)->contains('risk', 'SAFETY_SENSITIVE') || $g === 'Q' ? 'SAFETY_SENSITIVE' : 'LOW_RISK_PRODUCT_DECISION'));
            $group = collect($preclusters)->first(fn ($c) => in_array($row['keyword_id'], $c['keyword_ids'], true));
            $c = ['entityValid' => $entityValid, 'observedEvidence' => count($row['observation_ids']) > 0, 'variableRelevant' => collect($mods)->every(fn ($v) => $v['family'] === 'SUPPORT_TOPICS') ? true : ($mods ? null : true), 'answerChange' => $row['material_answer_change'], 'dataAvailable' => $dataAvailable, 'intentPlausible' => $g !== null && ($g !== 'A' || collect($mods)->contains('family', 'USE_CASES')), 'risk' => $risk, 'professionalReview' => false, 'duplicateOwner' => $group && count($group['keyword_ids']) > 1 && $group['owner_keyword_id'] !== $row['keyword_id'] ? $group['owner_keyword_id'] : null, 'location' => $row['isLocal'], 'localityChangesAnswer' => false, 'utility' => $row['supporting'], 'irrelevant' => $row['irrelevant'], 'productSetCount' => count($set), 'requiresProducts' => ! in_array($g, ['J', 'K', 'L', 'T', 'Q'], true), 'ranking' => in_array($g, ['A', 'D', 'E', 'F', 'H', 'M', 'O', 'R'], true), 'bestOverall' => $this->engine->regex('best overall', $row['query']), 'budget' => $g === 'M', 'freshPrice' => false, 'compatibility' => $row['compatibility'] || $g === 'N', 'verifiedCompatibility' => false, 'breed' => $row['breed'], 'breedEvidence' => false, 'comparison' => in_array($g, ['B', 'I'], true), 'buyerSubstitution' => false, 'feature' => $row['feature'], 'featureCoverage' => $row['feature'] && $inHarness && collect($mods)->where('family', 'FEATURES')->every(fn ($v) => $v['category_scope'] === 'DOG_HARNESS' && data_get($v, 'data_available.status') === 'KNOWN_STRUCTURED_COVERAGE'), 'alternative' => $g === 'G', 'relationshipEvidence' => false, 'demoProductCount' => 0];
            $combinations[] = ['keyword_id' => $row['keyword_id'], 'query' => $row['query'], 'grammar_ids' => $row['grammar_ids'], 'input' => $c, ...$this->engine->evaluateCombination($c), 'later_gates' => ['INTENT_VALIDATION', 'LIVE_SERP_VALIDATION', 'DATA_SUFFICIENCY', 'UNIQUE_VALUE', 'DUPLICATE_CANNIBALIZATION', 'PAGE_USEFULNESS', 'EDITORIAL_REVIEW']];
        }
        $registry = [];
        foreach ($reference['grammars'] as $grammar) {
            $id = $grammar['grammar_id'];
            $matched = array_values(array_filter($rows, fn ($r) => in_array($id, $r['grammar_ids'], true)));
            $registry[] = array_replace($grammar, ['status' => $matched ? $grammar['status'] : 'HOLD', 'reason' => $matched ? $grammar['reason'] : 'No observed normalized keyword instantiation; do not synthesize one. '.$grammar['reason'], 'observed_keywords' => count($matched), 'measured_keyword_count' => collect($matched)->filter(fn ($r) => count($r['known_search_demand']) > 0)->count(), 'observed_planning_keywords' => collect($matched)->filter(fn ($r) => in_array('EDITORIAL PRIMARY TARGET', $r['evidence_kind'], true))->count(), 'current_data_status' => collect($combinations)->contains(fn ($c) => in_array($id, $c['grammar_ids'], true) && $c['input']['dataAvailable']) ? 'BOUNDED_SOURCE_INPUTS_PRESENT' : 'HOLD_DATA']);
        }

        return ['variables' => $variables, 'rows' => $rows, 'preclusters' => $preclusters, 'combinations' => $combinations, 'registry' => $registry, 'real_product_ids' => array_map(fn ($t) => data_get($t, 'product_id'), $real), 'budget_policy' => 'VALID_ONLY_WITH_FRESH_PRICE_DATA', 'locations_approved' => 0];
    }
}
