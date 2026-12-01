<?php

namespace App\Services\ProductQuestions;

use Illuminate\Support\Collection;

/** Validates model-extracted requests against verified policy or reviewed, stored case guidance. */
class ProductQuestionRequestAssessment
{
    public const VERSION = 'qa-requests-v1';

    public const WORKFLOW_VERSION = '1.3.0';

    public const RULES = [
        'set_length' => ['qa_dorriswedding_routine_length_adjustments', ['skirt', 'sleeve', 'train']],
        'add_sleeves' => ['qa_dorriswedding_routine_style_adjustments', ['sleeve']],
        'remove_sleeves' => ['qa_dorriswedding_routine_style_adjustments', ['sleeve']],
        'add_coverage' => ['qa_dorriswedding_routine_style_adjustments', ['bodice', 'front', 'back', 'sleeve', 'shoulder']],
        'change_neckline' => ['qa_dorriswedding_routine_style_adjustments', ['front', 'neckline', 'shoulder']],
        'change_back' => ['qa_dorriswedding_routine_style_adjustments', ['back']],
        'change_straps' => ['qa_dorriswedding_routine_style_adjustments', ['shoulder', 'strap']],
    ];

    public const ALTERATION_INTENTS = [
        'request_custom_length', 'request_add_sleeves', 'request_remove_sleeves',
        'request_change_neckline', 'request_change_back', 'request_remove_train',
        'request_add_train', 'request_other_customization', 'request_mix_designs', 'request_custom_color',
    ];

    /** No defaults can silently establish manufacture stage, material availability or capability. */
    public function normalize(string $question, mixed $requests, array $intents): array
    {
        if (! is_array($requests) || ! array_is_list($requests) || count($requests) > 20) {
            return [];
        }
        $result = [];
        foreach ($requests as $row) {
            if (! is_array($row)) {
                continue;
            }
            $quote = $row['source_quote'] ?? null;
            $id = $row['id'] ?? null;
            if (! is_string($id) || preg_match('/^r[1-9][0-9]?$/', $id) !== 1 || isset($result[$id])
                || ! is_string($quote) || trim($quote) === '' || ! str_contains($question, $quote)
                || ! in_array($row['intent'] ?? null, $intents, true)) {
                continue;
            }
            $result[$id] = [
                'id' => $id, 'source_quote' => $quote, 'intent' => $row['intent'],
                'kind' => in_array($row['kind'] ?? null, ['modification', 'product_fact', 'sizing', 'timing', 'fee', 'returns', 'photos', 'other'], true) ? $row['kind'] : 'other',
                'operation' => is_string($row['operation'] ?? null) ? $row['operation'] : 'unknown',
                'part' => is_string($row['part'] ?? null) ? $row['part'] : 'unknown',
                'target' => is_string($row['target'] ?? null) ? mb_substr($row['target'], 0, 500) : '',
                'preserve' => array_values(array_filter((array) ($row['preserve'] ?? []), 'is_string')),
                'stage' => in_array($row['stage'] ?? null, ['before_production', 'existing_order', 'unknown'], true) ? $row['stage'] : 'unknown',
                'material_requirement' => in_array($row['material_requirement'] ?? null, ['none', 'specified', 'unknown'], true) ? $row['material_requirement'] : 'unknown',
                'product_sn' => is_string($row['product_sn'] ?? null) ? $row['product_sn'] : null,
            ];
        }

        return array_values($result);
    }

    /** Retrieve related evidence even when the model put a covered change under other_customization. */
    public function relatedKeys(array $requests): array
    {
        $keys = [];
        foreach ($requests as $request) {
            if (($request['kind'] ?? null) !== 'modification') {
                continue;
            }
            $keys[] = 'qa_dorriswedding_material_customization_boundary';
            if (isset(self::RULES[$request['operation'] ?? ''])) {
                $keys[] = self::RULES[$request['operation']][0];
            }
            if (($request['operation'] ?? null) === 'mix_existing_designs') {
                $keys[] = 'qa_dorriswedding_mix_existing_designs';
            }
        }

        return array_values(array_unique($keys));
    }

