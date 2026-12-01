<?php

namespace App\Services\ProductQuestions\Codex;

use App\Services\ProductQuestions\ProductQuestionFactContract;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

class Contract
{
    private static function object(array $properties): array
    {
        return ['type' => 'object', 'properties' => $properties, 'required' => array_keys($properties), 'additionalProperties' => false];
    }

    public static function planSchema(): array
    {
        $s = ['type' => 'string'];
        $list = ['type' => 'array', 'items' => $s];

        return self::object(['question_key' => $s, 'input_hash' => $s, 'customer_language' => $s,
            'answer_en' => $s, 'answer_localized' => $s, 'answer_zh' => $s, 'intents' => $list,
            'disposition' => ['type' => 'string', 'enum' => ['answerable', 'needs_confirmation', 'technical_failure']],
            'recommended_visible' => ['type' => 'boolean'], 'evidence_refs' => $list,
            'confirmation_questions' => $list, 'technical_issues' => $list]);
    }

    public function plan(array $plan, array $input, array $ledger): void
    {
        $this->keys($plan, array_keys(self::planSchema()['properties']));
        Validator::make($plan, ['question_key' => 'required|string', 'input_hash' => 'required|string',
            'customer_language' => 'required|string|max:20', 'answer_en' => 'present|string|max:20000',
            'answer_localized' => 'present|string|max:20000', 'answer_zh' => 'required|string|max:20000',
            'intents' => 'required|array|min:1', 'intents.*' => 'string',
            'disposition' => 'required|in:answerable,needs_confirmation,technical_failure',
            'recommended_visible' => 'required|boolean', 'evidence_refs' => 'required|array|min:1',
            'evidence_refs.*' => 'required|string', 'confirmation_questions' => 'present|array',
            'confirmation_questions.*' => 'string', 'technical_issues' => 'present|array', 'technical_issues.*' => 'string'])->validate();
        if ($plan['question_key'] !== $input['question_key'] || $plan['input_hash'] !== $input['input_hash']) {
            throw new RuntimeException('Candidate is bound to another input.');
        }
        $read = array_column(array_filter($ledger, fn ($e) => $e['ok']), 'tool');
        if (! in_array('read_case', $read, true)) {
            throw new RuntimeException('The original case was not read.');
        }
        $this->refs($plan['evidence_refs'], $ledger);
        // The agent distinguishes a missing essential fact from an unrelated failed read.
        // Raw tool failures stay in the ledger; they do not veto a supported answer.
        if ($plan['disposition'] === 'answerable' && ($plan['confirmation_questions'] || trim($plan['answer_en']) === '')) {
            throw new RuntimeException('Answerable candidate has unresolved requirements.');
        }
        if ($plan['disposition'] === 'needs_confirmation' && ! $plan['confirmation_questions']) {
            throw new RuntimeException('Missing specific business confirmation question.');
        }
        if ($plan['disposition'] === 'technical_failure' && ! $plan['technical_issues']) {
            throw new RuntimeException('Missing essential technical failure description.');
        }
        if ($plan['disposition'] !== 'needs_confirmation' && $plan['confirmation_questions']) {
            throw new RuntimeException('Business confirmation questions conflict with the disposition.');
        }
        $text = $plan['answer_en'].' '.$plan['answer_localized'];
        if (preg_match('/<\s*(?:script|iframe|object)|\bon\w+\s*=|(?:production\s+policy|policy\s+id)\s*[:#]?\s*\d/iu', $text)) {
            throw new RuntimeException('Unsafe markup or internal identifiers in candidate.');
        }
        if ($plan['recommended_visible'] && (app(ProductQuestionFactContract::class)->requiresPrivateReply($plan['intents'])
            || app(ProductQuestionFactContract::class)->containsPrivateIdentifier($text, null))) {
            throw new RuntimeException('Candidate contains private identifiers or order-specific facts.');
        }
        if ($plan['recommended_visible']) {
            preg_match_all('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/iu', $text, $emails);
            $allowed = strtolower((string) ($input['site']['customer_service_email'] ?? ''));
            foreach ($emails[0] as $email) {
                if (strtolower($email) !== $allowed) {
                    throw new RuntimeException('Public reply contains an unapproved email address.');
                }
            }
        }
    }

    private function keys(array $data, array $expected): void
    {
        if (array_diff(array_keys($data), $expected) || array_diff($expected, array_keys($data))) {
            throw new RuntimeException('Structured result has missing or extra fields.');
        }
    }

    private function refs(array $refs, array $ledger): void
    {
        $available = array_column(array_filter($ledger, fn ($e) => $e['ok']), 'ref');
        if (array_diff($refs, $available)) {
            throw new RuntimeException('Fabricated or failed evidence reference.');
        }
    }
}
