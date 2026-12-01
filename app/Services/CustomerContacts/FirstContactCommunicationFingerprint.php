<?php

namespace App\Services\CustomerContacts;

/** Identity of communication requiring review; delivery/read receipts are not new messages. */
class FirstContactCommunicationFingerprint
{
    public const VERSION = 'messages.v2';

    public static function fromEvidence(array $communication, string $firstSentId): string
    {
        $ids = array_values(array_diff($communication['gmail_ids'], [$firstSentId]));
        $tickets = array_values(array_filter($communication['helpdesk_tickets'],
            fn ($ticket) => in_array($ticket['ID'], $communication['helpdesk_attention_ids'], true)));

        return self::make($ids, $tickets);
    }

    public static function make(array $gmailIds, array $tickets): string
    {
        $gmailIds = array_values(array_unique(array_map('strval', $gmailIds)));
        sort($gmailIds, SORT_STRING);
        $stableTickets = [];
        foreach ($tickets as $ticket) {
            $messages = [];
            foreach ($ticket['events'] ?? [] as $event) {
                if (($event['type'] ?? '') !== 'message') {
                    continue;
                }
                $body = (string) data_get($event, 'message.text', '');
                if ($body === '') {
                    $body = (string) data_get($event, 'message.richTextHtml', '');
                }
                $messages[] = [
                    'id' => (string) ($event['ID'] ?? ''),
                    'author_type' => data_get($event, 'author.type'),
                    'author_id' => data_get($event, 'author.ID'),
                    'private' => data_get($event, 'message.isPrivate'),
                    'body_hash' => hash('sha256', trim(str_replace(["\r\n", "\r"], "\n", $body))),
                    'attachments' => self::attachments($event),
                    'delivery_failures' => self::failures($event['deliveryStatus'] ?? null),
                ];
            }
            usort($messages, fn ($a, $b) => strcmp($a['id'], $b['id']));
            $stableTickets[] = [
                'id' => (string) $ticket['ID'],
                'requester' => strtolower((string) data_get($ticket, 'requester.email', '')),
                'messages' => $messages,
                'delivery_failures' => self::failures($ticket['deliveryStatus'] ?? null),
            ];
        }
        usort($stableTickets, fn ($a, $b) => strcmp($a['id'], $b['id']));

        return hash('sha256', json_encode([self::VERSION, $gmailIds, $stableTickets], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    private static function failures(mixed $statuses): array
    {
        if (is_string($statuses)) {
            $statuses = [['status' => $statuses]];
        }
        $failures = [];
        foreach (is_array($statuses) ? $statuses : [] as $status) {
            if (is_array($status) && in_array(strtolower((string) ($status['status'] ?? '')),
                ['failed', 'error', 'bounced', 'rejected', 'undeliverable'], true)) {
                $failures[] = ['recipient' => strtolower((string) ($status['entityID'] ?? '')), 'status' => strtolower($status['status'])];
            }
        }
        usort($failures, fn ($a, $b) => strcmp(json_encode($a), json_encode($b)));

        return $failures;
    }

    private static function attachments(array $event): array
    {
        $attachments = [];
        foreach ([...($event['attachments'] ?? []), ...data_get($event, 'message.attachments', [])] as $attachment) {
            $attachments[] = array_intersect_key($attachment, array_flip(['ID', 'id', 'name', 'fileName', 'size', 'contentType', 'contentHash']));
        }
        foreach ($attachments as &$attachment) {
            ksort($attachment);
        }
        unset($attachment);
        usort($attachments, fn ($a, $b) => strcmp(json_encode($a), json_encode($b)));

        return $attachments;
    }
}
