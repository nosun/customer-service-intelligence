<?php

namespace Tests\Feature;

use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TestHttpBoundaryTest extends TestCase
{
    public function test_unmocked_http_is_blocked_by_default(): void
    {
        $this->expectException(StrayRequestException::class);
        Http::get('https://example.invalid/unmocked');
    }

    public function test_explicit_fake_is_allowed_but_other_urls_remain_blocked(): void
    {
        Http::fake(['https://example.invalid/fixture' => Http::response(['ok' => true])]);
        $this->assertTrue(Http::get('https://example.invalid/fixture')->json('ok'));
        $this->expectException(StrayRequestException::class);
        Http::get('https://example.invalid/another');
    }

    public function test_real_feishu_configuration_is_not_inherited(): void
    {
        foreach (['first_contact', 'gmail_spam'] as $key) {
            $values = require config_path($key.'.php');
            $this->assertSame('', $values['feishu_webhook_url']);
            $this->assertSame('', $values['feishu_signing_secret']);
        }
    }
}
