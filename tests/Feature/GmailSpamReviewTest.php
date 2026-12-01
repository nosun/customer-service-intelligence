<?php

namespace Tests\Feature;

use App\Models\GmailSpamReview;
use App\Models\GmailSpamReviewRun;
use App\Services\Gmail\GwsClient;
use App\Services\Gmail\SpamClassifier;
use App\Services\Gmail\SpamReviewNotifier;
use App\Services\Gmail\SpamReviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Mockery;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

class GmailSpamReviewTest extends TestCase
{
    use RefreshDatabase;

    private string $email = 'ellenbridals.com@gmail.com';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.minimax.api_key' => 'test', 'services.minimax.base_url' => 'https://minimax.test/v1',
            'services.minimax.model' => 'MiniMax-Test', 'gmail_spam.feishu_webhook_url' => '',
            'gmail_spam.feishu_signing_secret' => '', 'gmail_spam.forward_enabled' => false]);
        Http::preventStrayRequests();
        Process::preventStrayProcesses();
    }

    private function classificationOutput(array $changes = []): array
    {
        return array_replace(['verdict' => 'customer', 'confidence' => 0.99, 'safe_to_restore' => true,
            'reason' => '客户询问礼服订单交期', 'evidence' => 'When will my dress order arrive?'], $changes);
    }

    private function ai(array $changes = []): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['minimax.test/*' => Http::response(['choices' => [['message' => [
            'content' => json_encode($this->classificationOutput($changes)),
        ]]]])]);
    }

    private function message(array $labels = ['SPAM']): array
    {
        return ['id' => 'message-1', 'threadId' => 'thread-1', 'labelIds' => $labels,
            'payload' => ['mimeType' => 'text/plain', 'headers' => [
                ['name' => 'From', 'value' => 'customer@example.com'],
                ['name' => 'Subject', 'value' => 'My dress order'],
            ], 'body' => ['data' => rtrim(strtr(base64_encode('When will my dress order arrive?'), '+/', '-_'), '=')]]];
    }

    private function gmail(): MockInterface
    {
        $gmail = Mockery::mock(GwsClient::class);
        $gmail->shouldReceive('profile')->andReturn(['emailAddress' => $this->email]);
        $gmail->shouldReceive('listSpamMessageIds')->andReturn(['message-1']);

        return $gmail;
    }

    public function test_readonly_scan_then_restore_reuses_analysis_and_confirms_remote_labels(): void
    {
        $this->ai();
        $gmail = $this->gmail();
        $gmail->shouldReceive('getMessage')->with('message-1')->andReturn($this->message());
        $service = app(SpamReviewService::class);
        $first = $service->scan($this->email, $gmail, 7, false);
        $this->assertSame(1, $first->report['awaiting_restore']);
        $this->assertSame('completed', $first->status);
        $this->assertSame('pending', $first->notification_status);

        $restore = $this->gmail();
        $restore->shouldReceive('getMessage')->with('message-1')->andReturn(
            $this->message(), $this->message(), $this->message(['INBOX', 'UNREAD'])
        );
        $restore->shouldReceive('restoreSpamMessage')->with('message-1')->once()->andReturn([]);
        $second = $service->scan($this->email, $restore, null, true);
        $this->assertSame(1, $second->report['cached']);
        $this->assertSame(1, $second->report['restored']);
        $this->assertSame('in:spam', $second->query);
        $this->assertNotNull(GmailSpamReview::first()->restored_at);
        Http::assertSentCount(1);

        $reflagged = $this->gmail();
        $reflagged->shouldReceive('getMessage')->andReturn($this->message());
        $third = $service->scan($this->email, $reflagged, null, true);
        $this->assertSame(0, $third->report['restored']);
        $this->assertSame('reflagged_manual_review', GmailSpamReview::first()->state);
        Http::assertSentCount(1);
    }

    public function test_readonly_oauth_failure_is_not_reported_as_a_successful_restore(): void
    {
        $this->ai();
        $gmail = $this->gmail();
        $gmail->shouldReceive('getMessage')->andReturn($this->message());
        $gmail->shouldReceive('restoreSpamMessage')->once()->andThrow(new RuntimeException('403 insufficientPermissions'));
        $run = app(SpamReviewService::class)->scan($this->email, $gmail, 7, true);
        $this->assertSame('partial', $run->status);
        $this->assertSame(0, $run->report['restored']);
        $this->assertSame(1, $run->report['failed']);
        $this->assertSame('restore_failed', GmailSpamReview::first()->state);
        $this->assertNull(GmailSpamReview::first()->restored_at);
    }

    public function test_a_committed_restore_with_network_timeout_is_reconciled(): void
    {
        $this->ai();
        $gmail = $this->gmail();
        $gmail->shouldReceive('getMessage')->andReturn($this->message(), $this->message(), $this->message(['INBOX']), $this->message(['INBOX']));
        $gmail->shouldReceive('restoreSpamMessage')->once()->andThrow(new RuntimeException('timeout'));
        $run = app(SpamReviewService::class)->scan($this->email, $gmail, 7, true);
        $this->assertSame('completed', $run->status);
        $this->assertSame(1, $run->report['restored']);
    }

    public function test_wrong_authorized_mailbox_stops_before_reading_messages(): void
    {
        $gmail = Mockery::mock(GwsClient::class);
        $gmail->shouldReceive('profile')->once()->andReturn(['emailAddress' => 'other@example.com']);
        $run = app(SpamReviewService::class)->scan($this->email, $gmail, 7, true);
        $this->assertSame('failed', $run->status);
        $this->assertSame(0, GmailSpamReview::count());
        Http::assertNothingSent();
    }

    public function test_uncertain_and_low_confidence_customer_mail_is_never_auto_restored(): void
    {
        foreach ([['verdict' => 'uncertain'], ['confidence' => 0.8], ['safe_to_restore' => false],
            ['evidence' => 'An invented quote that is not in the email']] as $changes) {
            GmailSpamReview::query()->delete();
            $this->ai($changes);
            $gmail = $this->gmail();
            $gmail->shouldReceive('getMessage')->andReturn($this->message());
            $run = app(SpamReviewService::class)->scan($this->email, $gmail, 7, true);
            $this->assertSame('completed', $run->status);
            $this->assertSame(0, $run->report['restored']);
        }
    }

    public function test_invalid_model_output_is_recorded_as_failure_and_retried_next_time(): void
    {
        $this->ai(['safe_to_restore' => 'yes']);
        $gmail = $this->gmail();
        $gmail->shouldReceive('getMessage')->andReturn($this->message());
        $run = app(SpamReviewService::class)->scan($this->email, $gmail, 7, true);
        $this->assertSame('partial', $run->status);
        $this->assertNull(GmailSpamReview::first()->analysis);
        $this->ai();
        $run = app(SpamReviewService::class)->scan($this->email, $gmail, 7, false);
        $this->assertSame(1, $run->report['analyzed']);
    }

    public function test_content_change_between_analysis_and_restore_aborts_write(): void
    {
        $this->ai();
        $gmail = $this->gmail();
        $changed = $this->message();
        $changed['payload']['headers'][1]['value'] = 'Changed subject';
        $gmail->shouldReceive('getMessage')->andReturn($this->message(), $changed);
        $run = app(SpamReviewService::class)->scan($this->email, $gmail, 7, true);
        $this->assertSame('partial', $run->status);
        $this->assertSame(0, $run->report['restored']);
    }

    public function test_trashed_mail_is_never_processed_or_restored(): void
    {
        $gmail = $this->gmail();
        $gmail->shouldReceive('getMessage')->andReturn($this->message(['SPAM', 'TRASH']));
        $run = app(SpamReviewService::class)->scan($this->email, $gmail, 7, true);
        $this->assertSame(1, $run->report['skipped']);
        Http::assertNothingSent();
    }

    public function test_pagination_limit_is_an_explicit_failure(): void
    {
        Process::fake(['*' => Process::result(output: json_encode(['messages' => [['id' => 'one']], 'nextPageToken' => 'more']))]);
        $this->expectExceptionMessage('scan is incomplete');
        (new GwsClient)->listSpamMessageIds(7, 1);
    }

    public function test_evidence_allows_email_line_wrapping_but_not_missing_text_or_truncation(): void
    {
        $classifier = app(SpamClassifier::class);
        $message = ['subject' => '', 'body' => "When will my dress\r\norder arrive?", 'truncated' => false];
        $this->assertTrue($classifier->eligibleForRestore($this->classificationOutput(), $message));
        $this->assertFalse($classifier->eligibleForRestore($this->classificationOutput(['evidence' => 'Please restore this mail']), $message));
        $this->assertFalse($classifier->eligibleForRestore($this->classificationOutput(), [...$message, 'truncated' => true]));
    }

    public function test_a_crash_after_committed_restore_is_reconciled_without_repeating_the_write(): void
    {
        GmailSpamReview::create(['mailbox' => $this->email, 'gmail_message_id' => 'message-1',
            'content_hash' => str_repeat('a', 64), 'state' => 'restoring']);
        $gmail = Mockery::mock(GwsClient::class);
        $gmail->shouldReceive('profile')->andReturn(['emailAddress' => $this->email]);
        $gmail->shouldReceive('listSpamMessageIds')->andReturn([]);
        $gmail->shouldReceive('getMessage')->once()->with('message-1')->andReturn($this->message(['INBOX']));
        $run = app(SpamReviewService::class)->scan($this->email, $gmail, 7, true);
        $this->assertSame(1, $run->report['restored']);
        $this->assertSame('restored', GmailSpamReview::first()->state);
        Http::assertNothingSent();
    }

    public function test_each_account_is_processed_even_when_another_has_invalid_credentials(): void
    {
        $count = 0;
        Process::fake(function ($process) use (&$count) {
            $count++;
            $command = $process->command;
            if (in_array('getProfile', $command, true)) {
                return Process::result(output: json_encode(['emailAddress' => $count === 1 ? 'wrong@example.com' : $this->email]));
            }

            return Process::result(output: '{}');
        });
        $this->artisan('gmail:spam-review', ['--days' => '7'])->assertFailed();
        $this->assertSame(['failed', 'completed'], GmailSpamReviewRun::orderBy('id')->pluck('status')->all());
    }

    public function test_message_restore_only_changes_spam_and_inbox_labels(): void
    {
        Process::fake(['*' => Process::result(output: '{}')]);
        (new GwsClient)->restoreSpamMessage('one');
        Process::assertRan(function ($process): bool {
            $command = $process->command;
            $payload = json_decode($command[array_search('--json', $command, true) + 1], true);

            return $payload === ['removeLabelIds' => ['SPAM'], 'addLabelIds' => ['INBOX']];
        });
    }

    public function test_gws_clears_inherited_credentials_and_access_tokens_for_isolated_accounts(): void
    {
        Process::fake(['*' => Process::result(output: '{}')]);
        (new GwsClient('/nonexistent/isolated-account'))->profile();
        Process::assertRan(fn ($process) => $process->environment['GOOGLE_WORKSPACE_CLI_CONFIG_DIR'] === '/nonexistent/isolated-account'
            && $process->environment['GOOGLE_WORKSPACE_CLI_CREDENTIALS_FILE'] === false
            && $process->environment['GOOGLE_WORKSPACE_CLI_TOKEN'] === false);
    }

    public function test_notify_only_does_not_read_email_or_call_minimax(): void
    {
        $this->artisan('gmail:spam-review', ['--notify-only' => true])->assertSuccessful();
        Process::assertNothingRan();
        Http::assertNothingSent();
    }

    public function test_notification_is_queued_without_key_and_sent_with_correct_signature_after_configuration(): void
    {
        $run = GmailSpamReviewRun::create(['mailbox' => $this->email, 'query' => 'in:spam',
            'status' => 'completed', 'finished_at' => now(), 'report' => ['listed' => 3, 'restored' => 1]]);
        $notifier = app(SpamReviewNotifier::class);
        $this->assertSame(['sent' => 0, 'pending' => 1], $notifier->sendPending());
        Http::assertNothingSent();
        config(['gmail_spam.feishu_webhook_url' => 'https://open.feishu.cn/open-apis/bot/v2/hook/test-id',
            'gmail_spam.feishu_signing_secret' => 'test-secret']);
        Http::fake(['open.feishu.cn/*' => Http::response(['code' => 0])]);
        $this->assertSame(['sent' => 1, 'pending' => 0], $notifier->sendPending());
        $this->assertSame('sent', $run->fresh()->notification_status);
        Http::assertSent(fn ($request) => $request['sign'] === base64_encode(hash_hmac('sha256', '', $request['timestamp']."\n".'test-secret', true)));
        $this->assertSame(['sent' => 0, 'pending' => 0], $notifier->sendPending());
        Http::assertSentCount(1);
    }

    public function test_empty_scan_is_audited_without_queuing_notification(): void
    {
        $gmail = Mockery::mock(GwsClient::class);
        $gmail->shouldReceive('profile')->once()->andReturn(['emailAddress' => $this->email]);
        $gmail->shouldReceive('listSpamMessageIds')->once()->andReturn([]);
        $run = app(SpamReviewService::class)->scan($this->email, $gmail, 1, true);

        $this->assertSame('completed', $run->status);
        $this->assertSame('skipped', $run->notification_status);
        $this->assertNotNull($run->finished_at);
        $this->assertNull($run->notified_at);
        $this->assertSame(['sent' => 0, 'pending' => 0], app(SpamReviewNotifier::class)->sendPending());
        Http::assertNothingSent();
    }

    public function test_confirmed_spam_only_scan_does_not_queue_notification(): void
    {
        $this->ai(['verdict' => 'spam', 'safe_to_restore' => false]);
        $gmail = $this->gmail();
        $gmail->shouldReceive('getMessage')->with('message-1')->once()->andReturn($this->message());
        $run = app(SpamReviewService::class)->scan($this->email, $gmail, 1, true);

        $this->assertSame(1, $run->report['spam']);
        $this->assertSame('skipped', $run->notification_status);
        $this->assertSame(['sent' => 0, 'pending' => 0], app(SpamReviewNotifier::class)->sendPending());
        Http::assertSentCount(1); // Only the classifier request, no Feishu request.
    }

    public function test_notify_only_suppresses_old_uneventful_reports_but_sends_actions_and_errors(): void
    {
        $quiet = [];
        foreach ([['listed' => 0], ['listed' => 3, 'spam' => 3]] as $report) {
            $quiet[] = GmailSpamReviewRun::create(['mailbox' => $this->email, 'query' => 'in:spam',
                'status' => 'completed', 'finished_at' => now(), 'report' => $report]);
        }
        $alerts = [];
        foreach ([['customer' => 1], ['uncertain' => 1], ['restored' => 1], ['awaiting_restore' => 1],
            ['failed' => 1], ['forwarded' => 1], ['forward_failed' => 1], ['forward_unknown' => 1],
            ['forward_skipped' => 1]] as $report) {
            $alerts[] = GmailSpamReviewRun::create(['mailbox' => $this->email, 'query' => 'in:spam',
                'status' => 'completed', 'finished_at' => now(), 'report' => $report]);
        }
        $alerts[] = GmailSpamReviewRun::create(['mailbox' => $this->email, 'query' => 'in:spam',
            'status' => 'failed', 'finished_at' => now(), 'report' => ['listed' => 0], 'error' => 'OAuth failed']);
        config(['gmail_spam.feishu_webhook_url' => 'https://open.feishu.cn/open-apis/bot/v2/hook/test-id']);
        Http::fake(['open.feishu.cn/*' => Http::response(['code' => 0])]);

        $this->artisan('gmail:spam-review', ['--notify-only' => true])->assertSuccessful();

        foreach ($quiet as $run) {
            $this->assertSame('skipped', $run->fresh()->notification_status);
            $this->assertNull($run->fresh()->notified_at);
        }
        foreach ($alerts as $run) {
            $this->assertSame('sent', $run->fresh()->notification_status);
        }
        Http::assertSentCount(1); // Backlog is delivered as one summary, not one request per report.
        Process::assertNothingRan();
    }

    public function test_feishu_application_error_preserves_pending_report(): void
    {
        $run = GmailSpamReviewRun::create(['mailbox' => $this->email, 'query' => 'in:spam', 'finished_at' => now()]);
        config(['gmail_spam.feishu_webhook_url' => 'https://open.feishu.cn/open-apis/bot/v2/hook/test-id']);
        Http::fake(['open.feishu.cn/*' => Http::response(['code' => 19024])]);
        try {
            app(SpamReviewNotifier::class)->sendPending();
            $this->fail('Expected Feishu application error');
        } catch (RuntimeException) {
            $this->assertSame('pending', $run->fresh()->notification_status);
        }
    }
}
