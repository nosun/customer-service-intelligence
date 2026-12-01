<?php

namespace Tests\Feature;

use App\Services\CustomerContacts\ConsoleContactReader;
use App\Services\CustomerContacts\FirstContactAgentDraft;
use App\Services\CustomerContacts\FirstContactAutomation;
use App\Services\CustomerContacts\FirstContactCommunicationFingerprint;
use App\Services\CustomerContacts\FirstContactEvidence;
use App\Services\CustomerContacts\FirstContactMail;
use App\Services\CustomerContacts\FirstContactNote;
use App\Services\CustomerContacts\FirstContactNotifier;
use App\Services\CustomerContacts\FirstContactPolicy;
use App\Services\CustomerContacts\FirstContactStore;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\Support\MultiDressScenario;
use Tests\TestCase;

class FirstContactAutomationTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/csi-first-contact-test-'.bin2hex(random_bytes(8));
        config(['first_contact' => require config_path('first_contact.php'),
            'customer_contacts' => require config_path('customer_contacts.php'), 'gmail' => require config_path('gmail.php')]);
        config(['first_contact.directory' => $this->directory, 'first_contact.enabled' => true]);
        $this->travelTo(now()->setDate(2026, 11, 14)->setTime(10, 0));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);
        $this->travelBack();
        parent::tearDown();
    }

    public static function facts(): array
    {
        $s = MultiDressScenario::snapshot();
        $s['histories'] = [];
        $c = &$s['contacts'][0];
        $c += ['oid' => 900001, 'released_at' => null, 'deleted_at' => null, 'recorder' => '系统', 'blocks_assignment' => true,
            'order' => ['blocked' => true], 'customer_requirement' => '', 'item_ids' => [101, 102], 'work_order_ids' => [201, 202]];
        $s['histories'][] = ['case_id' => $c['id'], 'operation' => 'create', 'actor_id' => 'system',
            'after' => ['version' => 1, 'internal_note' => '']];

        return ['snapshot' => $s, 'order' => ['id' => 900001, 'order_no' => 'ebd20990101-1', 'site' => ['id' => 36],
            'customer' => ['name' => 'Jamie Example', 'email' => 'customer@example.invalid'],
            'status' => ['order_status' => 0, 'order_status_text' => '待处理', 'payment_status' => 1, 'shipping_status' => 0, 'refund_status' => 0],
            'notes' => [], 'time' => ['arrival_time' => '2099-02-02 10:00:00'], 'refunds' => []]];
    }

    public function test_two_dress_template_has_hold_48_hours_identity_and_no_hidden_release_rule(): void
    {
        $policy = app(FirstContactPolicy::class);
        $facts = self::facts();
        $a = $policy->assess($facts);
        $this->assertSame('send', $a['decision']);
        $mail = $policy->render($facts, $a);
        $this->assertSame('Important Update About Your Order ebd20990101-1', $mail['subject']);
        foreach (['Hi Jamie,', '48 hours', 'temporarily on hold', 'both dresses or just one', 'TEST-A', 'TEST-B', 'Alex', 'EllenBridals'] as $text) {
            $this->assertStringContainsString($text, $mail['body']);
        }
        $this->assertStringNotContainsString('automatically', $mail['body']);
    }

    public function test_combined_problem_generates_one_email_with_both_modules_and_three_dress_wording(): void
    {
        $f = self::facts();
        $f['snapshot']['items'][0]['quantity'] = 2;
        $c = $f['snapshot']['contacts'][0];
        $c['id'] = 302;
        $c['source'] = 'customer_date_before_eta';
        $c['status'] = 'service';
        $c['internal_note'] = '系统时间冲突';
        $f['snapshot']['contacts'][] = $c;
        $f['snapshot']['histories'][] = ['case_id' => 302, 'operation' => 'create', 'actor_id' => 'system',
            'after' => ['version' => 1, 'internal_note' => '系统时间冲突']];
        $f['order']['time']['customer_event_date'] = '2099-01-30';
        $p = app(FirstContactPolicy::class);
        $a = $p->assess($f);
        $this->assertSame('send', $a['decision']);
        $mail = $p->render($f, $a);
        foreach (['January 30, 2099', 'February 2, 2099', 'full refund', 'which dresses and quantities', '48 hours'] as $text) {
            $this->assertStringContainsString($text, $mail['body']);
        }
        $this->assertStringNotContainsString('both dresses', $mail['body']);
    }

    public function test_other_blockers_human_edits_notes_dates_and_production_prevent_sending(): void
    {
        $mutators = [
            fn (&$f) => $f['snapshot']['contacts'][0]['version'] = 2,
            fn (&$f) => $f['snapshot']['contacts'][0]['source'] = 'comment',
            fn (&$f) => $f['order']['notes']['customer_note'] = 'Need a change',
            fn (&$f) => $f['order']['status']['order_status_text'] = '生产中',
            fn (&$f) => $f['order']['production_started'] = true,
            fn (&$f) => $f['order']['time']['customer_event_date'] = '2099-01-01',
            fn (&$f) => $f['order']['time']['estimated_delivery_date'] = '2099-02-03',
            fn (&$f) => $f['snapshot']['histories'][] = ['case_id' => 301, 'operation' => 'edit'],
        ];
        foreach ($mutators as $mutate) {
            $f = self::facts();
            $mutate($f);
            $this->assertSame('manual', app(FirstContactPolicy::class)->assess($f)['decision']);
        }
    }

    public function test_system_self_copy_requires_exact_brand_subject_and_a_single_original_message(): void
    {
        $e = app(FirstContactEvidence::class);
        $ticket = ['requester' => ['email' => 'support@dressafford-service.com'],
            'subject' => 'Payment Notice at  Dress Afford',
            'events' => [['type' => 'message', 'author' => ['type' => 'client'],
                'message' => ['isPrivate' => false, 'text' => 'Payment for dad20261114-38397']], ['type' => 'silo']]];
        $this->assertTrue($e->systemCopy($ticket, 'dressafford', 'dad20261114-38397'));
        $ticket['events'][] = ['type' => 'message', 'author' => ['type' => 'client']];
        $this->assertFalse($e->systemCopy($ticket, 'dressafford', 'dad20261114-38397'));
        $summary = ['requester' => ['email' => 'support@dressafford-service.com'],
            'subject' => 'Important: Order Summary Regarding Your Order dad20261114-38397',
            'events' => [['type' => 'message', 'author' => ['type' => 'client'], 'message' => ['isPrivate' => false, 'text' => 'Your order details without a number']]]];
        $this->assertTrue($e->systemCopy($summary, 'dressafford', 'dad20261114-38397'));
        $summary['requester']['email'] = 'customer@example.invalid';
        $this->assertFalse($e->systemCopy($summary, 'dressafford', 'dad20261114-38397'));
    }

    public function test_send_unknown_is_reconciled_on_next_scan_and_never_resent(): void
    {
        $f = self::facts();
        [$runner, $store, $evidence, $transport, $notes] = $this->runner($f);
        $evidence->shouldReceive('facts')->andReturn($f);
        $evidence->shouldReceive('communication')->andReturn(['clear' => true, 'captured_at' => now()->toIso8601String(),
            'gmail_ids' => [], 'helpdesk_attention_ids' => [], 'helpdesk_tickets' => []]);
        $transport->shouldReceive('mime')->once()->andReturn('fixture MIME');
        $transport->shouldReceive('send')->once()->andReturnUsing(function () use ($store) {
            $this->assertSame('sending', $store->read('order-ebd20990101-1')['state']);
            throw new \RuntimeException('Connection lost');
        });
        $transport->shouldReceive('reconcile')->once()->andReturn(null);
        $notes->shouldNotReceive('record');
        $first = $runner->run(true);
        $this->assertSame(1, $first['errors']);
        $this->assertSame('send_unknown', $store->read('order-ebd20990101-1')['state']);
        $second = $runner->run(true);
        $this->assertSame('send_unknown', $second['orders'][0]['decision']);
    }

    public function test_fact_change_before_send_stops_without_a_send_intent(): void
    {
        $f = self::facts();
        [$runner, $store, $evidence, $transport] = $this->runner($f);
        $changed = $f;
        $changed['snapshot']['contacts'][0]['version'] = 2;
        $evidence->shouldReceive('facts')->twice()->andReturn($f, $changed);
        $evidence->shouldReceive('communication')->once()->andReturn(['clear' => true, 'captured_at' => now()->toIso8601String()]);
        $transport->shouldNotReceive('send');
        $this->assertSame(1, $runner->run(true)['errors']);
        $this->assertNull($store->read('order-ebd20990101-1'));
    }

    public function test_successful_send_is_not_repeated_and_new_reply_creates_a_review_alert(): void
    {
        $f = self::facts();
        [$runner, $store, $evidence, $transport, $notes] = $this->runner($f);
        $evidence->shouldReceive('facts')->andReturn($f);
        $evidence->shouldReceive('communication')->andReturn(
            ['clear' => true, 'captured_at' => now()->toIso8601String()],
            ['clear' => true, 'captured_at' => now()->toIso8601String()],
            ['clear' => false, 'captured_at' => now()->toIso8601String(), 'gmail_ids' => ['sent-id', 'reply-id'],
                'helpdesk_attention_ids' => [], 'helpdesk_tickets' => []]);
        $transport->shouldReceive('mime')->once()->andReturn('fixture MIME');
        $transport->shouldReceive('send')->once()->andReturn(['gmail_id' => 'sent-id', 'thread_id' => 'thread-id', 'sent_at' => now()->toIso8601String()]);
        $notes->shouldReceive('record')->andReturnUsing(function ($r) use ($f) {
            $r['notes'][301] = ['state' => 'written', 'readback' => $f['snapshot']['contacts'][0]];

            return $r;
        });
        $first = $runner->run(true);
        $this->assertSame('sent', $first['orders'][0]['decision']);
        $this->assertSame(['sent' => 0, 'pending' => 0], $first['notifications']);
        $second = $runner->run(true);
        $this->assertSame('review_required', $second['orders'][0]['waiting_state']);
        $this->assertSame(1, $second['notifications']['sent']);
        $this->assertSame(0, $runner->run(true)['notifications']['sent']);
        $record = $store->read('order-ebd20990101-1');
        $this->assertSame(['reply-id'], $record['review']['gmail_ids']);
        $this->assertSame(1, $record['attempts']);
    }

    public function test_targeted_check_does_not_process_other_sent_orders(): void
    {
        $f = self::facts();
        [$runner, $store, $evidence, $transport, $notes] = $this->runner($f);
        $other = ['order_number' => 'ebd20990101-2', 'state' => 'sent'];
        $store->write('order-ebd20990101-2', $other);
        $evidence->shouldReceive('facts')->once()->with('ebd20990101-1')->andReturn($f);
        $evidence->shouldReceive('communication')->once()->andReturn(['clear' => true]);
        $transport->shouldNotReceive('send');
        $notes->shouldNotReceive('record');
        $report = $runner->run(false, 'ebd20990101-1');
        $this->assertCount(1, $report['orders']);
        $this->assertSame('ebd20990101-1', $report['orders'][0]['order']);
        $this->assertSame('would_draft_with_agent', $report['orders'][0]['decision']);
        $this->assertSame($other, $store->read('order-ebd20990101-2'));
    }

    public function test_missing_standing_authorization_stops_before_remote_reads(): void
    {
        $notifier = Mockery::mock(FirstContactNotifier::class);
        $notifier->shouldReceive('send')->once()->with(Mockery::on(fn ($text) => str_contains($text, '客服联系客户｜scheduler')))->andReturn(true);
        $this->app->instance(FirstContactNotifier::class, $notifier);
        $this->expectException(\RuntimeException::class);
        try {
            app(FirstContactAutomation::class)->run(true);
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_failed_reply_monitor_records_private_diagnostics_then_recovers_without_resending_or_renotifying(): void
    {
        $f = self::facts();
        [$runner, $store, $evidence, $transport, $notes] = $this->runner($f);
        $number = 'ebd20990101-1';
        $store->write('order-'.$number, ['origin' => 'legacy_verified_case', 'state' => 'sent', 'order_number' => $number,
            'mail' => ['site_key' => 'ellenbridals'], 'assessment' => ['contacts' => $f['snapshot']['contacts'], 'sources' => ['multi_dress'], 'dress_count' => 2],
            'receipt' => ['gmail_id' => 'sent-id'], 'notes' => [301 => ['state' => 'written', 'readback' => $f['snapshot']['contacts'][0]]],
            'waiting_state' => 'waiting_customer', 'review_due_at' => now()->addHours(48)->toIso8601String()]);
        $request = new Request('GET', 'https://private-user:fixture-secret@api.helpdesk.com/v1/tickets?requester=customer@example.invalid');
        $root = new ConnectException('Authorization: Bearer fixture-secret', $request);
        $error = new ConnectionException('Sensitive exception text', 0, $root);
        $evidence->shouldReceive('facts')->andReturn($f);
        $calls = 0;
        $evidence->shouldReceive('communication')->andReturnUsing(function () use (&$calls, $error) {
            if (++$calls <= 2) {
                throw $error;
            }

            return ['gmail_ids' => ['sent-id'], 'helpdesk_attention_ids' => [], 'helpdesk_tickets' => []];
        });
        $transport->shouldNotReceive('send');
        $notes->shouldNotReceive('record');
        $first = $runner->run(true);
        $this->assertSame(1, $first['errors']);
        $this->assertSame(1, $first['notifications']['sent']);
        $diagnostic = $store->read('failure-'.$number)['diagnostic'];
        $this->assertSame('reply_monitor.communication', $diagnostic['stage']);
        $this->assertSame('https://api.helpdesk.com/v1/tickets', $diagnostic['endpoint']);
        $this->assertNull($diagnostic['curl_errno']);
        $this->assertTrue($diagnostic['retryable_read_failure']);
        $this->assertStringNotContainsString('fixture-secret', json_encode($first));
        $this->assertStringNotContainsString('customer@example.invalid', json_encode($diagnostic));
        $second = $runner->run(true);
        $this->assertSame(0, $second['notifications']['sent']);
        $this->assertSame(2, $store->read('failure-'.$number)['occurrences']);
        $third = $runner->run(true);
        $this->assertSame(0, $third['errors']);
        $this->assertSame(0, $third['notifications']['sent']);
        $this->assertSame('resolved', $store->read('failure-'.$number)['state']);
        $alert = $store->read('alert-'.hash('sha256', $number.':execution_error'));
        $this->assertSame('notified', $alert['state']);
        $this->assertNotEmpty($alert['resolved_at']);
        $this->assertSame('waiting_customer', $store->read('order-'.$number)['waiting_state']);
    }

    public function test_read_failure_recovers_to_manual_review_without_sending_a_stale_error_notification(): void
    {
        $f = self::facts();
        [$runner, $store, $evidence, $transport, $notes, $drafts] = $this->runner($f, notifySuccess: false);
        $number = 'ebd20990101-1';
        $evidence->shouldReceive('facts')->andReturn($f);
        $calls = 0;
        $evidence->shouldReceive('communication')->andReturnUsing(function () use (&$calls) {
            if (++$calls === 1) {
                throw new ConnectionException('Fixture connection failed');
            }

            return ['clear' => false];
        });
        $transport->shouldNotReceive('send');
        $notes->shouldNotReceive('record');
        $drafts->shouldNotReceive('draft');
        $first = $runner->run(true);
        $this->assertSame(1, $first['errors']);
        $this->assertSame(['sent' => 0, 'pending' => 1], $first['notifications']);
        $second = $runner->run(true);
        $this->assertSame(0, $second['errors']);
        $this->assertSame('manual', $second['orders'][0]['decision']);
        $this->assertSame('existing_communication', $second['orders'][0]['reason']);
        $this->assertSame(['sent' => 0, 'pending' => 1], $second['notifications']);
        $this->assertSame('resolved', $store->read('failure-'.$number)['state']);
        $error = $store->read('alert-'.hash('sha256', $number.':execution_error'));
        $this->assertSame('skipped', $error['state']);
        $this->assertSame('recovered_before_notification', $error['skip_reason']);
        $manual = $store->read('alert-'.hash('sha256', $number.':existing_communication'));
        $this->assertSame('pending', $manual['state']);
        $this->assertNull($store->read('order-'.$number));
    }

    public function test_agent_failure_has_no_fixed_template_fallback_or_send_intent(): void
    {
        $f = self::facts();
        [$runner, $store, $evidence, $transport, $notes, $drafts] = $this->runner($f);
        $evidence->shouldReceive('facts')->once()->andReturn($f);
        $evidence->shouldReceive('communication')->once()->andReturn(['clear' => true, 'captured_at' => now()->toIso8601String()]);
        $drafts->shouldReceive('draft')->once()->andThrow(new \RuntimeException('Model unavailable'));
        $transport->shouldNotReceive('send');
        $notes->shouldNotReceive('record');
        $this->assertSame(1, $runner->run(true)['errors']);
        $this->assertNull($store->read('order-ebd20990101-1'));
    }

    public function test_new_reply_while_agent_drafts_prevents_sending_the_old_first_letter(): void
    {
        $f = self::facts();
        [$runner, $store, $evidence, $transport, $notes] = $this->runner($f);
        $evidence->shouldReceive('facts')->twice()->andReturn($f);
        $evidence->shouldReceive('communication')->twice()->andReturn(
            ['clear' => true, 'captured_at' => now()->toIso8601String()],
            ['clear' => false, 'captured_at' => now()->toIso8601String(), 'gmail_ids' => ['new-reply']]);
        $transport->shouldNotReceive('send');
        $notes->shouldNotReceive('record');
        $this->assertSame(1, $runner->run(true)['errors']);
        $this->assertNull($store->read('order-ebd20990101-1'));
    }

    public function test_positive_system_copy_proof_resolves_a_conservative_alert_without_sending_a_letter(): void
    {
        $f = self::facts();
        [$runner, $store, $evidence, $transport, $notes] = $this->runner($f);
        $number = 'ebd20990101-1';
        $store->write('order-'.$number, ['state' => 'sent', 'order_number' => $number,
            'mail' => ['site_key' => 'ellenbridals'], 'assessment' => ['contacts' => $f['snapshot']['contacts'], 'sources' => ['multi_dress'], 'dress_count' => 2],
            'receipt' => ['gmail_id' => 'sent-id'], 'notes' => [301 => ['state' => 'written', 'readback' => $f['snapshot']['contacts'][0]]],
            'waiting_state' => 'review_required', 'review_due_at' => now()->addHours(48)->toIso8601String(),
            'review' => ['gmail_ids' => [], 'helpdesk_ticket_ids' => ['system-ticket'], 'fingerprint' => 'fixture']]);
        $evidence->shouldReceive('facts')->once()->andReturn($f);
        $evidence->shouldReceive('communication')->once()->andReturn(['gmail_ids' => ['sent-id'], 'helpdesk_attention_ids' => [],
            'helpdesk_tickets' => [['ID' => 'system-ticket']]]);
        $evidence->shouldReceive('systemCopy')->once()->andReturn(true);
        $transport->shouldNotReceive('send');
        $notes->shouldReceive('record')->once()->andReturnUsing(fn ($r) => $r);
        $result = $runner->run(true);
        $this->assertSame('waiting_customer', $result['orders'][0]['waiting_state']);
        $saved = $store->read('order-'.$number);
        $this->assertArrayNotHasKey('review', $saved);
        $this->assertSame('verified_original_system_self_copies', $saved['resolved_reviews'][0]['resolution']);
        $this->assertSame(['sent' => 0, 'pending' => 0], $result['notifications']);
    }

    public function test_empty_hourly_run_is_silent_and_retires_queued_success_notices(): void
    {
        [$runner, $store, $evidence, $transport, $notes] = $this->runner(self::facts(), empty: true);
        $evidence->shouldNotReceive('facts');
        $evidence->shouldNotReceive('communication');
        $transport->shouldNotReceive('send');
        $notes->shouldNotReceive('record');
        $number = 'ebd20990101-1';
        $key = 'alert-'.hash('sha256', $number.':first_sent');
        $store->write($key, ['state' => 'pending', 'order' => $number, 'text' => 'Old success notice']);
        $result = $runner->run(true);
        $this->assertSame([], $result['orders']);
        $this->assertSame(['sent' => 0, 'pending' => 0], $result['notifications']);
        $this->assertSame('skipped', $store->read($key)['state']);
        $this->assertSame('no_action_required', $store->read($key)['skip_reason']);
        $this->assertSame(['sent' => 0, 'pending' => 0], $runner->run(true)['notifications']);
    }

    public function test_reviewed_reply_stays_silent_but_a_new_customer_message_alerts_again(): void
    {
        $f = self::facts();
        [$runner, $store, $evidence, $transport, $notes] = $this->runner($f);
        $number = 'ebd20990101-1';
        $tickets = [['ID' => 'customer-ticket', 'events' => [['ID' => 0], ['ID' => 1]]]];
        $fingerprint = FirstContactCommunicationFingerprint::make(['customer-reply'], $tickets);
        $store->write('order-'.$number, ['state' => 'sent', 'order_number' => $number,
            'mail' => ['site_key' => 'ellenbridals'], 'assessment' => ['contacts' => $f['snapshot']['contacts'], 'sources' => ['multi_dress'], 'dress_count' => 2],
            'receipt' => ['gmail_id' => 'sent-id'], 'notes' => [301 => ['state' => 'written', 'readback' => $f['snapshot']['contacts'][0]]],
            'waiting_state' => 'review_required', 'review_due_at' => now()->subHour()->toIso8601String(),
            'review' => ['fingerprint' => 'previous-review'],
            'review_acknowledgement' => ['fingerprint' => $fingerprint, 'reply_state' => 'verified_public_reply']]);
        $alertKey = 'alert-'.hash('sha256', $number.':reply-'.$fingerprint);
        $store->write($alertKey, ['state' => 'pending', 'event_key' => 'reply-'.$fingerprint,
            'order' => $number, 'requires_action' => true, 'text' => 'Previously queued review']);
        $evidence->shouldReceive('facts')->andReturn($f);
        $evidence->shouldReceive('communication')->andReturn(
            ['gmail_ids' => ['sent-id', 'customer-reply'], 'helpdesk_attention_ids' => ['customer-ticket'], 'helpdesk_tickets' => $tickets],
            ['gmail_ids' => ['sent-id', 'customer-reply', 'new-reply'], 'helpdesk_attention_ids' => ['customer-ticket'], 'helpdesk_tickets' => $tickets]);
        $transport->shouldNotReceive('send');
        $notes->shouldReceive('record')->andReturnUsing(fn ($r) => $r);
        $first = $runner->run(true);
        $this->assertSame('waiting_customer', $first['orders'][0]['waiting_state']);
        $this->assertSame(['sent' => 0, 'pending' => 0], $first['notifications']);
        $this->assertArrayNotHasKey('review', $store->read('order-'.$number));
        $this->assertSame('skipped', $store->read($alertKey)['state']);
        $second = $runner->run(true);
        $this->assertSame('review_required', $second['orders'][0]['waiting_state']);
        $this->assertSame(1, $second['notifications']['sent']);
    }

    public function test_delivery_receipt_changes_preserve_legacy_notification_receipt_and_do_not_resend(): void
    {
        $f = self::facts();
        [$runner, $store, $evidence, $transport, $notes] = $this->runner($f);
        $number = 'ebd20990101-1';
        $ticket = ['ID' => 'customer-ticket', 'deliveryStatus' => 'sent', 'events' => [
            ['ID' => 0, 'type' => 'message', 'author' => ['type' => 'client'], 'message' => ['text' => 'Keep both', 'isPrivate' => false]],
            ['ID' => 1, 'type' => 'message', 'author' => ['type' => 'agent'], 'message' => ['text' => 'Policy reply', 'isPrivate' => false],
                'deliveryStatus' => [['entityID' => 'customer@example.invalid', 'status' => 'sent', 'date' => '2026-11-14T10:00:00Z']]],
        ]];
        $before = ['gmail_ids' => ['sent-id', 'customer-reply'], 'helpdesk_attention_ids' => ['customer-ticket'], 'helpdesk_tickets' => [$ticket]];
        $oldFingerprint = hash('sha256', json_encode([['customer-reply'], [$ticket]], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $oldKey = 'alert-'.hash('sha256', $number.':reply-'.$oldFingerprint);
        $store->write($oldKey, ['state' => 'notified', 'order' => $number, 'notified_at' => now()->toIso8601String(), 'text' => 'Already notified']);
        $store->write('order-'.$number, ['state' => 'sent', 'order_number' => $number,
            'mail' => ['site_key' => 'ellenbridals'], 'assessment' => ['contacts' => $f['snapshot']['contacts'], 'sources' => ['multi_dress'], 'dress_count' => 2],
            'receipt' => ['gmail_id' => 'sent-id'], 'notes' => [301 => ['state' => 'written', 'readback' => $f['snapshot']['contacts'][0]]],
            'waiting_state' => 'review_required', 'review_due_at' => now()->addHours(48)->toIso8601String(),
            'last_monitor_evidence' => $before, 'review' => ['fingerprint' => $oldFingerprint]]);
        $opened = $before;
        $opened['helpdesk_tickets'][0]['deliveryStatus'] = 'opened';
        $opened['helpdesk_tickets'][0]['events'][1]['deliveryStatus'][0]['status'] = 'opened';
        $opened['helpdesk_tickets'][0]['events'][1]['deliveryStatus'][0]['date'] = '2026-11-14T11:00:00Z';
        $reordered = $opened;
        $reordered['helpdesk_tickets'][0]['updatedAt'] = '2026-11-14T12:00:00Z';
        $reordered['helpdesk_tickets'][0]['events'] = array_reverse($reordered['helpdesk_tickets'][0]['events']);
        $newReply = $reordered;
        $newReply['helpdesk_tickets'][0]['events'][] = ['ID' => 2, 'type' => 'message', 'author' => ['type' => 'client'],
            'message' => ['text' => 'Keep both', 'isPrivate' => false]];
        $evidence->shouldReceive('facts')->andReturn($f);
        $evidence->shouldReceive('communication')->andReturn($opened, $reordered, $newReply);
        $transport->shouldNotReceive('send');
        $notes->shouldReceive('record')->andReturnUsing(fn ($r) => $r);
        $this->assertSame(0, $runner->run(true)['notifications']['sent']);
        $stable = $store->read('order-'.$number)['review']['fingerprint'];
        $stableKey = 'alert-'.hash('sha256', $number.':reply-'.$stable);
        $this->assertSame('notified', $store->read($stableKey)['state']);
        $this->assertSame($oldKey, $store->read($stableKey)['migrated_from']);
        $this->assertSame(0, $runner->run(true)['notifications']['sent']);
        $this->assertSame(1, $runner->run(true)['notifications']['sent']);
    }

    private function runner(array $facts, bool $empty = false, bool $notifySuccess = true): array
    {
        $store = app(FirstContactStore::class);
        $lock = $store->lock();
        $store->write('authorization', ['id' => config('first_contact.authorization_id'), 'template_version' => config('first_contact.template_version'), 'enabled' => true]);
        // Seed the two real legacy keys with inert terminal records; tests never read production evidence.
        foreach (['dad20261113-38389', 'dad20261114-38397'] as $number) {
            $store->write('order-'.$number, ['order_number' => $number, 'state' => 'test_terminal']);
        }
        flock($lock, LOCK_UN);
        fclose($lock);
        $console = Mockery::mock(ConsoleContactReader::class);
        $console->shouldReceive('candidates')->andReturn(['items' => $empty ? [] : [[...$facts['snapshot']['contacts'][0],
            'order' => ['sid' => 36, 'number' => 'ebd20990101-1']]], 'complete' => true]);
        $e = Mockery::mock(FirstContactEvidence::class);
        $e->shouldReceive('assertEndpoint');
        $mail = Mockery::mock(FirstContactMail::class);
        $notes = Mockery::mock(FirstContactNote::class);
        $notifier = Mockery::mock(FirstContactNotifier::class);
        $notifier->shouldReceive('send')->andReturn($notifySuccess);
        $drafts = Mockery::mock(FirstContactAgentDraft::class);
        $drafts->shouldReceive('draft')->byDefault()->andReturnUsing(fn ($f, $a) => app(FirstContactPolicy::class)->render($f, $a));
        $drafts->shouldReceive('assertSendable')->byDefault();

        return [new FirstContactAutomation($store, $console, $e, app(FirstContactPolicy::class), $mail, $notes, $notifier, $drafts), $store, $e, $mail, $notes, $drafts];
    }
}
