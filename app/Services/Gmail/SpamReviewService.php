<?php

namespace App\Services\Gmail;

use App\Models\GmailSpamReview;
use App\Models\GmailSpamReviewRun;
use App\Models\Mailbox;
use App\Models\Message;
use Illuminate\Http\Client\RequestException;
use RuntimeException;
use Throwable;

class SpamReviewService
{
    public function __construct(
        private readonly SpamClassifier $classifier,
        private readonly GmailMessageParser $parser,
        private readonly SpamForwarder $forwarder,
    ) {}

    public function scan(string $email, GwsClient $gmail, ?int $days, bool $restore, int $pageLimit = 100, ?callable $progress = null, bool $forwardOnly = false): GmailSpamReviewRun
    {
        $run = GmailSpamReviewRun::create([
            'mailbox' => $email,
            'query' => $forwardOnly ? 'restored:pending-forward' : 'in:spam'.($days === null ? '' : " newer_than:{$days}d"),
        ]);
        $report = ['listed' => 0, 'analyzed' => 0, 'cached' => 0, 'customer' => 0, 'spam' => 0,
            'uncertain' => 0, 'restored' => 0, 'awaiting_restore' => 0, 'skipped' => 0, 'failed' => 0,
            'forwarded' => 0, 'forward_failed' => 0, 'forward_unknown' => 0, 'forward_skipped' => 0, 'findings' => []];
        try {
            $profile = $gmail->profile();
            if (strtolower((string) ($profile['emailAddress'] ?? '')) !== strtolower($email)) {
                throw new RuntimeException('Authorized mailbox does not match configured account. No mail processed.');
            }
            foreach (GmailSpamReview::where('mailbox', $email)->where('state', 'restoring')->get() as $pending) {
                $current = $gmail->getMessage($pending->gmail_message_id);
                if (! in_array('SPAM', $current['labelIds'] ?? [], true) && in_array('INBOX', $current['labelIds'] ?? [], true)) {
                    $pending->update(['state' => 'restored', 'restored_at' => now(), 'error' => null]);
                    $this->updateLocalLabels($pending, $email, $current['labelIds']);
                    $report['restored']++;
                    $report['findings'][] = ['review_id' => $pending->id, 'message_id' => $pending->gmail_message_id,
                        'subject' => $pending->subject, 'state' => 'restored', 'reason' => '已核实上次中断的恢复操作完成'];
                }
            }
            // Finish pagination before any mutation, so moving messages cannot skip result pages.
            $ids = $forwardOnly ? [] : $gmail->listSpamMessageIds($days, $pageLimit);
            $report['listed'] = count($ids);
            foreach ($ids as $index => $id) {
                try {
                    $raw = $gmail->getMessage($id);
                    if (($raw['id'] ?? null) !== $id) {
                        throw new RuntimeException('Gmail returned an unexpected message identity.');
                    }
                    if (! $this->isSpam($raw)) {
                        $report['skipped']++;

                        continue;
                    }
                    $data = $this->content($raw, $email);
                    $hash = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
                    $review = GmailSpamReview::firstOrNew(['mailbox' => $email, 'gmail_message_id' => $id]);
                    if ($review->content_hash !== $hash || $review->analysis === null) {
                        $review->fill(['content_hash' => $hash, 'gmail_thread_id' => $raw['threadId'] ?? null,
                            'subject' => $data['subject'], 'analysis' => null, 'verdict' => null, 'confidence' => null,
                            'state' => 'pending', 'error' => null, 'restored_at' => null, 'last_seen_at' => now()])->save();
                        $analysis = $this->classifier->classify($data);
                        $review->fill(['analysis' => $analysis, 'verdict' => $analysis['verdict'],
                            'confidence' => $analysis['confidence'], 'model' => $this->classifier->model(),
                            'state' => $analysis['verdict'] === 'spam' ? 'dismissed' : 'manual_review'])->save();
                        $report['analyzed']++;
                    } else {
                        $report['cached']++;
                    }
                    $analysis = $review->analysis;
                    $analysis['eligible_for_restore'] = $this->classifier->eligibleForRestore($analysis, $data);
                    $review->update(['analysis' => $analysis]);
                    $review->update(['last_seen_at' => now()]);
                    $report[$review->verdict]++;
                    if ($review->analysis['eligible_for_restore'] ?? false) {
                        if ($restore) {
                            $this->restore($review, $gmail, $email);
                            $report[$review->state === 'restored' ? 'restored' : 'skipped']++;
                        } else {
                            $review->update(['state' => 'awaiting_restore']);
                            $report['awaiting_restore']++;
                        }
                    }
                    if ($review->verdict !== 'spam') {
                        $report['findings'][] = ['review_id' => $review->id, 'message_id' => $id,
                            'subject' => $review->subject, 'verdict' => $review->verdict,
                            'confidence' => $review->confidence, 'state' => $review->state,
                            'reason' => $review->analysis['reason']];
                    }
                } catch (Throwable $exception) {
                    $report['failed']++;
                    $error = $this->safeError($exception);
                    GmailSpamReview::where('mailbox', $email)->where('gmail_message_id', $id)
                        ->update(['error' => $error]);
                    $report['findings'][] = ['message_id' => $id, 'state' => 'failed', 'error' => $error];
                }
                $progress?->__invoke(($index + 1).'/'.count($ids).' '.$id);
            }
            if (config('gmail_spam.forward_enabled') && ($restore || $forwardOnly)) {
                $report = array_replace($report, $this->forwarder->forwardPending($email, $gmail));
            }
            $run->update(['status' => ($report['failed'] + $report['forward_failed'] + $report['forward_unknown']) === 0 ? 'completed' : 'partial']);
        } catch (Throwable $exception) {
            $run->update(['status' => 'failed', 'error' => $this->safeError($exception)]);
        }
        $run->update(['report' => $report, 'finished_at' => now()]);
        if (! $run->needsNotification()) {
            $run->update(['notification_status' => 'skipped']);
        }

        return $run->refresh();
    }