    /** @return array{supported_intents:array,reasons:array,requests:array} */
    public function assess(array $requests, array $intents, array $facts, array $decisionPlan, array $review, Collection $articles, array $usedPolicyIds): array
    {
        $reasons = [];
        $supported = [];
        $details = [];
        $assessments = collect(is_array($review['request_assessments'] ?? null) ? $review['request_assessments'] : []);
        foreach ($requests as $request) {
            $id = $request['id'];
            $checks = $assessments->filter(fn ($row) => is_array($row) && ($row['request_id'] ?? null) === $id);
            $units = collect($decisionPlan['answer_units'] ?? [])->filter(fn ($unit) => is_array($unit) && in_array($id, (array) ($unit['request_ids'] ?? []), true));
            $check = $checks->count() === 1 ? $checks->first() : [];
            $covered = $units->isNotEmpty() && $checks->count() === 1
                && ($check['coverage_complete'] ?? false) === true
                && ($check['preserves_constraints'] ?? false) === true;
            if (! $covered) {
                $reasons[] = 'request_not_independently_covered:'.$id;
            }
            if (! in_array($check['verdict'] ?? null, ['supported'], true)) {
                $reasons[] = 'request_has_unresolved_evidence:'.$id;
            }
            $rule = self::RULES[$request['operation']] ?? null;
            $article = $rule ? $articles->firstWhere('key', $rule[0]) : null;
            $references = (array) ($check['policy_evidence'] ?? []);
            $attributed = $article !== null && collect($references)->contains(fn ($ref) => is_array($ref)
                && ($ref['id'] ?? null) === $article->id && ($ref['version'] ?? null) === $article->version);
            $unitHasEvidence = $article !== null && $units->contains(fn ($unit) => in_array($article->id, (array) ($unit['policy_ids'] ?? []), true)
                && in_array($request['intent'], (array) ($unit['covered_intents'] ?? []), true)
                && empty($unit['essential_unknowns']));
            $canSupport = $covered && $rule !== null && $request['kind'] === 'modification'
                && in_array($request['part'], $rule[1], true)
                && $request['target'] !== ''
                && $request['stage'] === 'before_production' && $request['material_requirement'] === 'none'
                && $request['product_sn'] === data_get($facts, 'product.sn')
                && filled(data_get($facts, 'product.sn'))
                && ! in_array(data_get($facts, 'product.customizable'), [false, 0, '0'], true)
                && $article?->status === 'verified' && $article?->knowledge_type === 'policy'
                && $article?->automation_tier !== 'manual_only'
                && in_array($article?->id, $usedPolicyIds, true)
                && $attributed && $unitHasEvidence
                && ($check['verdict'] ?? null) === 'supported'
                && ($check['material_and_stage_verified'] ?? false) === true;
            $guidance = data_get($facts, 'operator_guidance', []);
            $guidanceText = $guidance['text'] ?? null;
            // Completion supplies this fact from the current question, never from the model payload.
            $guidanceSupports = $covered && $request['kind'] === 'modification'
                && $request['target'] !== '' && $request['stage'] === 'before_production'
                && $request['product_sn'] === data_get($facts, 'product.sn')
                && filled(data_get($facts, 'product.sn'))
                && ($guidance['source'] ?? null) === 'admin_supplement'
                && ($guidance['scope'] ?? null) === 'current_question_only'
                && is_int($guidance['updated_by'] ?? null) && $guidance['updated_by'] > 0
                && is_string($guidanceText) && trim($guidanceText) !== ''
                && ($review['guidance_conflicts'] ?? null) === []
                && in_array($request['intent'], (array) ($review['guidance_supported_intents'] ?? []), true)
                && ($check['verdict'] ?? null) === 'supported'
                && ($check['material_and_stage_verified'] ?? false) === true
                && $units->contains(function ($unit) use ($request, $guidanceText): bool {
                    return ($unit['request_ids'] ?? null) === [$request['id']]
                        && in_array($request['intent'], (array) ($unit['covered_intents'] ?? []), true)
                        && ! empty($unit['supported_answer_points']) && empty($unit['essential_unknowns'])
                        && collect($unit['guidance_evidence'] ?? [])->contains(fn ($evidence) => is_array($evidence)
                            && ($evidence['intent'] ?? null) === $request['intent']
                            && is_string($evidence['quote'] ?? null) && trim($evidence['quote']) !== ''
                            && str_contains($guidanceText, $evidence['quote']));
                });
            $details[] = ['request_id' => $id, 'intent' => $request['intent'], 'supported' => $canSupport || $guidanceSupports, 'policy_id' => $article?->id, 'policy_version' => $article?->version, 'evidence_source' => $canSupport ? 'verified_policy' : ($guidanceSupports ? 'operator_guidance' : null)];
        }
        foreach (array_intersect($intents, self::ALTERATION_INTENTS) as $intent) {
            $rows = array_values(array_filter($details, fn ($row) => $row['intent'] === $intent));
            if ($rows !== [] && collect($rows)->every(fn ($row) => $row['supported'])) {
                $supported[] = $intent;
            } else {
                $reasons[] = 'request_evidence_requires_review:'.$intent;
            }
        }
        if (($review['request_decomposition_complete'] ?? false) !== true || $requests === []) {
            $reasons[] = 'request_decomposition_unverified';
        }

        return ['supported_intents' => $supported, 'reasons' => array_values(array_unique($reasons)), 'requests' => $details];
    }
}
