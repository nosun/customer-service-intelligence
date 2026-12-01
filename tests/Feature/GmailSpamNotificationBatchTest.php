<?php

namespace Tests\Feature;

use App\Models\GmailSpamReviewRun;
use App\Services\Gmail\SpamReviewNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class GmailSpamNotificationBatchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 11, 27)->setTime(2, 30));
        config(['gmail_spam.feishu_webhook_url' => 'https://open.feishu.cn/open-apis/bot/v2/hook/test-id',
            'gmail_spam.feishu_signing_secret' => '']);
        Http::preventStrayRequests();
    }

    private function failed(string $mailbox, string $date, string $error = 'Connection reset by peer'): GmailSpamReviewRun
    {
        return GmailSpamReviewRun::create(['mailbox' => $mailbox, 'query' => 'in:spam newer_than:1d',
            'status' => 'failed', 'created_at' => $date, 'finished_at' => $date,
            'error' => $error, 'report' => ['listed' => 0, 'failed' => 0]]);
    }

    public function test_eleven_queued_outages_are_sent_as_one_historical_summary_with_real_times_and_reasons(): void
    {
        $runs = collect();
        for ($i = 0; $i < 10; $i++) {
            $runs->push($this->failed($i % 2 === 0 ? 'support@example.com' : 'ellen@example.com', '2026-11-24 08:00:00'));
        }
        $runs->push($this->failed('ellen@example.com', '2026-11-27 02:00:14', 'invalid_grant: Token has been expired or revoked.'));
        Http::fake(['open.feishu.cn/*' => Http::response(['code' => 0])]);
        $this->assertSame(['sent' => 11, 'pending' => 0], app(SpamReviewNotifier::class)->sendPending());
        Http::assertSentCount(1);
        Http::assertSent(function ($request) {
            $text = $request['content']['text'];
            $this->assertStringContainsString('含历史补报', $text);
            $this->assertStringContainsString('11-24 16:00', $text);
            $this->assertStringContainsString('11-27 10:00', $text);
            $this->assertStringContainsString('未完成邮件检查', $text);
            $this->assertStringContainsString('网络或代理异常', $text);
            $this->assertStringContainsString('需要重新授权', $text);
            $this->assertStringNotContainsString('检查 0', $text);

            return true;
        });
        $this->assertSame(11, GmailSpamReviewRun::where('notification_status', 'sent')->count());
        $this->assertSame(['sent' => 0, 'pending' => 0], app(SpamReviewNotifier::class)->sendPending());
        Http::assertSentCount(1);
    }

    public function test_a_later_success_suppresses_old_startup_failures_but_keeps_customer_actions(): void
    {
        $old = $this->failed('support@example.com', '2026-11-24 08:00:00');
        $action = GmailSpamReviewRun::create(['mailbox' => 'support@example.com', 'query' => 'in:spam newer_than:1d',
            'status' => 'partial', 'created_at' => '2026-11-25 08:00:00', 'finished_at' => '2026-11-25 08:01:00',
            'error' => 'Some messages failed', 'report' => ['listed' => 3, 'restored' => 1, 'forward_failed' => 1]]);
        $success = GmailSpamReviewRun::create(['mailbox' => 'support@example.com', 'query' => 'in:spam newer_than:1d',
            'status' => 'completed', 'finished_at' => now(), 'report' => ['listed' => 2, 'spam' => 2]]);
        Http::fake(['open.feishu.cn/*' => Http::response(['code' => 0])]);
        $this->assertSame(['sent' => 1, 'pending' => 0], app(SpamReviewNotifier::class)->sendPending());
        $this->assertSame('superseded', $old->fresh()->notification_status);
        $this->assertNull($old->fresh()->notified_at);
        $this->assertSame('sent', $action->fresh()->notification_status);
        $this->assertSame('skipped', $success->fresh()->notification_status);
    }

    public function test_success_in_another_account_or_forward_only_does_not_hide_a_scan_failure(): void
    {
        $failure = $this->failed('ellen@example.com', '2026-11-24 08:00:00', 'invalid_grant');
        foreach ([['support@example.com', 'in:spam newer_than:1d'], ['ellen@example.com', 'restored:pending-forward']] as [$mailbox, $query]) {
            GmailSpamReviewRun::create(['mailbox' => $mailbox, 'query' => $query,
                'status' => 'completed', 'finished_at' => now(), 'report' => ['listed' => 0]]);
        }
        Http::fake(['open.feishu.cn/*' => Http::response(['code' => 0])]);
        $this->assertSame(['sent' => 1, 'pending' => 0], app(SpamReviewNotifier::class)->sendPending());
        $this->assertSame('sent', $failure->fresh()->notification_status);
    }

    public function test_failed_batch_delivery_keeps_all_reports_pending_for_retry(): void
    {
        $one = $this->failed('support@example.com', '2026-11-24 08:00:00');
        $two = $this->failed('ellen@example.com', '2026-11-24 08:00:00');
        Http::fake(['open.feishu.cn/*' => Http::response(['code' => 19024])]);
        try {
            app(SpamReviewNotifier::class)->sendPending();
            $this->fail('Expected failed delivery');
        } catch (RuntimeException) {
            $this->assertSame('pending', $one->fresh()->notification_status);
            $this->assertSame('pending', $two->fresh()->notification_status);
            $this->assertNull($one->fresh()->notified_at);
        }
        Http::assertSentCount(1);
    }
}