    private function restore(GmailSpamReview $review, GwsClient $gmail, string $email): void
    {
        // Never re-restore a previously rescued message if a human/filter subsequently marks it spam.
        if ($review->restored_at !== null) {
            $review->update(['state' => 'reflagged_manual_review']);

            return;
        }
        $current = $gmail->getMessage($review->gmail_message_id);
        if (($current['id'] ?? null) !== $review->gmail_message_id) {
            throw new RuntimeException('Gmail returned an unexpected message identity before restore.');
        }
        if (! $this->isSpam($current)) {
            $review->update(['state' => 'already_not_spam', 'error' => null]);

            return;
        }
        if (hash('sha256', json_encode($this->content($current, $email), JSON_THROW_ON_ERROR)) !== $review->content_hash) {
            throw new RuntimeException('Message content changed since classification; no action taken.');
        }
        $review->update(['state' => 'restoring']);
        try {
            $gmail->restoreSpamMessage($review->gmail_message_id);
        } catch (Throwable $exception) {
            // A timeout may occur after Google committed the change. Reconcile before retrying.
            $after = $gmail->getMessage($review->gmail_message_id);
            if (in_array('SPAM', $after['labelIds'] ?? [], true) || ! in_array('INBOX', $after['labelIds'] ?? [], true)) {
                $review->update(['state' => 'restore_failed']);
                throw $exception;
            }
        }
        $after = $gmail->getMessage($review->gmail_message_id);
        if (in_array('SPAM', $after['labelIds'] ?? [], true) || ! in_array('INBOX', $after['labelIds'] ?? [], true)) {
            $review->update(['state' => 'restore_failed']);
            throw new RuntimeException('Gmail restore was not confirmed by a fresh read.');
        }
        $review->update(['state' => 'restored', 'restored_at' => now(), 'error' => null]);
        $this->updateLocalLabels($review, $email, $after['labelIds']);
    }

    private function updateLocalLabels(GmailSpamReview $review, string $email, array $labels): void
    {
        Message::where('gmail_message_id', $review->gmail_message_id)
            ->whereIn('mailbox_id', Mailbox::where('email', $email)->select('id'))
            ->update(['label_ids' => json_encode($labels, JSON_THROW_ON_ERROR)]);
    }

    private function isSpam(array $message): bool
    {
        $labels = $message['labelIds'] ?? [];

        return in_array('SPAM', $labels, true) && ! array_intersect(['TRASH', 'DRAFT', 'SENT'], $labels);
    }

    private function content(array $raw, string $email): array
    {
        $parsed = $this->parser->parse($raw, $email);
        $body = $parsed['body_text'] ?? html_entity_decode(strip_tags(
            preg_replace('/<(script|style)\b[^>]*>.*?<\/\1>/is', '', $parsed['body_html'] ?? '') ?? ''
        ), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return ['mailbox' => $email, 'from' => $parsed['from_address'], 'to' => $parsed['to_addresses'],
            'subject' => $parsed['subject'] ?? '', 'body' => mb_substr($body, 0, 24000),
            'authentication_results' => $parsed['raw_headers']['authentication-results'] ?? null,
            'truncated' => mb_strlen($body) > 24000];
    }

    private function safeError(Throwable $exception): string
    {
        // HTTP exceptions may contain request payloads. Keep only diagnostic category/status.
        if ($exception instanceof RequestException) {
            return 'MiniMax HTTP '.$exception->response->status().'; classification not completed.';
        }

        return mb_substr(preg_replace('/(?:Bearer\s+|ya29\.)\S+/i', '[redacted]', $exception->getMessage()) ?? 'Request failed', 0, 500);
    }
}
