<?php

namespace App\Services\Gmail;

use App\Models\GmailSpamForward;
use App\Models\GmailSpamReview;
use RuntimeException;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Throwable;

class SpamForwarder
{
    public function __construct(private readonly GmailMessageParser $parser) {}

    /** Caller holds the shared gmail-spam-review lock and verifies the Gmail account identity. */
    public function forwardPending(string $mailbox, GwsClient $gmail): array
    {
        $recipient = strtolower(trim((string) config('gmail_spam.forward_to')));
        if (! preg_match('/^[0-9]+@tickets\.helpdesk\.com$/', $recipient)) {
            throw new RuntimeException('GMAIL_SPAM_FORWARD_TO must be a HelpDesk ticket intake address.');
        }
        $counts = ['forwarded' => 0, 'forward_failed' => 0, 'forward_unknown' => 0, 'forward_skipped' => 0];
        $reviews = GmailSpamReview::where('mailbox', $mailbox)->where('verdict', 'customer')
            ->where('state', 'restored')->whereNotNull('restored_at')->orderBy('id')->get();
        foreach ($reviews as $review) {
            if (! ($review->analysis['eligible_for_restore'] ?? false)) {
                continue;
            }
            $forward = GmailSpamForward::firstOrCreate(['gmail_spam_review_id' => $review->id, 'recipient' => $recipient], [
                'message_id_header' => 'csi-spam-'.hash('sha256', $mailbox.'|'.$review->gmail_message_id.'|'.$recipient).'@'.explode('@', $mailbox)[1],
            ]);
            if ($forward->state === 'sent') {
                continue;
            }
            try {
                if ($this->reconcile($forward, $gmail, $mailbox)) {
                    $counts['forwarded']++;

                    continue;
                }
                if (in_array($forward->state, ['sending', 'unknown'], true)) {
                    $forward->update(['state' => 'unknown', 'error' => 'Send outcome uncertain; no automatic resend. Verify Gmail Sent and HelpDesk.']);
                    $counts['forward_unknown']++;

                    continue;
                }
                $message = $gmail->getMessage($review->gmail_message_id);
                if (($message['id'] ?? null) !== $review->gmail_message_id) {
                    throw new RuntimeException('Original message identity mismatch.');
                }
                if (array_intersect(['SPAM', 'TRASH', 'DRAFT', 'SENT'], $message['labelIds'] ?? [])) {
                    $counts['forward_skipped']++;

                    continue;
                }
                $raw = $gmail->getRawMessage($review->gmail_message_id);
                if (($raw['id'] ?? null) !== $review->gmail_message_id || ! is_string($raw['raw'] ?? null)) {
                    throw new RuntimeException('Original RFC822 message was not returned.');
                }
                $original = base64_decode(strtr($raw['raw'], '-_', '+/'), true);
                if (! is_string($original) || $original === '') {
                    throw new RuntimeException('Invalid original RFC822 message.');
                }
                $mime = $this->buildMime($review, $message, $original, $forward);
                if (strlen($mime) > 24 * 1024 * 1024) {
                    throw new RuntimeException('Forward exceeds 24 MiB MIME limit; requires manual handling.');
                }
                $directory = storage_path('app/private/gmail-spam-forward');
                if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
                    throw new RuntimeException('Cannot create private forwarding directory.');
                }
                $path = tempnam($directory, 'forward-');
                if ($path === false) {
                    throw new RuntimeException('Cannot create private MIME file.');
                }
                try {
                    chmod($path, 0600);
                    if (file_put_contents($path, $mime) === false) {
                        throw new RuntimeException('Cannot write private MIME file.');
                    }
                    // Persist intent before the external side effect. A crash/timeout must not trigger a duplicate send.
                    $forward->update(['state' => 'sending', 'error' => null]);
                    $result = $gmail->sendMimeFile($path);
                    if (! is_string($result['id'] ?? null) || $result['id'] === '') {
                        throw new RuntimeException('Gmail send returned no message ID.');
                    }
                    $forward->update(['sent_message_id' => $result['id']]);
                    $sent = $gmail->getMessage($result['id']);
                    $this->verifySent($sent, $forward, $mailbox);
                    $this->markSent($forward, $result['id']);
                    $counts['forwarded']++;
                } finally {
                    @unlink($path);
                }
            } catch (Throwable) {
                if (in_array($forward->state, ['sending', 'unknown'], true)) {
                    $forward->update(['state' => 'unknown', 'error' => 'Gmail send outcome unconfirmed; reconcile before any resend.']);
                    try {
                        if ($this->reconcile($forward, $gmail, $mailbox)) {
                            $counts['forwarded']++;

                            continue;
                        }
                    } catch (Throwable) {
                        // Keep unknown; do not expose MIME bodies or credentials in error output.
                    }
                    $counts['forward_unknown']++;
                } else {
                    $forward->update(['state' => 'pending', 'error' => 'Forward preparation or reconciliation failed; no new send confirmed.']);
                    $counts['forward_failed']++;
                }
            }
        }

