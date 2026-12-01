<?php

namespace App\Services\CustomerContacts;

use RuntimeException;

/** Frozen first-letter evidence only. Refresh and all writes belong to the outer executor. */
class FirstContactAgentTools
{
    public function read(string $name, array $input, array $run, $files): array
    {
        return match ($name) {
            'read_case' => ['kind' => 'first_contact', 'scope' => $run['scope'], 'scenario' => $input['scenario'],
                'sources' => $input['assessment']['sources'], 'input_hash' => $run['input_hash'],
                'candidate' => $run['phase'] === 'reviewer' ? $files->read('candidate') : null],
            'read_order' => $input['facts'],
            'read_contact' => ['contacts' => data_get($input, 'facts.snapshot.contacts', []),
                'histories' => data_get($input, 'facts.snapshot.histories', [])],
            'read_conversation' => $input['communication'],
            'read_policy' => ['instructions' => file_get_contents(resource_path('agents/contact-first/policy.md')),
                'context' => $input['mail_context'], 'review_checks' => FirstContactAgentDraft::CHECKS],
            'read_capabilities' => ['business_writes' => false, 'frozen_evidence' => true,
                'permitted' => 'Investigate frozen case and draft/review one first-contact letter only.',
                'unavailable' => ['send', 'cancel', 'refund', 'split', 'release', 'pause', 'unrestricted_shell', 'live_policy_fetch']],
            default => throw new RuntimeException('Tool is not available for a first-contact draft.'),
        };
    }
}
