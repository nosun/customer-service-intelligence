<?php

namespace App\Services\CustomerContacts;

use App\Services\CustomerContacts\Investigation\InvestigationEvidence;
use Carbon\CarbonImmutable;
use RuntimeException;
use Throwable;

/** Hourly deterministic first-contact executor, independent of the inactive n8n multi-dress prototype. */
class FirstContactAutomation
{
    private string $stage = 'scan';

    public function __construct(private readonly FirstContactStore $store, private readonly ConsoleContactReader $console,
        private readonly FirstContactEvidence $evidence, private readonly FirstContactPolicy $policy,
        private readonly FirstContactMail $mail, private readonly FirstContactNote $note, private readonly FirstContactNotifier $notifier,
        private readonly FirstContactAgentDraft $drafts) {}

    public function run(bool $execute, ?string $onlyOrder = null): array
    {
        if ($onlyOrder !== null && ! preg_match('/\A(?:dad|ebd)\d{8}-\d+\z/', $onlyOrder)) {
            throw new RuntimeException('Invalid first-contact order filter.');
        }
        $lock = $this->store->lock();
        try {
            if ($execute) {
                $consent = $this->store->read('authorization');
                if (! config('first_contact.enabled') || ($consent['id'] ?? '') !== config('first_contact.authorization_id')
                    || ($consent['template_version'] ?? '') !== config('first_contact.template_version') || ($consent['enabled'] ?? false) !== true) {
                    throw new RuntimeException('Automatic first contact is disabled or standing consent is missing.');
                }
                $this->importLegacy();
            }
            $this->evidence->assertEndpoint();
            $orders = [];
            $complete = false;
            for ($page = 1; $page <= (int) config('first_contact.page_limit', 100); $page++) {
                $batch = $this->console->candidates($page, 100);
                foreach ($batch['items'] as $contact) {
                    if (in_array($contact['source'] ?? '', FirstContactPolicy::SOURCES, true) && empty($contact['released_at']) && empty($contact['deleted_at'])
                        && in_array($contact['status'] ?? '', ['service', 'contact', 'customer'], true)
                        && in_array(data_get($contact, 'order.sid'), [35, 36], true)) {
                        $number = data_get($contact, 'order.number');
                        if (is_string($number) && preg_match('/\A(?:dad|ebd)\d{8}-\d+\z/', $number)) {
                            $orders[$number] = true;
                        }
                    }
                }
                if ($batch['complete']) {
                    $complete = true;
                    break;
                }
            }
            if (! $complete) {
                throw new RuntimeException('Console contact scan incomplete.');
            }
            foreach ($this->store->orders() as $record) {
                if (in_array($record['state'], ['sending', 'send_unknown', 'sent'], true)
                    && ($record['waiting_state'] ?? '') !== 'handled_by_colleague') {
                    $orders[$record['order_number']] = true;
                }
            }
            if ($onlyOrder !== null) {
                $orders = array_intersect_key($orders, [$onlyOrder => true]);
            }
            $report = ['started_at' => now()->toIso8601String(), 'mode' => $execute ? 'automatic' : 'dry_run',
                'console' => 'seawave', 'complete_scan' => true, 'orders' => [], 'errors' => 0];
            foreach (array_keys($orders) as $number) {
                try {
                    $this->stage = 'read_ledger';
                    $result = $this->process($number, $execute);
                    $report['orders'][] = $result;
                    if ($execute && in_array($result['decision'], ['already_sent', 'sent', 'handled_by_colleague', 'manual'], true)) {
                        $this->resolveFailure($number);
                    }
                } catch (Throwable $e) {
                    $diagnostic = FirstContactFailure::describe($this->stage, $e);
                    $report['errors']++;
                    $report['orders'][] = ['order' => $number, 'decision' => 'error', ...$diagnostic];
                    if ($execute) {
                        $previous = $this->store->read('failure-'.$number);
                        $this->store->write('failure-'.$number, ['state' => 'open', 'order' => $number,
                            'first_failed_at' => ($previous['state'] ?? '') === 'open' ? $previous['first_failed_at'] : now()->toIso8601String(),
                            'last_failed_at' => now()->toIso8601String(), 'diagnostic' => $diagnostic,
                            'occurrences' => (($previous['state'] ?? '') === 'open' ? $previous['occurrences'] : 0) + 1]);
                        $message = str_starts_with($this->stage, 'reply_monitor.')
                            ? '客户回复巡检读取失败，本轮核查未完成，后续巡检会重新读取；首信已发送，禁止重发。'
                            : '本单本轮流程发生异常并已停止；请核查私有诊断，禁止直接重发。';
                        $this->alert($number, 'execution_error', $message);
                    }
                }
            }
            if ($execute) {
                $report['notifications'] = $this->notify();
            }
            $report['finished_at'] = now()->toIso8601String();
            $this->store->write($execute ? 'latest-run' : 'latest-dry-run', $report);

            return $report;
        } catch (Throwable $e) {
            if ($execute) {
                $this->store->write('latest-run', ['mode' => 'automatic', 'complete_scan' => false, 'errors' => 1,
                    'error_type' => class_basename($e), 'finished_at' => now()->toIso8601String()]);
                $this->alert('scheduler', 'scan_failed', '每小时首轮任务检查失败；请核查服务日志及凭据。');
                try {
                    $this->notify();
                } catch (Throwable) {
                    // The original task failure remains visible in systemd and durable pending alerts.
                }
            }
            throw $e;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function process(string $number, bool $execute): array
    {
        $key = 'order-'.$number;
        $record = $this->store->read($key);
        if ($record && in_array($record['state'], ['sending', 'send_unknown'], true)) {
            if (! $execute) {
                return ['order' => $number, 'decision' => 'reconcile_only'];
            }
            $this->stage = 'send_reconciliation';
            $receipt = $this->mail->reconcile($record);
            if (! $receipt) {
                $this->alert($number, 'send_unknown', '首信发送结果待核实，只允许回查，不得重发。');

                return ['order' => $number, 'decision' => 'send_unknown'];
            }
            $record = $this->markSent($record, $receipt);
        }
        if ($record && $record['state'] === 'sent') {
            if (! $execute) {
                return ['order' => $number, 'decision' => 'already_sent', 'waiting_state' => $record['waiting_state'] ?? null];
            }
            if (($record['origin'] ?? '') !== 'legacy_verified_case') {
                $this->stage = 'console_note';
                $record = $this->note->record($record);
            }

            return $this->monitor($record);
        }
        $this->stage = 'first_contact.console';
        $facts = $this->evidence->facts($number);
        $assessment = $this->policy->assess($facts);
        if ($assessment['decision'] !== 'send') {
            if ($execute) {
                $this->alert($number, $assessment['reason'], '首轮需人工核查：'.$assessment['reason'].'。');
            }

            return ['order' => $number, ...$assessment];
        }
        $this->stage = 'first_contact.communication';
        $communication = $this->evidence->communication($facts);
        if (! $communication['clear']) {
            if ($execute) {
                $this->alert($number, 'existing_communication', '已有客户或客服往来，跳过自动首信，请人工核查。');
            }

            return ['order' => $number, 'decision' => 'manual', 'reason' => 'existing_communication'];
        }
        if (! $execute) {
            return ['order' => $number, 'decision' => 'would_draft_with_agent', 'sources' => $assessment['sources']];
        }
        // Every new first letter must pass the scoped Codex drafter AND independent
        // reviewer. Never fall back to the old fixed template when inference fails.
        $this->stage = 'agent_draft_and_review';
        $mail = $this->drafts->draft($facts, $assessment, $communication);
        $this->stage = 'before_send.console';
        $fresh = $this->evidence->facts($number);
        if ($this->hash($fresh) !== $this->hash($facts) || $this->policy->assess($fresh)['decision'] !== 'send') {
            throw new RuntimeException('Business facts changed during agent drafting.');
        }
        // Model work can take minutes: refresh communication AFTER drafting, and
        // compare messages, assignments and non-delivery activity before sending.
        $this->stage = 'before_send.communication';
        $freshCommunication = $this->evidence->communication($fresh);
        $fingerprints = app(InvestigationEvidence::class);
        if (! ($freshCommunication['clear'] ?? false)
            || $fingerprints->fingerprint(['facts' => $facts, 'communication' => $communication]) !== $fingerprints->fingerprint(['facts' => $fresh, 'communication' => $freshCommunication])
            || CarbonImmutable::parse($freshCommunication['captured_at'])->diffInSeconds(now(), true) > 60
            || $this->hash($this->evidence->facts($number)) !== $this->hash($facts)) {
            throw new RuntimeException('Communication or facts changed before first-contact send.');
        }
        $communication = $freshCommunication;
        $this->stage = 'before_send.validation';
        $this->drafts->assertSendable($mail, $fresh, $communication);
        $record = ['state' => 'sending', 'order_number' => $number, 'mail' => $mail, 'facts' => $facts,
            'assessment' => $assessment, 'communication_baseline' => $communication,
            'authorization_id' => config('first_contact.authorization_id'), 'attempted_at' => now()->toIso8601String(),
            'attempts' => 1, 'notes' => [], 'waiting_state' => 'pending_verification'];
        $mimePath = $this->store->directory().'/'.$number.'.eml';
        $this->stage = 'prepare_send';
        $mime = $this->mail->mime($mail);
        if (file_put_contents($mimePath, $mime, LOCK_EX) !== strlen($mime)) {
            throw new RuntimeException('Cannot freeze first-contact MIME.');
        }
        chmod($mimePath, 0600);
        $this->store->write($key, $record); // Durable intent BEFORE Gmail. Crashes always reconcile, never resend.
        try {
            $this->stage = 'gmail_send';
            $receipt = $this->mail->send($mail, $mimePath);
        } catch (Throwable $e) {
            $record['state'] = 'send_unknown';
            $record['error_type'] = class_basename($e);
            $this->store->write($key, $record);
            throw $e;
        }
        $record = $this->markSent($record, $receipt);
        $this->stage = 'console_note';
        $record = $this->note->record($record);
        if (! empty($record['attention']) || count(array_filter($record['notes'], fn ($note) => ($note['state'] ?? '') === 'written')) !== count($record['assessment']['contacts'])) {
            $this->alert($number, $record['attention'] ?? 'console_note_pending', '首信已发送，但内部记录尚需核查；请检查Console，禁止重发邮件。');
        }

        return ['order' => $number, 'decision' => 'sent', 'gmail_id' => $receipt['gmail_id'], 'note_states' => array_column($record['notes'], 'state')];
    }

    private function monitor(array $record): array
    {
        $number = $record['order_number'];
        $this->stage = 'reply_monitor.console';
        $facts = $this->evidence->facts($number);
        $live = collect($facts['snapshot']['contacts'])->keyBy('id');
        $handled = true;
        foreach ($record['assessment']['contacts'] as $old) {
            $c = $live->get($old['id']);
            if ($c && empty($c['released_at']) && empty($c['deleted_at']) && in_array($c['status'], ['customer', 'service', 'contact'], true)) {
                $handled = false;
                $baseline = $record['notes'][$old['id']]['readback'] ?? null;
                if (! $baseline || $this->contactHash($c) !== $this->contactHash($baseline)) {
                    $record['attention'] = 'colleague_activity_or_note_pending';
                }
            }
        }
        if ($handled) {
            $record['waiting_state'] = 'handled_by_colleague';
            $record['last_checked_at'] = now()->toIso8601String();
            $this->store->write('order-'.$number, $record);

            return ['order' => $number, 'decision' => 'handled_by_colleague'];
        }
        $this->stage = 'reply_monitor.communication';
        $communication = $this->evidence->communication($facts);
        $newIds = array_values(array_diff($communication['gmail_ids'], [$record['receipt']['gmail_id']]));
        $tickets = $communication['helpdesk_attention_ids'];
        $previousCommunication = $record['last_monitor_evidence'] ?? null;
        $record['last_monitor_evidence'] = $communication;
        $record['last_checked_at'] = now()->toIso8601String();
        // A previously conservative ticket alert may be resolved only by positive, current self-copy proof.
        $oldReview = $record['review'] ?? null;
        if (! $newIds && ! $tickets && $oldReview && empty($oldReview['gmail_ids']) && ! empty($oldReview['helpdesk_ticket_ids'])) {
            $currentTickets = collect($communication['helpdesk_tickets'])->keyBy('ID');
            $selfCopies = collect($oldReview['helpdesk_ticket_ids'])->every(function ($id) use ($currentTickets, $record, $facts) {
                $ticket = $currentTickets->get($id);

                return $ticket && $this->evidence->systemCopy($ticket, $record['mail']['site_key'], $record['order_number'], $facts);
            });
            if ($selfCopies) {
                $record['resolved_reviews'][] = [...$oldReview, 'resolved_at' => now()->toIso8601String(), 'resolution' => 'verified_original_system_self_copies'];
                unset($record['review']);
                $record['waiting_state'] = 'waiting_customer';
            }
        }
        if ($newIds || $tickets) {
            sort($newIds);
            $ticketEvidence = array_values(array_filter($communication['helpdesk_tickets'], fn ($t) => in_array($t['ID'], $tickets, true)));
            $fingerprint = FirstContactCommunicationFingerprint::make($newIds, $ticketEvidence);
            $this->migrateReviewAlert($record, $previousCommunication, $fingerprint);
            $acknowledgement = $record['review_acknowledgement'] ?? [];
            if (($acknowledgement['fingerprint'] ?? null) === $fingerprint
                && ($acknowledgement['reply_state'] ?? null) === 'verified_public_reply') {
                // A verified, human-approved reply handles this exact communication snapshot only.
                // A new message or colleague edit changes the fingerprint and must alert again.
                unset($record['review']);
                $record['waiting_state'] = empty($record['attention']) ? 'waiting_customer' : 'review_required';
                if (! empty($record['attention'])) {
                    $this->alert($number, $record['attention'], 'Console记录变化或首信写回未完成，请人工核查，避免与同事冲突。');
                }
            } else {
                $record['waiting_state'] = 'review_required';
                $record['review'] = ['reason' => 'new_customer_or_colleague_communication', 'gmail_ids' => $newIds,
                    'helpdesk_ticket_ids' => $tickets, 'fingerprint' => $fingerprint,
                    'fingerprint_version' => FirstContactCommunicationFingerprint::VERSION];
                $references = [];
                foreach ($ticketEvidence as $ticket) {
                    $messages = array_values(array_filter($ticket['events'] ?? [], fn ($event) => ($event['type'] ?? '') === 'message'));
                    usort($messages, fn ($a, $b) => strnatcmp((string) ($a['ID'] ?? ''), (string) ($b['ID'] ?? '')));
                    $last = $messages ? $messages[array_key_last($messages)] : null;
                    if ($last) {
                        $references[] = 'HelpDesk '.($ticket['shortID'] ?? $ticket['ID']).'，最新消息 #'.$last['ID'];
                    }
                }
                $reference = $references ? implode('；', $references) : 'Gmail消息 '.implode('、', $newIds);
                $this->alert($number, 'reply-'.$fingerprint, '检测到新的客户/客服往来（'.$reference.'），请核查HelpDesk并生成回复及后续操作预览。');
            }
        } elseif (! empty($record['attention'])) {
            $record['waiting_state'] = 'review_required';
            $this->alert($number, $record['attention'], 'Console记录变化或首信写回未完成，请人工核查，避免与同事冲突。');
        } elseif (CarbonImmutable::parse($record['review_due_at'])->isPast()) {
            $record['waiting_state'] = 'due_for_review';
            $text = in_array('customer_date_before_eta', $record['assessment']['sources'], true)
                ? 'ETA确认已等待48小时，保持暂停，请人工跟进。'
                : ($record['assessment']['dress_count'] === 2 ? '首信时两件确认已等待48小时，请核实原始命中也是两件、商品未变及无回复条件，再审核是否放行。' : '三件及以上确认已等待48小时，保持暂停，请人工跟进。');
            $this->alert($number, 'waiting_48h', $text);
        }
        $this->store->write('order-'.$number, $record);

        return ['order' => $number, 'decision' => 'already_sent', 'waiting_state' => $record['waiting_state']];
    }

    private function markSent(array $record, array $receipt): array
    {
        $record['state'] = 'sent';
        $record['receipt'] = $receipt;
        $record['waiting_state'] = 'waiting_customer';
        $record['review_due_at'] = CarbonImmutable::parse($receipt['sent_at'])->addHours(48)->toIso8601String();
        $this->store->write('order-'.$record['order_number'], $record);

        return $record;
    }

    private function resolveFailure(string $number): void
    {
        $failure = $this->store->read('failure-'.$number);
        if (($failure['state'] ?? '') === 'open') {
            $failure['state'] = 'resolved';
            $failure['resolved_at'] = now()->toIso8601String();
            $this->store->write('failure-'.$number, $failure);
        }
        $key = 'alert-'.hash('sha256', $number.':execution_error');
        $alert = $this->store->read($key);
        if ($alert && empty($alert['resolved_at'])) {
            $alert['resolved_at'] = now()->toIso8601String();
            $alert['resolution'] = 'subsequent_order_check_completed';
            if ($alert['state'] === 'pending') {
                $alert['state'] = 'skipped';
                $alert['skip_reason'] = 'recovered_before_notification';
            }
            $this->store->write($key, $alert);
        }
    }

    private function alert(string $number, string $key, string $message): void
    {
        $eventKey = $key;
        $key = 'alert-'.hash('sha256', $number.':'.$eventKey);
        if ($this->store->read($key)) {
            return;
        }
        $this->store->write($key, ['state' => 'pending', 'event_key' => $eventKey, 'requires_action' => true, 'created_at' => now()->toIso8601String(), 'order' => $number,
            'text' => "客服联系客户｜{$number}\n{$message}\n后续采用Shell审核，指定此订单即可生成预览；未经确认不发送后续回复、不放行、不取消或退款。"]);
    }

    private function notify(): array
    {
        $sent = 0;
        $pending = 0;
        foreach (glob($this->store->directory().'/alert-*.json') ?: [] as $path) {
            $key = basename($path, '.json');
            $alert = $this->store->read($key);
            if ($alert['state'] !== 'pending') {
                continue;
            }
            // Retire a queued success notice created before the action-only notification policy.
            if ($key === 'alert-'.hash('sha256', $alert['order'].':first_sent') || ($alert['requires_action'] ?? true) === false) {
                $alert['state'] = 'skipped';
                $alert['skip_reason'] = 'no_action_required';
                $this->store->write($key, $alert);

                continue;
            }
            if (str_starts_with($alert['event_key'] ?? '', 'reply-')) {
                $record = $this->store->read('order-'.$alert['order']);
                if (data_get($record, 'review.fingerprint') !== substr($alert['event_key'], 6)) {
                    $alert['state'] = 'skipped';
                    $alert['skip_reason'] = 'communication_already_handled_or_superseded';
                    $this->store->write($key, $alert);

                    continue;
                }
            }
            try {
                if ($this->notifier->send($alert['text'])) {
                    $alert['state'] = 'notified';
                    $alert['notified_at'] = now()->toIso8601String();
                    $this->store->write($key, $alert);
                    $sent++;
                } else {
                    $pending++;
                }
            } catch (Throwable) {
                $pending++;
            }
        }

        return ['sent' => $sent, 'pending' => $pending];
    }

    private function migrateReviewAlert(array $record, ?array $previousCommunication, string $fingerprint): void
    {
        $oldFingerprint = data_get($record, 'review.fingerprint');
        if (! $oldFingerprint || $oldFingerprint === $fingerprint || ! $previousCommunication
            || FirstContactCommunicationFingerprint::fromEvidence($previousCommunication, $record['receipt']['gmail_id']) !== $fingerprint) {
            return;
        }
        $oldKey = 'alert-'.hash('sha256', $record['order_number'].':reply-'.$oldFingerprint);
        $newKey = 'alert-'.hash('sha256', $record['order_number'].':reply-'.$fingerprint);
        $old = $this->store->read($oldKey);
        if (! $old) {
            return;
        }
        // Preserve successful notification receipts across the fingerprint upgrade; do not resend them.
        if (! $this->store->read($newKey)) {
            $this->store->write($newKey, [...$old, 'event_key' => 'reply-'.$fingerprint,
                'migrated_from' => $oldKey, 'fingerprint_version' => FirstContactCommunicationFingerprint::VERSION]);
        }
        if ($old['state'] === 'pending') {
            $old['state'] = 'skipped';
            $old['skip_reason'] = 'migrated_to_stable_message_identity';
            $this->store->write($oldKey, $old);
        }
    }

    private function importLegacy(): void
    {
        foreach (['eta-dad38389-20261114' => 'dad20261113-38389', 'multi-dress-dad38397-20261114' => 'dad20261114-38397'] as $dir => $number) {
            if ($this->store->read('order-'.$number)) {
                continue;
            }
            $base = storage_path('app/private/research/'.$dir);
            $read = fn ($file) => is_file($base.'/'.$file.'.json') ? json_decode(file_get_contents($base.'/'.$file.'.json'), true, 512, JSON_THROW_ON_ERROR) : null;
            $sent = $read('gmail-first-contact-send');
            $confirmed = $read('console-note-confirm');
            $current = $read('console-note-confirm-readback');
            if (($sent['state'] ?? '') !== 'verified_sent' || ($confirmed['state'] ?? '') !== 'verified_written' || ! isset($current['data'])) {
                throw new RuntimeException('Prior approved first-contact evidence missing; do not enable live automation.');
            }
            $c = $current['data'];
            $mail = $read('mail-preview');
            $record = ['origin' => 'legacy_verified_case', 'order_number' => $number, 'state' => 'sent', 'attempts' => 1,
                'mail' => ['site_key' => 'dressafford', 'subject' => $mail['subject'], 'body' => $mail['body_text']],
                'assessment' => ['contacts' => [$c], 'sources' => [$c['source']], 'dress_count' => $c['source'] === 'multi_dress' ? 2 : 1],
                'receipt' => array_intersect_key($sent, array_flip(['gmail_id', 'thread_id', 'sent_at'])),
                'review_due_at' => CarbonImmutable::parse($sent['sent_at'])->addHours(48)->toIso8601String(),
                'notes' => [$c['id'] => ['state' => 'written', 'readback' => $c]], 'waiting_state' => 'waiting_customer'];
            $this->store->write('order-'.$number, $record);
        }
    }

    private function contactHash(array $contact): string
    {
        return $this->hash(array_intersect_key($contact, array_flip(['id', 'version', 'status', 'recorder', 'internal_note', 'released_at',
            'deleted_at', 'customer_requirement', 'factory_reply', 'item_ids', 'work_order_ids'])));
    }

    private function hash(array $data): string
    {
        return hash('sha256', json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }
}
