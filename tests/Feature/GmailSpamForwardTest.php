<?php

namespace Tests\Feature;

use App\Models\GmailSpamForward;
use App\Models\GmailSpamReview;
use App\Models\GmailSpamReviewRun;
use App\Services\Gmail\GwsClient;
use App\Services\Gmail\SpamForwarder;
use App\Services\Gmail\SpamReviewNotifier;
use App\Services\Gmail\SpamReviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class GmailSpamForwardTest extends TestCase
{
    use RefreshDatabase;

    private string $mailbox = 'ellenbridals.com@gmail.com';

    private string $recipient = '1819225927@tickets.helpdesk.com';

    protected function setUp(): void
    {
        parent::setUp();
        config(['gmail_spam.forward_enabled' => true, 'gmail_spam.forward_to' => $this->recipient,
            'gmail_spam.feishu_webhook_url' => '', 'gmail_spam.feishu_signing_secret' => '']);
        Http::preventStrayRequests();
        Process::preventStrayProcesses();
    }

    private function review(array $changes = []): GmailSpamReview
    {
        return GmailSpamReview::create(array_replace(['mailbox' => $this->mailbox,
            'gmail_message_id' => 'original-1', 'content_hash' => str_repeat('a', 64),
            'verdict' => 'customer', 'confidence' => 0.99, 'state' => 'restored',
            'restored_at' => now(), 'analysis' => ['eligible_for_restore' => true]], $changes));
    }

    private function headerId(): string
    {
        return 'csi-spam-'.hash('sha256', $this->mailbox.'|original-1|'.$this->recipient).'@gmail.com';
    }

    private function source(array $labels = ['INBOX']): array
    {
        return ['id' => 'original-1', 'labelIds' => $labels, 'payload' => [
            'mimeType' => 'text/plain', 'headers' => [
                ['name' => 'From', 'value' => 'Customer <customer@example.com>'],
                ['name' => 'To', 'value' => $this->mailbox],
                ['name' => 'Subject', 'value' => "Dress question\r\nBcc: injected@example.com"],
            ], 'body' => ['data' => base64_encode('Can I return this dress?')],
        ]];
    }

    private function sent(): array
    {
        return ['id' => 'sent-1', 'labelIds' => ['SENT'], 'payload' => ['headers' => [
            ['name' => 'From', 'value' => $this->mailbox],
            ['name' => 'To', 'value' => $this->recipient],
            ['name' => 'Message-ID', 'value' => '<'.$this->headerId().'>'],
            ['name' => 'Subject', 'value' => 'foward from spam: Dress question'],
            ['name' => 'X-CSI-Spam-Original-Id', 'value' => 'original-1'],
        ]]];
    }

    public function test_restored_customer_mail_is_forwarded_once_with_original_body_and_reply_to(): void
    {
        $this->review();
        $gmail = Mockery::mock(GwsClient::class);
        $gmail->shouldReceive('findSentForwardIds')->once()->with($this->recipient, Mockery::type('int'))->andReturn([]);
        $gmail->shouldReceive('getMessage')->once()->with('original-1')->andReturn($this->source());
        $original = "From: customer@example.com\r\nSubject: Original\r\n\r\nOriginal complete email";
        $gmail->shouldReceive('getRawMessage')->once()->with('original-1')->andReturn(['id' => 'original-1', 'raw' => base64_encode($original)]);
        $path = null;
        $gmail->shouldReceive('sendMimeFile')->once()->andReturnUsing(function ($file) use (&$path) {
            $path = $file;
            $mime = file_get_contents($file);
            $headers = iconv_mime_decode_headers(explode("\r\n\r\n", $mime, 2)[0], ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
            $this->assertSame($this->recipient, $headers['To']);
            $this->assertSame('Customer <customer@example.com>', $headers['Reply-To']);
            $this->assertStringStartsWith('foward from spam: ', $headers['Subject']);
            $this->assertArrayNotHasKey('Bcc', $headers);
            $this->assertSame('Original complete email', explode("\r\n\r\n", $mime, 2)[1]);
            $this->assertStringNotContainsString('original.eml', $mime);
            $this->assertStringNotContainsString('原始 Gmail ID', $mime);
            $this->assertSame(0600, fileperms($file) & 0777);

            return ['id' => 'sent-1'];
        });
        $gmail->shouldReceive('getMessage')->once()->with('sent-1')->andReturn($this->sent());
        $forwarder = app(SpamForwarder::class);
        $result = $forwarder->forwardPending($this->mailbox, $gmail);
        $this->assertSame(1, $result['forwarded']);
        $this->assertSame('sent', GmailSpamForward::first()->state);
        $this->assertFileDoesNotExist($path);
        $this->assertSame(0, $forwarder->forwardPending($this->mailbox, $gmail)['forwarded']);
    }

    public function test_true_spam_uncertain_and_unrestored_customer_mail_is_never_forwarded(): void
    {
        foreach ([['verdict' => 'spam'], ['verdict' => 'uncertain'], ['restored_at' => null],
            ['state' => 'reflagged_manual_review'], ['analysis' => ['eligible_for_restore' => false]]] as $changes) {
            GmailSpamReview::query()->delete();
            $this->review($changes);
            $gmail = Mockery::mock(GwsClient::class);
            $this->assertSame(0, app(SpamForwarder::class)->forwardPending($this->mailbox, $gmail)['forwarded']);
        }
    }

    public function test_original_html_inline_images_and_attachments_are_preserved_without_a_wrapper(): void
    {
        $review = $this->review();
        $forward = GmailSpamForward::create(['gmail_spam_review_id' => $review->id,
            'recipient' => $this->recipient, 'message_id_header' => $this->headerId()]);
        $body = "--original-boundary\r\nContent-Type: text/html; charset=UTF-8\r\n\r\n"
            ."<p>Original <b>formatting</b> <img src=\"cid:photo\"></p>\r\n"
            ."--original-boundary\r\nContent-Type: image/png\r\nContent-ID: <photo>\r\n"
            ."Content-Transfer-Encoding: base64\r\n\r\niVBORw0KGgo=\r\n"
            ."--original-boundary\r\nContent-Type: application/pdf\r\n"
            ."Content-Disposition: attachment; filename=\"original.pdf\"\r\n"
            ."Content-Transfer-Encoding: base64\r\n\r\nJVBERi0xLjc=\r\n--original-boundary--\r\n";
        $original = "From: customer@example.com\r\nBcc: unrelated@example.com\r\n"
            ."Content-Type: multipart/mixed;\r\n boundary=\"original-boundary\"\r\n\r\n".$body;
        $mime = app(SpamForwarder::class)->buildMime($review, $this->source(), $original, $forward);
        [$headers, $actualBody] = explode("\r\n\r\n", $mime, 2);
        $this->assertSame($body, $actualBody);
        $this->assertStringContainsString("Content-Type: multipart/mixed;\r\n boundary=\"original-boundary\"", $headers);
        $this->assertDoesNotMatchRegularExpression('/^Bcc:/mi', $headers);
        $this->assertStringNotContainsString('original.eml', $mime);
        $this->assertStringNotContainsString('Forwarded message', $actualBody);
    }

    public function test_empty_subject_uses_english_and_plain_text_is_not_truncated(): void
    {
        $review = $this->review();
        $forward = new GmailSpamForward(['recipient' => $this->recipient, 'message_id_header' => $this->headerId()]);
        $message = $this->source();
        $message['payload']['headers'][2]['value'] = '';
        $body = str_repeat('Original customer text. ', 4000);
        $mime = app(SpamForwarder::class)->buildMime($review, $message,
            "Content-Type: text/plain; charset=utf-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n".$body, $forward);
        [$headers, $actualBody] = explode("\r\n\r\n", $mime, 2);
        $this->assertStringContainsString('Subject: foward from spam: (no subject)', $headers);
        $this->assertSame($body, $actualBody);
        $this->assertStringContainsString('Content-Transfer-Encoding: 8bit', $headers);
    }

    public function test_reconciliation_skips_other_forwarded_emails_and_accepts_legacy_subjects(): void
    {
        $review = $this->review();
        GmailSpamForward::create(['gmail_spam_review_id' => $review->id, 'recipient' => $this->recipient,
            'message_id_header' => $this->headerId(), 'state' => 'unknown']);
        $other = $this->sent();
        $other['payload']['headers'][4]['value'] = 'other-original';
        $legacy = $this->sent();
        $legacy['payload']['headers'][3]['value'] = '[转发spam] Dress question';
        $gmail = Mockery::mock(GwsClient::class);
        $gmail->shouldReceive('findSentForwardIds')->once()->andReturn(['other-sent', 'sent-1']);
        $gmail->shouldReceive('getMessage')->with('other-sent')->once()->andReturn($other);
        $gmail->shouldReceive('getMessage')->with('sent-1')->once()->andReturn($legacy);
        $this->assertSame(1, app(SpamForwarder::class)->forwardPending($this->mailbox, $gmail)['forwarded']);
    }

    public function test_reflagged_original_is_not_sent_even_if_ledger_says_restored(): void
    {
        $this->review();
        $gmail = Mockery::mock(GwsClient::class);
        $gmail->shouldReceive('findSentForwardIds')->andReturn([]);
        $gmail->shouldReceive('getMessage')->with('original-1')->andReturn($this->source(['SPAM']));
        $this->assertSame(1, app(SpamForwarder::class)->forwardPending($this->mailbox, $gmail)['forward_skipped']);
    }

    public function test_network_timeout_after_send_is_reconciled_without_a_second_send(): void
    {
        $this->review();
        $gmail = Mockery::mock(GwsClient::class);
        $gmail->shouldReceive('findSentForwardIds')->twice()->andReturn([], ['sent-1']);
        $gmail->shouldReceive('getMessage')->with('original-1')->andReturn($this->source());
        $gmail->shouldReceive('getRawMessage')->andReturn(['id' => 'original-1', 'raw' => base64_encode("From: customer@example.com\r\n\r\nOriginal email")]);
        $gmail->shouldReceive('sendMimeFile')->once()->andThrow(new RuntimeException('network timeout'));
        $gmail->shouldReceive('getMessage')->with('sent-1')->andReturn($this->sent());
        $this->assertSame(1, app(SpamForwarder::class)->forwardPending($this->mailbox, $gmail)['forwarded']);
        $this->assertSame('sent', GmailSpamForward::first()->state);
    }

    public function test_unknown_send_is_not_retried_when_search_returns_nothing_or_fails(): void
    {
        $review = $this->review();
        GmailSpamForward::create(['gmail_spam_review_id' => $review->id, 'recipient' => $this->recipient,
            'message_id_header' => $this->headerId(), 'state' => 'sending']);
        $gmail = Mockery::mock(GwsClient::class);
        $gmail->shouldReceive('findSentForwardIds')->andReturn([]);
        $this->assertSame(1, app(SpamForwarder::class)->forwardPending($this->mailbox, $gmail)['forward_unknown']);
        $this->assertSame('unknown', GmailSpamForward::first()->state);
        $failure = Mockery::mock(GwsClient::class);
        $failure->shouldReceive('findSentForwardIds')->andThrow(new RuntimeException('search unavailable'));
        $this->assertSame(1, app(SpamForwarder::class)->forwardPending($this->mailbox, $failure)['forward_unknown']);
        $this->assertSame('unknown', GmailSpamForward::first()->state);
    }

    public function test_gmail_rewritten_message_id_is_reconciled_using_preserved_source_header(): void
    {
        $review = $this->review();
        GmailSpamForward::create(['gmail_spam_review_id' => $review->id, 'recipient' => $this->recipient,
            'message_id_header' => $this->headerId(), 'state' => 'unknown', 'sent_message_id' => 'sent-1']);
        $sent = $this->sent();
        $sent['payload']['headers'][2]['value'] = '<gmail-rewrote-this@mail.gmail.com>';
        $gmail = Mockery::mock(GwsClient::class);
        $gmail->shouldReceive('getMessage')->once()->with('sent-1')->andReturn($sent);
        $this->assertSame(1, app(SpamForwarder::class)->forwardPending($this->mailbox, $gmail)['forwarded']);
        $this->assertSame('sent', GmailSpamForward::first()->state);
    }

    public function test_a_sent_message_with_wrong_recipient_is_not_confirmed_or_resent(): void
    {
        $review = $this->review();
        GmailSpamForward::create(['gmail_spam_review_id' => $review->id, 'recipient' => $this->recipient,
            'message_id_header' => $this->headerId(), 'state' => 'unknown', 'sent_message_id' => 'sent-1']);
        $sent = $this->sent();
        $sent['payload']['headers'][1]['value'] = 'wrong@example.com';
        $gmail = Mockery::mock(GwsClient::class);
        $gmail->shouldReceive('getMessage')->with('sent-1')->andReturn($sent);
        $this->assertSame(1, app(SpamForwarder::class)->forwardPending($this->mailbox, $gmail)['forward_unknown']);
        $this->assertSame('unknown', GmailSpamForward::first()->state);
    }

    public function test_forward_only_checks_account_identity_and_does_not_rescan_spam_or_call_ai(): void
    {
        $gmail = Mockery::mock(GwsClient::class);
        $gmail->shouldReceive('profile')->once()->andReturn(['emailAddress' => $this->mailbox]);
        $run = app(SpamReviewService::class)->scan($this->mailbox, $gmail, null, false, forwardOnly: true);
        $this->assertSame('completed', $run->status);
        $this->assertSame('restored:pending-forward', $run->query);
        Http::assertNothingSent();
    }

    public function test_gws_send_does_not_retry_a_transient_failure(): void
    {
        Process::fake(['*' => Process::result(errorOutput: 'timeout', exitCode: 1)]);
        try {
            (new GwsClient(retryDelayMilliseconds: 0))->sendMimeFile('/private/message.eml');
            $this->fail('Expected failed send');
        } catch (RuntimeException) {
            Process::assertRanTimes(fn () => true, 1);
        }
    }

    public function test_forward_search_paginates_without_requiring_a_visible_audit_id_in_the_body(): void
    {
        Process::fake(['*' => Process::sequence()
            ->push(Process::result(output: json_encode(['messages' => [['id' => 'candidate-1']], 'nextPageToken' => 'next'])))
            ->push(Process::result(output: json_encode(['messages' => [['id' => 'candidate-2']]])))]);
        $this->assertSame(['candidate-1', 'candidate-2'], (new GwsClient)->findSentForwardIds($this->recipient, 1762130000));
        Process::assertRan(function ($process) {
            $args = $process->command;
            $params = json_decode($args[array_search('--params', $args, true) + 1], true);

            return str_contains($params['q'], 'after:1762130000')
                && str_contains($params['q'], 'subject:"foward from spam:"')
                && str_contains($params['q'], 'subject:"转发spam"')
                && ($params['pageToken'] ?? null) === 'next';
        });
    }

    public function test_feishu_contains_summary_counts_and_no_email_subject_or_reason(): void
    {
        config(['gmail_spam.feishu_webhook_url' => 'https://open.feishu.cn/open-apis/bot/v2/hook/test-id']);
        GmailSpamReviewRun::create(['mailbox' => $this->mailbox, 'query' => 'in:spam', 'status' => 'completed',
            'finished_at' => now(), 'report' => ['listed' => 10, 'forwarded' => 3, 'findings' => [
                ['message_id' => 'private-message-id', 'subject' => 'Private customer subject', 'reason' => 'Private reason'],
            ]]]);
        Http::fake(['open.feishu.cn/*' => Http::response(['code' => 0])]);
        app(SpamReviewNotifier::class)->sendPending();
        Http::assertSent(function ($request) {
            $text = $request['content']['text'];
            $this->assertStringContainsString('成功 3', $text);
            $this->assertStringNotContainsString('Private', $text);
            $this->assertStringNotContainsString('private-message-id', $text);

            return true;
        });
    }
}
