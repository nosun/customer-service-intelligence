<?php

namespace App\Services\CustomerContacts;

use Carbon\CarbonImmutable;
use RuntimeException;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

class FirstContactMail
{
    public function __construct(private readonly FirstContactEvidence $evidence) {}

    public function mime(array $mail): string
    {
        if ($mail['from'] !== config('gmail.accounts.'.$mail['site_key'].'.email') || ! filter_var($mail['to'], FILTER_VALIDATE_EMAIL)
            || hash('sha256', $mail['body']) !== $mail['content_hash']) {
            throw new RuntimeException('Frozen mail identity/hash mismatch.');
        }
        $message = (new Email)->from(new Address($mail['from'], 'Alex'))->replyTo($mail['from'])->to($mail['to'])->subject($mail['subject'])->text($mail['body']);
        $message->getHeaders()->addTextHeader('X-CSI-Contact', $mail['marker']);
        $message->getHeaders()->addTextHeader('X-CSI-Content-SHA256', $mail['content_hash']);

        return $message->toString();
    }

    public function send(array $mail, string $path): array
    {
        $client = $this->evidence->gmail($mail['site_key']);
        $this->evidence->verifyAccount($mail['site_key'], $client);
        $response = $client->sendMimeFile($path); // One attempt. Persisted intent already exists.
        if (empty($response['id'])) {
            throw new RuntimeException('Gmail returned no message ID.');
        }

        return $this->match($client->getMessage($response['id']), $mail);
    }

    public function reconcile(array $record): ?array
    {
        $mail = $record['mail'];
        $client = $this->evidence->gmail($mail['site_key']);
        $this->evidence->verifyAccount($mail['site_key'], $client);
        $ids = $client->listMessageIds('in:sent to:'.$mail['to'].' after:'.(strtotime($record['attempted_at']) - 300).' subject:"'.$mail['subject'].'"');
        $matches = [];
        foreach ($ids as $id) {
            try {
                $matches[] = $this->match($client->getMessage($id), $mail);
            } catch (\UnexpectedValueException) {
                // Similar subject alone does not identify our side effect.
            }
        }

        return count($matches) === 1 ? $matches[0] : null;
    }

    public function match(array $message, array $mail): array
    {
        $headers = [];
        foreach ($message['payload']['headers'] ?? [] as $h) {
            $headers[strtolower($h['name'])] = $h['value'];
        }
        $address = fn ($value) => strtolower(trim(preg_replace('/.*<([^>]+)>\s*$/', '$1', $value)));
        $body = base64_decode(strtr($message['payload']['body']['data'] ?? '', '-_', '+/'), true);
        $norm = fn ($v) => rtrim(str_replace("\r\n", "\n", $v), "\n")."\n";
        if (! in_array('SENT', $message['labelIds'] ?? [], true) || ($headers['x-csi-contact'] ?? '') !== $mail['marker']
            || ($headers['x-csi-content-sha256'] ?? '') !== $mail['content_hash']
            || ($headers['subject'] ?? '') !== $mail['subject'] || $address($headers['from'] ?? '') !== strtolower($mail['from'])
            || $address($headers['to'] ?? '') !== strtolower($mail['to']) || $address($headers['reply-to'] ?? '') !== strtolower($mail['from'])
            || ! str_contains($headers['from'] ?? '', 'Alex') || ! empty($headers['cc']) || ! empty($headers['bcc'])
            || ($message['payload']['mimeType'] ?? '') !== 'text/plain' || $body === false || $norm($body) !== $norm($mail['body'])
            || empty($headers['message-id']) || empty($message['id']) || empty($message['threadId']) || empty($message['internalDate'])) {
            throw new \UnexpectedValueException('Gmail SENT readback does not match frozen mail.');
        }

        return ['gmail_id' => $message['id'], 'thread_id' => $message['threadId'], 'rfc822_id' => $headers['message-id'],
            'sent_at' => CarbonImmutable::createFromTimestampMs($message['internalDate'])->toIso8601String()];
    }
}