        return $counts;
    }

    public function buildMime(GmailSpamReview $review, array $message, string $original, GmailSpamForward $forward): string
    {
        $parsed = $this->parser->parse($message, $review->mailbox);
        $subject = preg_replace('/[\r\n]+/', ' ', $parsed['subject'] ?? '') ?: '(no subject)';
        $parts = preg_split('/\r?\n\r?\n/', $original, 2);
        if ($parts === false || count($parts) !== 2) {
            throw new RuntimeException('Original message has no RFC822 header/body boundary.');
        }
        // Preserve the complete MIME body, including HTML, inline images and original attachments.
        // Replace envelope headers only; no explanatory text or extra .eml attachment is inserted.
        $mimeHeaders = '';
        foreach (preg_split('/\r?\n(?![ \t])/', $parts[0]) ?: [] as $header) {
            if (preg_match('/^Content-(?:Type|Transfer-Encoding|Disposition|ID|Language):/i', $header)) {
                $mimeHeaders .= preg_replace('/\r?\n/', "\r\n", $header)."\r\n";
            }
        }
        $email = (new Email)->from($review->mailbox)->to($forward->recipient)
            ->replyTo(Address::create((string) $parsed['from_address']))
            ->subject('foward from spam: '.$subject);
        $email->getHeaders()->addIdHeader('Message-ID', $forward->message_id_header);
        $email->getHeaders()->addTextHeader('X-CSI-Spam-Original-Id', $review->gmail_message_id);

        return $email->getPreparedHeaders()->toString().$mimeHeaders."\r\n".$parts[1];
    }

    private function verifySent(array $sent, GmailSpamForward $forward, string $mailbox): void
    {
        $parsed = $this->parser->parse($sent, $mailbox);
        $to = strtolower(trim((string) $parsed['to_addresses']));
        $from = strtolower(Address::create((string) $parsed['from_address'])->getAddress());
        $sourceId = GmailSpamReview::findOrFail($forward->gmail_spam_review_id)->gmail_message_id;
        if (! in_array('SENT', $sent['labelIds'] ?? [], true)
            || ($parsed['raw_headers']['x-csi-spam-original-id'] ?? null) !== $sourceId
            || (! str_starts_with((string) $parsed['subject'], 'foward from spam: ')
                && ! str_starts_with((string) $parsed['subject'], '[转发spam] '))
            || $to !== $forward->recipient || $from !== strtolower($mailbox)) {
            throw new RuntimeException('Sent message identity or destination could not be confirmed.');
        }
    }

    private function reconcile(GmailSpamForward $forward, GwsClient $gmail, string $mailbox): bool
    {
        $sourceId = GmailSpamReview::findOrFail($forward->gmail_spam_review_id)->gmail_message_id;
        $ids = $forward->sent_message_id ? [$forward->sent_message_id]
            : $gmail->findSentForwardIds($forward->recipient, $forward->created_at->timestamp - 300);
        foreach ($ids as $id) {
            $sent = $gmail->getMessage($id);
            $parsed = $this->parser->parse($sent, $mailbox);
            if (($parsed['raw_headers']['x-csi-spam-original-id'] ?? null) !== $sourceId) {
                continue;
            }
            $this->verifySent($sent, $forward, $mailbox);
            $this->markSent($forward, $id);

            return true;
        }

        return false;
    }

    private function markSent(GmailSpamForward $forward, string $id): void
    {
        $forward->update(['state' => 'sent', 'sent_message_id' => $id, 'forwarded_at' => now(), 'error' => null]);
    }
}
