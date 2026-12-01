<?php

namespace App\Services\CustomerContacts\Investigation;

use RuntimeException;

class InvestigationContract
{
    private static function object(array $properties): array
    {
        return ['type' => 'object', 'properties' => $properties, 'required' => array_keys($properties), 'additionalProperties' => false];
    }

    public static function planSchema(): array
    {
        $text = ['type' => 'string'];
        $strings = ['type' => 'array', 'items' => $text];

        return self::object([
            'schema_version' => ['type' => 'string', 'enum' => ['multi_dress.followup.plan.v1']],
            'case_key' => $text,
            'branch' => ['type' => 'string', 'enum' => ['keep_all', 'keep_one', 'change_spec', 'conditional', 'manual', 'no_reply', 'unclear']],
            'summary_zh' => $text,
            'customer_decisions' => ['type' => 'array', 'items' => self::object([
                'item_id' => ['type' => 'integer'], 'decision' => ['type' => 'string', 'enum' => ['keep', 'cancel', 'change', 'undecided']],
                'color' => $text, 'size' => $text, 'quantity' => ['type' => 'integer'], 'evidence_refs' => $strings,
            ])],
            'superseded_requests' => $strings,
            'unresolved_questions' => [...$strings, 'description' => 'Unanswered CUSTOMER questions or conditional decisions only. Internal financial processing is refund_followup, not a customer question.'],
            'requires_human_review' => ['type' => 'boolean'], 'human_review_reasons' => $strings,
            'customer_requirement_zh' => [...$text, 'description' => 'Clean final manufacturing decision only: item code/color/size/quantity, canceled items not made. No citations, evidence IDs, process or proposed-operation labels. Empty if unclear.'],
            'internal_note_zh' => $text,
            'reply' => self::object(['mode' => ['type' => 'string', 'enum' => ['reply', 'acknowledge', 'no_reply']],
                'subject' => $text, 'body_en' => $text, 'body_zh' => $text]),
            'refund_followup' => self::object(['needed' => ['type' => 'boolean'],
                'status' => ['type' => 'string', 'enum' => ['not_applicable', 'pending_review', 'existing']], 'note_zh' => $text]),
            'proposed_actions' => ['type' => 'array', 'items' => self::object([
                'id' => $text,
                'type' => ['type' => 'string', 'enum' => ['adjust_item', 'cancel_item', 'write_requirement', 'send_reply', 'append_note',
                    'complete_contact', 'release', 'followup_refund', 'followup_notify', 'human_handoff']],
                'item_id' => ['type' => ['integer', 'null']], 'description_zh' => $text, 'depends_on' => $strings,
            ])],
            'evidence_refs' => $strings, 'missing_evidence' => $strings,
        ]);
    }

    public static function reviewSchema(): array
    {
        return self::object(['case_key' => ['type' => 'string'], 'plan_sha256' => ['type' => 'string'],
            'approved' => ['type' => 'boolean'], 'checks' => self::object(array_fill_keys([
                'investigation_complete', 'latest_intent', 'item_mapping', 'policy_scope', 'reply_truthful',
                'friendly_tone', 'language_equivalence', 'requirement_complete', 'action_dependencies', 'financial_followup',
            ], ['type' => 'boolean'])), 'issues' => ['type' => 'array', 'items' => ['type' => 'string']]]);
    }

    /** Enforce the full schema again locally, including CLI implementations that ignore --output-schema. */
    public function shape(mixed $value, array $schema): void
    {
        $type = $schema['type'];
        if (is_array($type)) {
            if ($value === null && in_array('null', $type, true)) {
                return;
            }
            $type = 'integer';
        }
        $valid = match ($type) {
            'object' => is_array($value) && ($value === [] || ! array_is_list($value)),
            'array' => is_array($value) && array_is_list($value) && count($value) <= 100,
            'string' => is_string($value) && strlen($value) <= 48000,
            'integer' => is_int($value), 'boolean' => is_bool($value), default => false,
        };
        if (! $valid || (isset($schema['enum']) && ! in_array($value, $schema['enum'], true))) {
            throw new RuntimeException('Investigation output violates its schema.');
        }
        if ($type === 'object') {
            $actual = array_keys($value);
            $expected = array_keys($schema['properties']);
            sort($actual);
            sort($expected);
            if ($actual !== $expected) {
                throw new RuntimeException('Investigation output has missing or extra fields.');
            }
            foreach ($schema['properties'] as $key => $child) {
                $this->shape($value[$key], $child);
            }
        } elseif ($type === 'array') {
            foreach ($value as $child) {
                $this->shape($child, $schema['items']);
            }
        }
    }

