<?php

namespace App\Services\Gmail;

use App\Models\GmailSpamReviewRun;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class SpamReviewNotifier
{
    public function sendPending(): array
    {
        // Preserve every audit record, but do not replay obsolete startup outages as current alarms.
        GmailSpamReviewRun::where('notification_status', 'pending')->whereNotNull('finished_at')
            ->chunkById(100, function ($runs): void {
                foreach ($runs as $run) {
                    if (! $run->needsNotification()) {
                        $run->update(['notification_status' => 'skipped']);
                    } elseif ($run->isStartupFailure() && GmailSpamReviewRun::where('mailbox', $run->mailbox)
                        ->where('query', $run->query)->where('status', 'completed')->whereNull('error')
                        ->whereNotNull('finished_at')->where('id', '>', $run->id)->exists()) {
                        $run->update(['notification_status' => 'superseded']);
                    }
                }
            });

        $url = (string) config('gmail_spam.feishu_webhook_url');
        if ($url === '') {
            return ['sent' => 0, 'pending' => $this->pendingCount()];
        }
        if (! preg_match('~^https://open\.(?:feishu\.cn|larksuite\.com)/open-apis/bot/v2/hook/[a-zA-Z0-9-]+$~', $url)) {
            throw new RuntimeException('FEISHU_SPAM_WEBHOOK_URL must be a Feishu/Lark custom bot HTTPS webhook.');
        }
        $runs = GmailSpamReviewRun::where('notification_status', 'pending')->whereNotNull('finished_at')
            ->orderBy('id')->limit(200)->get();
        if ($runs->isEmpty()) {
            return ['sent' => 0, 'pending' => 0];
        }

        // One Feishu message per dispatch, including any delayed historical reports.
        $body = ['msg_type' => 'text', 'content' => ['text' => $this->summary($runs)]];
        $secret = (string) config('gmail_spam.feishu_signing_secret');
        if ($secret !== '') {
            $timestamp = (string) time();
            $body += ['timestamp' => $timestamp, 'sign' => base64_encode(hash_hmac('sha256', '', $timestamp."\n".$secret, true))];
        }
        try {
            $response = Http::connectTimeout(5)->timeout(15)->post($url, $body);
            if (! $response->successful() || (int) $response->json('code', -1) !== 0) {
                throw new RuntimeException('Feishu rejected notification; reports remain pending.');
            }
        } catch (ConnectionException) {
            throw new RuntimeException('Feishu connection failed; reports remain pending.');
        }
        GmailSpamReviewRun::whereIn('id', $runs->modelKeys())->where('notification_status', 'pending')
            ->update(['notification_status' => 'sent', 'notified_at' => now()]);

        // "sent" counts acknowledged audit reports, not Feishu HTTP requests.
        return ['sent' => $runs->count(), 'pending' => $this->pendingCount()];
    }

    private function summary(Collection $runs): string
    {
        $oldest = $runs->sortBy('created_at')->first()->created_at;
        $newest = $runs->sortByDesc('created_at')->first()->created_at;
        $delayed = $oldest->lt(now()->subDay());
        $text = 'Gmail Spam 客户邮件巡检汇总'.($delayed ? '（含历史补报）' : '')."\n"
            .'实际巡检时间（北京时间）：'.$oldest->copy()->timezone('Asia/Shanghai')->format('m-d H:i')
            .' ～ '.$newest->copy()->timezone('Asia/Shanghai')->format('m-d H:i')."\n"
            .'合并 '.$runs->count().' 份记录；通知时间不代表故障发生时间。'."\n";
        foreach ($runs->groupBy('mailbox') as $mailbox => $group) {
            $latest = $group->sortByDesc('id')->first();
            $startupFailures = $group->filter(fn ($run) => $run->isStartupFailure());
            $processed = $group->reject(fn ($run) => $run->isStartupFailure());
            $text .= "\n邮箱：{$mailbox}\n";
            if ($startupFailures->isNotEmpty()) {
                $reasons = $startupFailures->map(fn ($run) => $this->failureReason($run->error))->unique()->implode('；');
                $text .= '扫描启动失败 '.$startupFailures->count().' 次（未完成邮件检查），原因：'.$reasons."。\n";
            }
            if ($processed->isNotEmpty()) {
                $sum = fn ($key) => $processed->sum(fn ($run) => (int) (($run->report ?? [])[$key] ?? 0));
                $text .= '累计检查（含重叠）'.$sum('listed').'，客户邮件 '.$sum('customer')
                    .'，已恢复 '.$sum('restored').'，待恢复 '.$sum('awaiting_restore')
                    .'，不确定 '.$sum('uncertain').'，邮件处理失败 '.$sum('failed')."。\n"
                    .'转发 HelpDesk：成功 '.$sum('forwarded').'，失败 '.$sum('forward_failed')
                    .'，待核实 '.$sum('forward_unknown').'，跳过 '.$sum('forward_skipped')."。\n";
                if ($processed->contains(fn ($run) => $run->error !== null)) {
                    $text .= "另有任务异常，详情保留在服务器审计记录。\n";
                }
            }
            $text .= '本批最新巡检：'.$latest->created_at->copy()->timezone('Asia/Shanghai')->format('m-d H:i')
                .'，状态 '.$latest->status.'（#'.$latest->id.'）。'."\n";
        }

        return $text.'仅汇报执行摘要，明细保留在服务器。';
    }

    private function failureReason(string $error): string
    {
        if (str_contains($error, 'invalid_grant')) {
            return 'Gmail 授权已过期或被撤销，需要重新授权';
        }
        if (preg_match('/insufficient.*(?:permission|scope)|insufficientPermissions/i', $error)) {
            return 'Gmail 授权权限不足';
        }
        if (preg_match('/timed? out|timeout|Connect|tunnel|reset by peer|resolve host/i', $error)) {
            return '连接 Google 的网络或代理异常';
        }

        return 'API 或任务初始化异常';
    }

    private function pendingCount(): int
    {
        return GmailSpamReviewRun::where('notification_status', 'pending')->whereNotNull('finished_at')->count();
    }
}
