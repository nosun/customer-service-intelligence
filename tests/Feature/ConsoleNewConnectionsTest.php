<?php

namespace Tests\Feature;

use App\Models\ChannelAccount;
use App\Models\CommerceSite;
use App\Models\Conversation;
use App\Models\ConversationEvent;
use App\Services\Cancellations\CancellationCaseVerifier;
use App\Services\ConsoleNew\ConsoleNewApiException;
use App\Services\ConsoleNew\ConsoleNewConnections;
use App\Services\TicketWork\TicketDraftInput;
use App\Services\TicketWork\TicketFactResolver;
use App\Services\TicketWork\TicketOrderWorkbench;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ConsoleNewConnectionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.console_new.base_url' => 'https://seawave.test/api/admin',
            'services.console_new.token' => 'seawave-secret',
            'console.connections.mydorris' => [
                'base_url' => 'https://mydorris.test/api/admin', 'token' => 'mydorris-secret', 'timeout' => 15,
            ],
        ]);
        Http::preventStrayRequests();
    }

    public function test_interleaved_sites_keep_their_own_host_and_credentials(): void
    {
        Http::fake(['*' => Http::response(['success' => true, 'data' => ['order_no' => 'sample']])]);
        $consoles = app(ConsoleNewConnections::class);
        foreach ([['dorriswedding', 'drw20261112-10001', 'mydorris'], ['dressafford.com', 'dad20261112-10001', 'seawave'],
            ['https://www.dorrisbridal.com/', 'drb20261112-10001', 'mydorris'], ['ellenbridals', 'ebd20261112-10001', 'seawave']] as [$site, $number, $key]) {
            $client = $consoles->forContext($site, $number);
            $this->assertSame($key, $client->source()['connection']);
            $client->findOrder($number);
            Http::assertSent(fn (Request $r) => $r->url() === "https://{$key}.test/api/admin/orders/{$number}"
                && $r->hasHeader('Authorization', 'Bearer '.$key.'-secret'));
        }
        Http::assertSentCount(4);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'seawave.test') && $r->hasHeader('Authorization', 'Bearer mydorris-secret'));
    }

    public function test_conflicting_site_and_order_are_rejected_without_http(): void
    {
        Http::fake();
        try {
            app(ConsoleNewConnections::class)->forContext('dorriswedding.com', 'dad20261112-10001');
            $this->fail('Expected a routing conflict.');
        } catch (ConsoleNewApiException $e) {
            $this->assertSame('CONNECTION_MISMATCH', $e->errorCode);
        }
        Http::assertNothingSent();
    }

    public function test_email_only_lookup_without_a_site_is_ambiguous_with_multiple_terminals(): void
    {
        $ticket = $this->ticket(null, 'Where is my order?');
        Http::fake();
        $snapshot = app(TicketOrderWorkbench::class)->inspect($ticket);
        $this->assertSame('failed', $snapshot->lookup_status);
        $this->assertStringContainsString('无法唯一确定', $snapshot->error_message);
        Http::assertNothingSent();
    }

    public function test_missing_new_token_never_falls_back_to_the_old_console(): void
    {
        config(['console.connections.mydorris.token' => '']);
        $ticket = $this->ticket('dorriswedding.com', 'Order drw20261112-10001');
        Http::fake();
        $result = app(CancellationCaseVerifier::class)->verify($ticket);
        $this->assertSame('failed', $result['status']);
        $this->assertSame('NOT_CONFIGURED', $ticket->businessContextSnapshots()->first()->error_code);
        Http::assertNothingSent();
    }

    public function test_not_found_is_not_retried_on_another_terminal(): void
    {
        Http::fake(['https://mydorris.test/*' => Http::response([
            'success' => false, 'data' => null, 'errors' => [['code' => 'ORDER_NOT_FOUND', 'message' => 'Not found']],
        ], 404)]);
        $ticket = $this->ticket('dorrisbridal.com', 'Order drb20261112-10001');
        $result = app(CancellationCaseVerifier::class)->verify($ticket);
        $this->assertSame('not_found', $result['status']);
        $snapshot = $ticket->businessContextSnapshots()->first();
        $this->assertSame('mydorris', data_get($snapshot->summary, 'console.connection'));
        Http::assertSentCount(1);
    }

    public function test_permission_failure_is_recorded_with_its_terminal_without_fallback(): void
    {
        Http::fake(['https://mydorris.test/*' => Http::response([
            'success' => false, 'request_id' => 'forbidden-1', 'errors' => [['code' => 'FORBIDDEN', 'message' => 'Permission denied']],
        ], 403)]);
        $ticket = $this->ticket('dorriswedding.com', 'Order drw20261112-10001');
        $this->assertSame('failed', app(CancellationCaseVerifier::class)->verify($ticket)['status']);
        $snapshot = $ticket->latestCancellationContext()->first();
        $this->assertSame('FORBIDDEN', $snapshot->error_code);
        $this->assertSame('forbidden-1', $snapshot->source_request_id);
        $this->assertSame('mydorris', data_get($snapshot->summary, 'console.connection'));
        Http::assertSentCount(1);
    }

    public function test_workbench_uses_one_terminal_for_email_order_and_all_work_order_pages(): void
    {
        $ticket = $this->ticket('dorriswedding.com', 'Order progress');
        $this->fakeDorris();
        $workbench = app(TicketOrderWorkbench::class);
        $snapshot = $workbench->inspect($ticket);
        $this->assertSame('found', $snapshot->lookup_status);
        $this->assertSame('mydorris', data_get($snapshot->summary, 'console.connection'));
        $this->assertCount(2, $snapshot->summary['work_orders']);
        $this->assertSame('drw20261112-10001', $ticket->linked_order_number);
        $this->assertTrue($workbench->isFresh($ticket, $snapshot));
        $this->assertStringNotContainsString('mydorris-secret', json_encode($snapshot->summary));
        Http::assertSentCount(4);
        Http::assertNotSent(fn (Request $r) => ! str_starts_with($r->url(), 'https://mydorris.test/'));

        config(['console.connections.mydorris.base_url' => 'https://changed.test/api/admin']);
        $this->assertFalse($workbench->isFresh($ticket, $snapshot));
    }

    public function test_site_can_be_verified_from_an_order_prefix_before_saving_the_link(): void
    {
        // An administrator can add a verified prefix without changing the routing service.
        config(['console.order_prefixes.drw' => 'mydorris']);
        CommerceSite::create(['name' => 'DorrisWedding', 'site_key' => 'dorriswedding', 'public_base_url' => 'https://www.dorriswedding.com',
            'admin_api_url' => 'https://products.test/api', 'api_token' => 'product-secret', 'enabled' => true]);
        $ticket = $this->ticket(null, 'Order drw20261112-10001');
        $this->fakeDorris();
        $snapshot = app(TicketOrderWorkbench::class)->inspect($ticket);
        $this->assertSame('found', $snapshot->lookup_status);
        $this->assertSame('dorriswedding.com', $ticket->site_key);
        $this->assertTrue(app(TicketOrderWorkbench::class)->isFresh($ticket, $snapshot));
    }

    public function test_legacy_fact_provider_and_cancellation_verifier_route_to_mydorris(): void
    {
        $ticket = $this->ticket('dorriswedding.com', 'Order drw20261112-10001');
        $this->fakeDorris();
        $result = app(TicketFactResolver::class)->resolve($ticket, $ticket->events()->first(), ['intents' => ['production_order_status']]);
        $this->assertSame('mydorris', data_get(collect($result['facts'])->firstWhere('key', 'order.console'), 'value.connection'));
        $verified = app(CancellationCaseVerifier::class)->verify($ticket);
        $this->assertSame('found', $verified['status']);
        $snapshot = $ticket->latestCancellationContext()->first();
        $this->assertSame('mydorris', data_get($snapshot->summary, 'console.connection'));
        $this->assertNull(data_get($snapshot->summary, 'assessment.policy_source'));
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'seawave.test'));
    }

    public function test_new_terminal_rejects_writes_even_if_the_old_action_switch_is_on(): void
    {
        config(['services.console_new.ticket_actions_enabled' => true]);
        Http::fake();
        try {
            app(ConsoleNewConnections::class)->connection('mydorris')->updateOrder('drw20261112-10001', ['changes' => ['order_status' => -1]]);
            $this->fail('Expected read-only enforcement.');
        } catch (ConsoleNewApiException $e) {
            $this->assertSame('READ_ONLY_CONNECTION', $e->errorCode);
        }
        Http::assertNothingSent();
    }

    public function test_same_terminal_does_not_make_two_brands_interchangeable(): void
    {
        $ticket = $this->ticket('dorrisbridal.com', 'Order drw20261112-10001');
        $this->fakeDorris();
        $snapshot = app(TicketOrderWorkbench::class)->inspect($ticket);
        $this->assertSame('failed', $snapshot->lookup_status);
        $this->assertStringContainsString('站点不匹配', $snapshot->error_message);
        $facts = app(TicketFactResolver::class)->resolve($ticket, $ticket->events()->first(), ['intents' => ['production_order_status']]);
        $this->assertFalse(collect($facts['facts'])->firstWhere('key', 'order.identity_match')['value']);
        $this->assertContains('order.identity_verified', $facts['missing_facts']);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'seawave.test'));
    }

    public function test_unknown_prefix_requires_site_selection_when_both_terminals_are_configured(): void
    {
        $ticket = $this->ticket(null, 'Order unverified20261112-10001');
        Http::fake();
        $snapshot = app(TicketOrderWorkbench::class)->inspect($ticket);
        $this->assertSame('failed', $snapshot->lookup_status);
        $this->assertStringContainsString('无法唯一确定', $snapshot->error_message);
        Http::assertNothingSent();
    }

    public function test_workbench_facts_retain_the_terminal_source_for_ai_investigation(): void
    {
        $ticket = $this->ticket('dorriswedding.com', 'Order drw20261112-10001');
        $this->fakeDorris();
        app(TicketOrderWorkbench::class)->inspect($ticket);
        $facts = app(TicketFactResolver::class)->planningContext($ticket);
        $this->assertSame('mydorris', data_get(collect($facts['facts'])->firstWhere('key', 'order.console'), 'value.connection'));
    }

    public function test_terminal_changes_invalidate_draft_inputs_even_before_refreshing_the_order(): void
    {
        $ticket = $this->ticket('dorriswedding.com', 'Order drw20261112-10001');
        $this->fakeDorris();
        app(TicketOrderWorkbench::class)->inspect($ticket);
        $input = app(TicketDraftInput::class);
        $before = $input->capture($ticket, 1, 'test', '1')['hash'];
        config(['console.connections.mydorris.base_url' => 'https://changed.test/api/admin']);
        $this->assertNotSame($before, $input->capture($ticket, 1, 'test', '1')['hash']);
    }

    public function test_research_command_reports_pagination_and_source_without_customer_content(): void
    {
        Http::fake(['https://mydorris.test/api/admin/customer-contacts*' => Http::response([
            'success' => true, 'request_id' => 'research-1', 'data' => ['items' => [['customer_requirement' => 'PRIVATE-CONTENT']],
                'pagination' => ['current_page' => 1, 'last_page' => 1, 'total' => 1]],
        ])]);
        $this->artisan('console:read', ['resource' => 'customer-contacts', '--connection' => 'mydorris'])
            ->expectsOutputToContain('research-1')->doesntExpectOutputToContain('PRIVATE-CONTENT')->assertSuccessful();
        Http::assertSent(fn (Request $r) => $r->method() === 'GET' && $r->hasHeader('Authorization', 'Bearer mydorris-secret'));
        $this->artisan('console:read', ['resource' => 'delete', '--connection' => 'mydorris'])->assertFailed();
        Http::assertSentCount(1);
    }

    public function test_research_command_rejects_conflicting_connection_and_unsafe_output(): void
    {
        Http::fake();
        $this->artisan('console:read', ['resource' => 'orders', '--connection' => 'seawave', '--site' => 'dorriswedding'])
            ->expectsOutputToContain('conflicts')->assertFailed();
        $this->artisan('console:read', ['resource' => 'orders', '--connection' => 'mydorris', '--output' => '../public.json'])
            ->assertFailed();
        Http::assertNothingSent();
    }

    public function test_explicit_connection_can_disambiguate_an_order_with_an_unregistered_prefix(): void
    {
        $this->fakeDorris();
        $this->artisan('console:read', ['resource' => 'order', '--connection' => 'mydorris', '--order-no' => 'drw20261112-10001'])
            ->assertSuccessful();
        Http::assertSent(fn (Request $r) => $r->url() === 'https://mydorris.test/api/admin/orders/drw20261112-10001');
        Http::assertSentCount(1);
    }

    public function test_research_output_is_private_and_cannot_overwrite_an_existing_capture(): void
    {
        $privateStorage = sys_get_temp_dir().'/csi-console-test-'.bin2hex(random_bytes(8));
        $originalStorage = storage_path();
        $this->app->useStoragePath($privateStorage);
        try {
            Http::fake(['https://mydorris.test/*' => Http::response([
                'success' => true, 'data' => ['items' => [['customer_requirement' => 'PRIVATE-CONTENT']]],
            ])]);
            $arguments = ['resource' => 'customer-contacts', '--connection' => 'mydorris', '--site-id' => 2,
                '--archive' => true, '--output' => 'capture.json'];
            $this->artisan('console:read', $arguments)->doesntExpectOutputToContain('PRIVATE-CONTENT')->assertSuccessful();
            $path = $privateStorage.'/app/private/console-research/capture.json';
            $this->assertSame(0600, fileperms($path) & 0777);
            $this->assertSame(0700, fileperms(dirname($path)) & 0777);
            $saved = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame('mydorris', $saved['console']['connection']);
            $this->assertSame('PRIVATE-CONTENT', $saved['data']['items'][0]['customer_requirement']);
            Http::assertSent(fn (Request $r) => (int) $r['sid'] === 2 && (string) $r['archive'] === '1');
            $this->artisan('console:read', $arguments)->expectsOutputToContain('already exists')->assertFailed();
            Http::assertSentCount(1);
        } finally {
            $this->app->useStoragePath($originalStorage);
            File::deleteDirectory($privateStorage);
        }
    }

    private function ticket(?string $site, string $subject): Conversation
    {
        $account = ChannelAccount::create(['channel' => 'helpdesk', 'external_account_id' => 'account']);
        $ticket = Conversation::create(['channel_account_id' => $account->id, 'external_id' => 'ticket', 'site_key' => $site,
            'requester_email' => 'customer@example.test', 'subject' => $subject, 'silo' => 'tickets', 'status' => 'open', 'raw_payload' => []]);
        ConversationEvent::create(['conversation_id' => $ticket->id, 'external_id' => 'event', 'event_type' => 'message',
            'author_type' => 'client', 'body_text' => $subject, 'occurred_at' => now(), 'content_hash' => hash('sha256', $subject), 'raw_payload' => []]);

        return $ticket;
    }

    private function fakeDorris(): void
    {
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/work-orders')) {
                $page = (int) $request['page'];

                return Http::response(['success' => true, 'data' => ['items' => [['id' => $page, 'order_no' => 'drw20261112-10001',
                    'work_process' => 0, 'product_status' => 0, 'work_process_text' => '待生产']],
                    'pagination' => ['current_page' => $page, 'last_page' => 2, 'total' => 2]]]);
            }
            if (str_contains($request->url(), '/orders?')) {
                return Http::response(['success' => true, 'data' => ['items' => [['id' => 1, 'order_no' => 'drw20261112-10001']],
                    'pagination' => ['current_page' => 1, 'last_page' => 1, 'total' => 1]]]);
            }

            return Http::response(['success' => true, 'request_id' => 'order-1', 'data' => [
                'order_no' => 'drw20261112-10001', 'site' => ['url' => 'https://www.dorriswedding.com'],
                'customer' => ['email' => 'customer@example.test'], 'status' => ['order_status' => 0, 'shipping_status' => 0],
                'amounts' => ['pay_amount' => 100], 'items' => [['id' => 1, 'status' => 0]], 'packages' => [], 'refunds' => [],
            ]]);
        });
    }
}
