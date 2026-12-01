<?php

namespace Tests\Feature;

use App\Services\Logistics\Track17Client;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TrackShipmentTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.track17.token' => 'test-secret']);
        Http::preventStrayRequests();
    }

    public function test_lookup_returns_carrier_evidence_without_recipient_or_credentials(): void
    {
        $this->fake(['api.17track.net/*' => Http::response($this->shipment())]);
        $result = app(Track17Client::class)->lookup(' lh278367495us ', 21051);
        $this->assertSame('found', $result['status']);
        $this->assertSame('Delivered', $result['latest_status']['status']);
        $this->assertSame('2026-10-25T10:00:00Z', $result['latest_event']['time_utc']);
        $this->assertCount(1, $result['events']);
        $this->assertStringNotContainsString('private-recipient', json_encode($result));
        $this->assertStringNotContainsString('test-secret', json_encode($result));
        Http::assertSent(fn ($request) => $request->hasHeader('17token', 'test-secret')
            && $request->data() === [['number' => 'LH278367495US', 'carrier' => 21051]]);
    }

    public function test_unregistered_lookup_does_not_consume_registration_quota(): void
    {
        $this->fake(['api.17track.net/*' => Http::response($this->rejection(-18019902))]);
        $this->assertSame('not_registered', app(Track17Client::class)->lookup('LH278367495US')['status']);
        Http::assertSentCount(1);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/register'));
    }

    public function test_registration_is_explicit_and_pending_does_not_claim_delivery(): void
    {
        $this->fake([
            '*/gettrackinfo' => Http::response($this->rejection(-18019902)),
            '*/register' => Http::response(['code' => 0, 'data' => ['accepted' => [['number' => 'LH278367495US', 'carrier' => 21051]], 'rejected' => []]]),
        ]);
        $this->artisan('logistics:track LH278367495US --register')->expectsOutputToContain('"registration": "registered"')->assertSuccessful();
        Http::assertSentCount(2);
    }

    public function test_provider_errors_empty_or_multiple_results_and_not_found_remain_distinct(): void
    {
        foreach ([-18019903 => 'ambiguous_carrier', -18019908 => 'quota_exhausted', -18019909 => 'pending', -18010002 => 'rejected', -18019823 => 'carrier_access_restricted'] as $code => $expected) {
            $this->fake(['api.17track.net/*' => Http::response($this->rejection($code))]);
            $this->assertSame($expected, app(Track17Client::class)->lookup('LH278367495US')['status']);
        }
        $shipment = $this->shipment();
        $shipment['data']['accepted'][0]['track_info']['latest_status']['status'] = 'NotFound';
        $this->fake(['api.17track.net/*' => Http::response($shipment)]);
        $this->assertSame('not_found', app(Track17Client::class)->lookup('LH278367495US')['status']);
        foreach ([[], [$shipment['data']['accepted'][0], $shipment['data']['accepted'][0]]] as $rows) {
            $this->fake(['api.17track.net/*' => Http::response(['code' => 0, 'data' => ['accepted' => $rows]])]);
            $this->assertSame($rows === [] ? 'invalid_response' : 'ambiguous_carrier', app(Track17Client::class)->lookup('LH278367495US')['status']);
        }
    }

    public function test_invalid_input_missing_key_and_malformed_response_do_not_claim_success(): void
    {
        $this->assertSame('invalid_input', app(Track17Client::class)->lookup('https://evil.test')['status']);
        $this->artisan('logistics:track LH278367495US --carrier=USPS')->assertExitCode(2);
        config(['services.track17.token' => '']);
        $this->assertSame('not_configured', app(Track17Client::class)->lookup('LH278367495US')['status']);
        Http::assertNothingSent();
        config(['services.track17.token' => 'test-secret']);
        $this->fake(['api.17track.net/*' => Http::response('<html>login</html>')]);
        $this->assertSame('invalid_response', app(Track17Client::class)->lookup('LH278367495US')['status']);
        $shipment = $this->shipment();
        $shipment['data']['accepted'][0]['number'] = 'OTHER123';
        $this->fake(['api.17track.net/*' => Http::response($shipment)]);
        $this->assertSame('invalid_response', app(Track17Client::class)->lookup('LH278367495US')['status']);
    }

    public function test_http_errors_and_registration_network_failure_are_not_retried_or_leaked(): void
    {
        foreach ([401, 429, 500, 302] as $status) {
            $this->fake(['api.17track.net/*' => Http::response('test-secret', $status)]);
            $result = app(Track17Client::class)->lookup('LH278367495US');
            $this->assertSame('unavailable', $result['status']);
            $this->assertStringNotContainsString('test-secret', json_encode($result));
        }
        $this->fake(['*/gettrackinfo' => Http::response($this->rejection(-18019902)), '*/register' => Http::failedConnection()]);
        $this->assertSame('unavailable', app(Track17Client::class)->lookup('LH278367495US', register: true)['status']);
        Http::assertSentCount(2);
    }

    public function test_usps_account_restriction_after_registration_is_not_misreported_as_missing_tracking(): void
    {
        $this->fake(['*/gettrackinfo' => Http::response($this->rejection(-18019902)),
            '*/register' => Http::response($this->rejection(-18019823))]);
        $this->artisan('logistics:track LH278367495US --register')
            ->expectsOutputToContain('"status": "carrier_access_restricted"')->assertFailed();
        Http::assertSentCount(2);
    }

    private function fake(array $responses): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake($responses);
    }

    private function rejection(int $code): array
    {
        return ['code' => 0, 'data' => ['accepted' => [], 'rejected' => [['number' => 'LH278367495US', 'error' => ['code' => $code, 'message' => 'test-secret']]]]];
    }

    private function shipment(): array
    {
        $event = ['time_utc' => '2026-10-25T10:00:00Z', 'description' => 'Delivered', 'location' => 'Suzhou', 'recipient' => 'private-recipient'];

        return ['code' => 0, 'data' => ['accepted' => [['number' => 'LH278367495US', 'carrier' => 21051, 'consignee' => 'private-recipient',
            'track_info' => ['latest_status' => ['status' => 'Delivered'], 'latest_event' => $event,
                'tracking' => ['providers' => [['events' => [$event]]]]]]], 'rejected' => []]];
    }
}
