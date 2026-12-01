<?php

namespace App\Services\CustomerContacts;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class FirstContactNotifier
{
    public function send(string $text): bool
    {
        $url = (string) (config('first_contact.feishu_webhook_url') ?: config('gmail_spam.feishu_webhook_url'));
        if ($url === '') {
            return false;
        }
        if (! preg_match('~^https://open\.(?:feishu\.cn|larksuite\.com)/open-apis/bot/v2/hook/[a-zA-Z0-9-]+$~', $url)) {
            throw new RuntimeException('Invalid contact notification webhook.');
        }
        $body = ['msg_type' => 'text', 'content' => ['text' => $text]];
        $secret = (string) (config('first_contact.feishu_webhook_url')
            ? config('first_contact.feishu_signing_secret') : config('gmail_spam.feishu_signing_secret'));
        if ($secret !== '') {
            $timestamp = (string) time();
            $body += ['timestamp' => $timestamp, 'sign' => base64_encode(hash_hmac('sha256', '', $timestamp."\n".$secret, true))];
        }
        try {
            $r = Http::connectTimeout(5)->timeout(15)->post($url, $body);
            if (! $r->successful() || (int) $r->json('code', -1) !== 0) {
                throw new RuntimeException('Feishu notification rejected.');
            }
        } catch (\Throwable) {
            // Never include the secret webhook URL in exception/log output.
            throw new RuntimeException('Feishu notification failed; pending alert retained.');
        }

        return true;
    }
}
