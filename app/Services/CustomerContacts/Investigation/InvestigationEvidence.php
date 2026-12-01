<?php

namespace App\Services\CustomerContacts\Investigation;

use App\Services\CustomerContacts\FirstContactCommunicationFingerprint;
use App\Services\CustomerContacts\FirstContactEvidence;
use App\Services\CustomerContacts\FirstContactStore;
use RuntimeException;

class InvestigationEvidence
{
    public function __construct(private readonly FirstContactEvidence $source, private readonly FirstContactStore $firstContact) {}

    public function collect(string $order): array
    {
        InvestigationStore::assertOrder($order);
        $facts = $this->source->facts($order);

        $first = $this->firstContact->read('order-'.$order);

        return ['facts' => $facts, 'communication' => $this->source->communication($facts),
            // Never hand the first-letter ledger's Confirm tokens or auth material to a model.
            'first_contact' => $first === null ? null : array_intersect_key($first, array_flip([
                'state', 'order_number', 'mail', 'facts', 'assessment', 'receipt', 'review_due_at', 'attempted_at',
            ]))];
    }

    public function scope(array $input, string $order, ?int $contactId, ?string $threadId): array
    {
        InvestigationStore::assertOrder($order);
        $i = data_get($input, 'facts.snapshot.identity', []);
        $expected = str_starts_with($order, 'dad') ? ['dressafford', 35] : ['ellenbridals', 36];
        if (($i['console_key'] ?? null) !== 'seawave' || ($i['order_number'] ?? null) !== $order
            || ($i['site_key'] ?? null) !== $expected[0] || (int) ($i['sid'] ?? 0) !== $expected[1]
            || data_get($input, 'facts.order.order_no') !== $order
            || (int) data_get($input, 'facts.order.site.id') !== $expected[1]
            || data_get($input, 'communication.complete') !== true) {
            throw new RuntimeException('Investigation identity or communication completeness is invalid.');
        }
        $contacts = array_values(array_filter(data_get($input, 'facts.snapshot.contacts', []),
            fn ($c) => ($c['source'] ?? '') === 'multi_dress' && ! ($c['deleted'] ?? false)
                && empty($c['deleted_at']) && ($contactId === null || (int) $c['id'] === $contactId)));
        $email = strtolower((string) data_get($input, 'facts.order.customer.email'));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Customer identity is unavailable.');
        }
        $threads = array_values(array_filter(data_get($input, 'communication.helpdesk_tickets', []), function ($t) use ($email, $order, $threadId) {
            return strtolower((string) data_get($t, 'requester.email')) === $email
                && ($threadId === null || ($t['ID'] ?? '') === $threadId)
                && preg_match('/\b'.preg_quote($order, '/').'\b/i', ($t['subject'] ?? '').' '.json_encode($t['events'] ?? [])) === 1;
        }));
        if (count($contacts) !== 1 || count($threads) !== 1) {
            throw new RuntimeException('Contact/thread is ambiguous; select an explicit matching contact and thread.');
        }

        return ['console' => 'sw', 'site' => $expected[0], 'sid' => $expected[1], 'order' => $order,
            'contact_id' => (int) $contacts[0]['id'], 'thread_id' => $threads[0]['ID'],
            'case_key' => 'sw:'.$expected[1].':'.$order.':'.$contacts[0]['id'].':'.$threads[0]['ID']];
    }

    public function fingerprint(array $input): string
    {
        $tickets = data_get($input, 'communication.helpdesk_tickets', []);
        $activities = array_map(fn ($t) => ['ID' => $t['ID'], 'assignment' => $t['assignment'] ?? null,
            'status' => $t['status'] ?? null, 'silo' => $t['silo'] ?? null,
            'drafts' => $t['drafts'] ?? null, 'draft' => $t['draft'] ?? null,
            'other_events' => array_values(array_filter($t['events'] ?? [], fn ($e) => ! in_array($e['type'] ?? '',
                ['message', 'delivery', 'deliveryStatus', 'read', 'silo'], true)))], $tickets);
        usort($activities, fn ($a, $b) => strcmp($a['ID'], $b['ID']));

        return self::hash(['facts' => $input['facts'], 'first_contact' => $input['first_contact'] ?? null,
            'activity' => $activities, 'messages' => FirstContactCommunicationFingerprint::make(
                data_get($input, 'communication.gmail_ids', []), $tickets)]);
    }

    public function gmail(array $input, string $id): array
    {
        if (! in_array($id, data_get($input, 'communication.gmail_ids', []), true)) {
            throw new RuntimeException('Gmail message is outside the current case.');
        }
        $client = $this->source->gmail(data_get($input, 'facts.snapshot.identity.site_key'));
        $this->source->verifyAccount(data_get($input, 'facts.snapshot.identity.site_key'), $client);
        $message = $client->getMessage($id);
        if (($message['id'] ?? '') !== $id) {
            throw new RuntimeException('Gmail message identity mismatch.');
        }

        return $message;
    }

    public static function hash(mixed $value): string
    {
        $canonical = function ($v) use (&$canonical) {
            if (! is_array($v)) {
                return $v;
            }
            if (! array_is_list($v)) {
                ksort($v);
            }

            return array_map($canonical, $v);
        };

        return hash('sha256', json_encode($canonical($value), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }
}