    public function validatePlan(array $plan, array $run, array $input, array $ledger): array
    {
        $this->shape($plan, self::planSchema());
        if ($plan['case_key'] !== $run['scope']['case_key'] || $plan['requires_human_review'] !== true) {
            throw new RuntimeException('Plan identity or required human review is invalid.');
        }
        $this->coverage($ledger);
        $refs = array_column(array_column($ledger, 'result'), 'evidence_ref');
        foreach ([$plan['evidence_refs'], ...array_column($plan['customer_decisions'], 'evidence_refs')] as $used) {
            if ($used === [] || array_diff($used, $refs) !== []) {
                throw new RuntimeException('Plan cites missing or fabricated evidence.');
            }
        }
        $okRefs = array_column(array_column(array_filter($ledger, fn ($e) => data_get($e, 'result.status') === 'ok'), 'result'), 'evidence_ref');
        foreach ($plan['customer_decisions'] as $decision) {
            if (array_diff($decision['evidence_refs'], $okRefs) !== []) {
                throw new RuntimeException('Item decision cites unavailable evidence.');
            }
        }
        $items = collect(data_get($input, 'facts.snapshot.items', []))->keyBy('id');
        $seen = [];
        foreach ($plan['customer_decisions'] as $decision) {
            $item = $items->get($decision['item_id']);
            if (! $item || in_array($decision['item_id'], $seen, true) || $decision['quantity'] < 1) {
                throw new RuntimeException('Plan item mapping is invalid.');
            }
            $seen[] = $decision['item_id'];
            if (in_array($plan['branch'], ['keep_all', 'keep_one'], true)
                && ($decision['size'] !== $item['size'] || $decision['color'] !== $item['color'] || $decision['quantity'] !== $item['quantity'])) {
                throw new RuntimeException('Simple branch changes item specifications.');
            }
        }
        if (in_array($plan['branch'], ['keep_all', 'keep_one'], true)) {
            $active = $items->filter(fn ($i) => $i['active'])->keys()->sort()->values()->all();
            sort($seen);
            $choices = array_count_values(array_column($plan['customer_decisions'], 'decision'));
            if ($active !== $seen || count($active) !== 2
                || ($plan['branch'] === 'keep_all' ? ($choices['keep'] ?? 0) !== 2
                    : (($choices['keep'] ?? 0) !== 1 || ($choices['cancel'] ?? 0) !== 1))) {
                throw new RuntimeException('Simple branch is incomplete or contradictory.');
            }
        }
        $actions = [];
        foreach ($plan['proposed_actions'] as $action) {
            if ($action['id'] === '' || isset($actions[$action['id']]) || array_diff($action['depends_on'], array_keys($actions)) !== []) {
                throw new RuntimeException('Action dependencies are invalid.');
            }
            if ($action['item_id'] !== null && ! $items->has($action['item_id'])) {
                throw new RuntimeException('Action targets an unknown item.');
            }
            if (in_array($action['type'], ['cancel_item', 'adjust_item'], true) && $action['item_id'] === null) {
                throw new RuntimeException('Item action requires a specific item.');
            }
            $actions[$action['id']] = $action;
        }
        $types = array_column($plan['proposed_actions'], 'type');
        foreach ($plan['proposed_actions'] as $action) {
            if ($action['type'] === 'cancel_item') {
                $decision = collect($plan['customer_decisions'])->firstWhere('item_id', $action['item_id']);
                if (($decision['decision'] ?? '') !== 'cancel') {
                    throw new RuntimeException('Cancellation contradicts the final item decision.');
                }
            }
            if (in_array($action['type'], ['release', 'complete_contact'], true)) {
                $ancestors = $this->ancestors($action, $actions);
                $required = ['write_requirement'];
                if ($plan['reply']['mode'] !== 'no_reply') {
                    $required[] = 'send_reply';
                }
                if (array_diff($required, $ancestors) !== [] || ($action['type'] === 'release' && ! in_array('complete_contact', $ancestors, true))) {
                    throw new RuntimeException('Completion/release dependencies omit a required verified step.');
                }
            }
        }
        if ((in_array('cancel_item', $types, true) || in_array('cancel', array_column($plan['customer_decisions'], 'decision'), true))
            && (! $plan['refund_followup']['needed'] || $plan['refund_followup']['status'] === 'not_applicable')) {
            throw new RuntimeException('Cancellation is missing its independent financial follow-up.');
        }
        if (in_array('release', $types, true) && ($plan['customer_requirement_zh'] === '' || ! in_array('write_requirement', $types, true))) {
            throw new RuntimeException('Release plan is missing final manufacturing requirements.');
        }
        foreach ([$plan['customer_requirement_zh'], $plan['reply']['body_en'], $plan['reply']['body_zh']] as $text) {
            if (preg_match('/(?:investigator|reviewer):\d+:[a-f0-9]{64}/', $text)) {
                throw new RuntimeException('Manufacturing requirements or customer emails contain internal evidence references.');
            }
        }
        if ($plan['reply']['mode'] === 'no_reply') {
            if ($plan['reply']['body_en'] !== '' || $plan['reply']['body_zh'] !== '' || in_array('send_reply', $types, true)) {
                throw new RuntimeException('No-reply plan contains a new email.');
            }
        } elseif (trim($plan['reply']['body_en']) === '' || trim($plan['reply']['body_zh']) === '') {
            throw new RuntimeException('Reply and translation must both be present.');
        }

        return $plan;
    }

    public function validateReview(array $review, array $plan, array $run, array $ledger): bool
    {
        $this->shape($review, self::reviewSchema());
        $this->coverage($ledger);
        if ($review['case_key'] !== $run['scope']['case_key'] || $review['plan_sha256'] !== InvestigationEvidence::hash($plan)) {
            throw new RuntimeException('Review is bound to another case or plan.');
        }

        return $review['approved'] && ! in_array(false, $review['checks'], true) && $review['issues'] === [];
    }

    private function coverage(array $ledger): void
    {
        $ok = array_column(array_filter($ledger, fn ($e) => data_get($e, 'result.status') === 'ok'), 'name');
        if (array_diff(['read_case', 'read_conversation', 'read_order', 'read_contact', 'read_policy', 'read_capabilities'], $ok) !== []) {
            throw new RuntimeException('Mandatory investigation or independent review evidence was not read.');
        }
    }

    private function ancestors(array $action, array $actions): array
    {
        $result = [];
        $pending = $action['depends_on'];
        $seen = [];
        while ($pending !== []) {
            $id = array_pop($pending);
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $parent = $actions[$id];
            $result[] = $parent['type'];
            array_push($pending, ...$parent['depends_on']);
        }

        return array_unique($result);
    }
}
