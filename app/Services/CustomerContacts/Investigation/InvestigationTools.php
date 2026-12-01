<?php

namespace App\Services\CustomerContacts\Investigation;

use App\Services\CustomerContacts\FirstContactAgentTools;
use App\Services\Gmail\GmailMessageParser;
use RuntimeException;
use Throwable;

/** Only case-scoped reads. Even the model's final plan is never executed here. */
class InvestigationTools
{
    public const READS = ['read_case', 'read_conversation', 'read_order', 'read_contact', 'read_policy', 'read_capabilities', 'read_gmail_message'];

    public function __construct(private readonly InvestigationStore $store, private readonly InvestigationEvidence $evidence) {}

    public function definitions(): array
    {
        return array_map(fn ($name) => ['name' => $name,
            'description' => match ($name) {
                'read_case' => 'Read the immutable case identity, frozen first-contact context and previous reviewed plan, if any.',
                'read_conversation' => 'Read full HelpDesk events in the original thread and related-thread metadata; refreshes scoped communication in live mode.',
                'read_order' => 'Read order, items, associated work orders, other blockers; refreshes facts in live mode.',
                'read_contact' => 'Read contact, final manufacturing requirements and operation history.',
                'read_policy' => 'Read the approved multi-dress workflow and its capability/authorization limits; not a site return-policy quotation.',
                'read_capabilities' => 'Read supported tools and explicit unsupported capabilities.',
                'read_gmail_message' => 'Read decoded body, headers and attachment metadata of one enumerated case Gmail message.',
            },
            'inputSchema' => ['type' => 'object', 'properties' => $name === 'read_gmail_message'
                ? ['message_id' => ['type' => 'string']] : new \stdClass,
                'required' => $name === 'read_gmail_message' ? ['message_id'] : [], 'additionalProperties' => false],
            'annotations' => ['readOnlyHint' => true, 'destructiveHint' => false, 'openWorldHint' => $name !== 'read_policy']], self::READS);
    }

    public function call(string $runId, string $phase, string $name, array $args): array
    {
        if (! in_array($phase, ['investigator', 'reviewer'], true) || ! in_array($name, self::READS, true)) {
            throw new RuntimeException('Unknown investigation phase or tool.');
        }
        if ($name === 'read_gmail_message' ? array_keys($args) !== ['message_id'] || ! is_string($args['message_id']) : $args !== []) {
            throw new RuntimeException('Invalid tool arguments.');
        }
        $files = $this->store->runStore($runId);
        $lock = $files->lock();
        try {
            $run = $files->read('run');
            if (($run['status'] ?? '') !== 'running' || ($run['phase'] ?? '') !== $phase) {
                throw new RuntimeException('Investigation is not active.');
            }
            $ledger = $files->read($phase.'-evidence') ?? [];
            if (count($ledger) >= config('contact_investigation.max_tool_calls')) {
                throw new RuntimeException('Investigation tool budget exhausted.');
            }
            $input = $files->read('input');
            $scope = $run['scope'];
            try {
                $data = $this->read($name, $args, $input, $run, $files);
                $result = ['status' => 'ok', 'data' => $data];
            } catch (Throwable $e) {
                // Remote errors may include customer data, URLs or credentials. Persist only category.
                $result = ['status' => 'unavailable', 'category' => class_basename($e),
                    'reason' => 'Required evidence could not be obtained; do not interpret as empty or completed.'];
            }
            $ref = $phase.':'.(count($ledger) + 1).':'.InvestigationEvidence::hash([$name, $args, $result]);
            $result['evidence_ref'] = $ref;
            $ledger[] = ['name' => $name, 'arguments' => $args, 'scope' => $scope, 'captured_at' => now()->toIso8601String(), 'result' => $result];
            $files->write($phase.'-evidence', $ledger);

            return $result;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function read(string $name, array $args, array $input, array $run, $files): array
    {
        if (($run['kind'] ?? '') === 'first_contact') {
            return app(FirstContactAgentTools::class)->read($name, $input, $run, $files);
        }
        $scope = $run['scope'];
        if ($run['mode'] === 'live' && in_array($name, ['read_order', 'read_conversation', 'read_contact'], true)) {
            $current = $this->evidence->collect($scope['order']);
            $this->evidence->scope($current, $scope['order'], $scope['contact_id'], $scope['thread_id']);
            if ($this->evidence->fingerprint($current) !== $run['input_hash']) {
                throw new RuntimeException('Case changed during investigation.');
            }
            $input = $current;
        }

        return match ($name) {
            'read_case' => ['scope' => $scope, 'first_contact' => $input['first_contact'] ?? null,
                // The new plan's derived human hold is not evidence that a colleague
                // took over between investigation and review. Both phases see the
                // same immutable starting state; effective hold stays in the ledger.
                'previous_plan' => $input['previous_plan'] ?? null, 'human_takeover' => $run['initial_human_takeover'] ?? false,
                'candidate_evidence' => $run['phase'] === 'reviewer' ? ($files->read('investigator-evidence') ?? []) : []],
            'read_order' => $input['facts'],
            'read_contact' => ['contacts' => data_get($input, 'facts.snapshot.contacts', []),
                'histories' => data_get($input, 'facts.snapshot.histories', [])],
            'read_conversation' => $this->conversation($input, $scope),
            'read_policy' => ['workflow_version' => 'multi-dress-followup.v1',
                'instructions' => file_get_contents(resource_path('agents/contact-followup/policy.md')),
                'site_policy' => data_get($input, 'facts.snapshot.policy'),
                'limitation' => 'No current site return-policy retrieval tool. Policy questions require human review; do not import another brand policy.'],
            'read_capabilities' => ['tools' => self::READS, 'business_writes' => false,
                'unavailable' => ['site_return_policy_fetch', 'attachments_content', 'payment_refund', 'shipping_or_production_promises'],
                'proposed_actions_only' => ['cancel_item', 'write_requirement', 'send_reply', 'append_note', 'complete_contact', 'release']],
            'read_gmail_message' => $this->gmail($input, $run, $args['message_id']),
        };
    }

    private function gmail(array $input, array $run, string $id): array
    {
        if (! in_array($id, data_get($input, 'communication.gmail_ids', []), true)) {
            throw new RuntimeException('Message is outside the current case.');
        }
        $raw = $run['mode'] === 'replay'
            ? ($input['gmail_messages'][$id] ?? throw new RuntimeException('Replay Gmail evidence unavailable.'))
            : $this->evidence->gmail($input, $id);
        if (($raw['id'] ?? '') !== $id) {
            throw new RuntimeException('Message identity mismatch.');
        }

        return ['id' => $id, 'thread_id' => $raw['threadId'] ?? null,
            'message' => app(GmailMessageParser::class)->parse($raw, (string) config('gmail.accounts.'.$run['scope']['site'].'.email', '')),
            'limitations' => ['Attachments listed but not downloaded or inspected. Sender direction is a parser hint, not identity proof.']];
    }

    private function conversation(array $input, array $scope): array
    {
        $thread = null;
        $related = [];
        foreach (data_get($input, 'communication.helpdesk_tickets', []) as $ticket) {
            if ($ticket['ID'] === $scope['thread_id']) {
                $thread = $ticket;
            } else {
                $related[] = $ticket;
            }
        }

        return ['thread' => $thread, 'related_threads' => $related,
            'gmail_ids' => data_get($input, 'communication.gmail_ids', []),
            'checks' => data_get($input, 'communication.checks', []), 'complete' => true];
    }
}
