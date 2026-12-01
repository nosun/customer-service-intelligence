<?php

namespace App\Services\Logistics;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;

class Track17Client
{
    public function lookup(string $number, ?int $carrier = null, bool $register = false): array
    {
        $number = strtoupper(trim($number));
        $result = ['source' => '17track', 'tracking_number' => $number, 'queried_at' => now()->toIso8601String()];
        if (! preg_match('/\A[A-Z0-9-]{5,50}\z/', $number) || ($carrier !== null && $carrier < 1)) {
            return $result + ['status' => 'invalid_input'];
        }
        if (trim((string) config('services.track17.token')) === '') {
            return $result + ['status' => 'not_configured'];
        }

        $item = ['number' => $number];
        if ($carrier !== null) {
            $item['carrier'] = $carrier;
        }
        $response = $this->request('gettrackinfo', $item);
        if (($response['status'] ?? null) !== null) {
            return $result + $response;
        }
        $error = data_get($response, 'data.rejected.0.error.code');
        if ($error === -18019902 && $register) {
            // Registration consumes quota. Never retry a write after an ambiguous network failure.
            $registration = $this->request('register', $item);
            if (isset($registration['status'])) {
                return $result + $registration;
            }
            $registrationError = data_get($registration, 'data.rejected.0.error.code');
            if ($registrationError !== null && $registrationError !== -18019901) {
                return $result + $this->rejected($registrationError);
            }
            $accepted = data_get($registration, 'data.accepted.0');
            if ($registrationError !== -18019901 && (! is_array($accepted) || ($accepted['number'] ?? null) !== $number)) {
                return $result + ['status' => 'invalid_response'];
            }

            return $result + ['status' => 'pending', 'registration' => $registrationError === -18019901 ? 'already_registered' : 'registered',
                'carrier' => $accepted['carrier'] ?? $carrier,
                'limitations' => ['Registration is not shipment acceptance or delivery. Query again after the provider fetches tracking data.']];
        }
        $accepted = data_get($response, 'data.accepted', []);
        if ($error !== null) {
            return $result + $this->rejected($error);
        }
        if (! is_array($accepted) || count($accepted) !== 1) {
            return $result + ['status' => count((array) $accepted) > 1 ? 'ambiguous_carrier' : 'invalid_response'];
        }
        $shipment = $accepted[0];
        if (! is_array($shipment) || ($shipment['number'] ?? null) !== $number || ($carrier !== null && ($shipment['carrier'] ?? null) !== $carrier)) {
            return $result + ['status' => 'invalid_response'];
        }
        $info = $shipment['track_info'] ?? [];
        $status = data_get($info, 'latest_status.status');
        if (! is_string($status) || $status === '') {
            return $result + ['status' => 'pending', 'carrier' => $shipment['carrier'] ?? $carrier];
        }
        $providers = data_get($info, 'tracking.providers', []);
        $events = [];
        foreach (is_array($providers) ? $providers : [] as $provider) {
            $providerEvents = $provider['events'] ?? [];
            if (! is_array($providerEvents)) {
                return $result + ['status' => 'invalid_response'];
            }
            foreach ($providerEvents as $event) {
                if (! is_array($event)) {
                    return $result + ['status' => 'invalid_response'];
                }
                $events[] = $this->event($event);
            }
        }

        return $result + [
            'status' => $status === 'NotFound' ? 'not_found' : 'found',
            'carrier' => $shipment['carrier'] ?? $carrier,
            'latest_status' => Arr::only($info['latest_status'], ['status', 'sub_status', 'sub_status_descr']),
            'latest_event' => is_array($info['latest_event'] ?? null) ? $this->event($info['latest_event']) : null,
            'events' => $events,
            'limitations' => ['Provider data may lag carrier scans. queried_at is lookup time, not carrier event time.',
                'Carrier delivery does not establish warehouse receipt, inspection or refund execution.'],
        ];
    }

    private function request(string $endpoint, array $item): array
    {
        try {
            $response = Http::withHeaders(['17token' => trim((string) config('services.track17.token'))])
                ->acceptJson()->connectTimeout(5)->timeout((int) config('services.track17.timeout', 20))
                ->withOptions(['allow_redirects' => false])->post('https://api.17track.net/track/v2.4/'.$endpoint, [$item]);
        } catch (ConnectionException) {
            return ['status' => 'unavailable', 'reason' => 'network_error'];
        }
        if (! $response->successful()) {
            return ['status' => 'unavailable', 'reason' => 'http_error', 'http_status' => $response->status()];
        }
        $data = $response->json();
        if (! is_array($data) || ($data['code'] ?? null) !== 0 || ! is_array($data['data'] ?? null)) {
            // Do not expose raw errors, response bodies or request headers containing credentials.
            return ['status' => 'invalid_response'];
        }
        foreach (['accepted', 'rejected'] as $key) {
            if (isset($data['data'][$key]) && (! is_array($data['data'][$key]) || ! array_is_list($data['data'][$key]))) {
                return ['status' => 'invalid_response'];
            }
        }
        $error = data_get($data, 'data.rejected.0.error.code');
        if ($error !== null && ! is_int($error)) {
            return ['status' => 'invalid_response'];
        }

        return $data;
    }

    private function rejected(int $code): array
    {
        return ['status' => match ($code) {
            -18019902 => 'not_registered',
            -18019903 => 'ambiguous_carrier',
            -18019908 => 'quota_exhausted',
            -18019909 => 'pending',
            -18019823 => 'carrier_access_restricted',
            default => 'rejected',
        }, 'provider_error_code' => $code] + ($code === -18019823
            ? ['reason' => 'Carrier policy requires a paid package and additional activation steps in the 17TRACK account.'] : []);
    }

    private function event(array $event): array
    {
        return Arr::only($event, ['time_iso', 'time_utc', 'description', 'location', 'stage', 'sub_status']);
    }
}
