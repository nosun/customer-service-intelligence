<?php

namespace Tests\Feature;

use App\Services\ConsoleNew\ConsoleNewClient;
use App\Services\ConsoleNew\ConsoleNewConnections;
use App\Services\CustomerContacts\FirstContactEvidence;
use App\Services\CustomerContacts\FirstContactNote;
use App\Services\CustomerContacts\FirstContactStore;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class FirstContactNoteTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/csi-first-note-test-'.bin2hex(random_bytes(8));
        config(['first_contact' => require config_path('first_contact.php')]);
        config(['first_contact.directory' => $this->directory, 'services.console_new.base_url' => 'https://console-new.seawavetech.com/api/admin',
            'services.console_new.token' => 'fixture-only']);
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);
        parent::tearDown();
    }

    public function test_preview_confirm_and_readback_only_append_note_set_recorder_and_waiting_status(): void
    {
        [$service, $record, $client, $store] = $this->fixture();
        $c = $record['assessment']['contacts'][0];
        $written = null;
        $client->shouldReceive('read')->with('customer-contact', [], '301')->times(3)->andReturnUsing(function () use ($c, &$written) {
            return ['data' => $written ?? $c];
        });
        $patches = 0;
        Http::fake(function ($request) use ($c, &$written, &$patches, $store) {
            $patches++;
            $payload = $request->data();
            $this->assertSame(['internal_note', 'recorder', 'status'], array_keys($payload['changes']));
            $after = [...$c, ...$payload['changes'], 'version' => 2];
            if ($payload['preview']) {
                return Http::response(['success' => true, 'data' => ['allowed' => true, 'confirm_token' => 'fixture-token',
                    'expires_at' => now('Asia/Shanghai')->addMinutes(10)->format('Y-m-d H:i:s'), 'diff' => ['before' => $c, 'after' => $after]]]);
            }
            $this->assertSame('confirming', $store->read('order-ebd20990101-1')['notes'][301]['state']);
            $this->assertSame('fixture-token', $payload['confirm_token']);
            $this->assertSame('csi:first-contact:ebd20990101-1:301:sent-note:v1', $payload['idempotency_key']);
            $written = $after;

            return Http::response(['success' => true, 'request_id' => 'fixture-request', 'data' => $after]);
        });
        $result = $service->record($record);
        $this->assertSame(2, $patches);
        $this->assertSame('written', $result['notes'][301]['state']);
        $this->assertSame('customer', $written['status']);
        $this->assertSame('nosun-agent', $written['recorder']);
        $this->assertStringStartsWith("原始系统备注\n", $written['internal_note']);
        $this->assertNull($written['released_at']);
        $this->assertTrue($written['order']['blocked']);
    }

    public function test_unexpected_release_in_preview_is_rejected_before_confirm(): void
    {
        [$service, $record, $client] = $this->fixture();
        $c = $record['assessment']['contacts'][0];
        $client->shouldReceive('read')->once()->andReturn(['data' => $c]);
        Http::fake(function ($r) use ($c) {
            $this->assertTrue($r['preview']);
            $after = [...$c, ...$r['changes'], 'version' => 2, 'released_at' => '2099-01-01'];

            return Http::response(['success' => true, 'data' => ['allowed' => true, 'confirm_token' => 'fixture-token',
                'expires_at' => now('Asia/Shanghai')->addMinutes(10)->format('Y-m-d H:i:s'), 'diff' => ['before' => $c, 'after' => $after]]]);
        });
        try {
            $service->record($record);
            $this->fail('Unexpected release must be rejected.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Unexpected Console preview', $e->getMessage());
        }
        Http::assertSentCount(1);
    }

    public function test_unknown_confirm_is_reconciled_without_a_second_write(): void
    {
        [$service, $record, $client] = $this->fixture();
        $c = $record['assessment']['contacts'][0];
        $request = ['version' => 1, 'changes' => ['internal_note' => 'approved', 'recorder' => 'nosun-agent', 'status' => 'customer']];
        $record['notes'][301] = ['state' => 'unknown', 'request' => $request];
        $client->shouldReceive('read')->once()->andReturn(['data' => [...$c, ...$request['changes'], 'version' => 2]]);
        $result = $service->record($record);
        $this->assertSame('written', $result['notes'][301]['state']);
        Http::assertNothingSent();
    }

    private function fixture(): array
    {
        $store = app(FirstContactStore::class);
        $lock = $store->lock();
        flock($lock, LOCK_UN);
        fclose($lock);
        $evidence = Mockery::mock(FirstContactEvidence::class);
        $evidence->shouldReceive('assertEndpoint');
        $connections = Mockery::mock(ConsoleNewConnections::class);
        $client = Mockery::mock(ConsoleNewClient::class);
        $connections->shouldReceive('connection')->with('seawave')->andReturn($client);
        $c = ['id' => 301, 'oid' => 900001, 'version' => 1, 'status' => 'service', 'recorder' => '系统',
            'released_at' => null, 'production_released_at' => null, 'internal_note' => '原始系统备注', 'order' => ['blocked' => true]];
        $record = ['state' => 'sent', 'order_number' => 'ebd20990101-1', 'mail' => ['marker' => 'fixture'],
            'receipt' => ['gmail_id' => 'sent-id', 'thread_id' => 'thread-id', 'sent_at' => now()->toIso8601String()],
            'review_due_at' => now()->addHours(48)->toIso8601String(), 'assessment' => ['contacts' => [$c], 'sources' => ['multi_dress']], 'notes' => []];

        return [new FirstContactNote($store, $evidence, $connections), $record, $client, $store];
    }
}
