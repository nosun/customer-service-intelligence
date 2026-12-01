<?php

namespace App\Services\CustomerContacts\Comments;

use App\Services\ConsoleNew\ConsoleNewConnections;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Save reviewed notes, publish explicit supplemental measurements, then release the target contact. */
class CommentExecutor
{
    public function __construct(private readonly CommentStore $store, private readonly ConsoleNewConnections $connections) {}

    public function step(array $record, int $id, string $action, array $payload, callable $freshness): array
    {
        $key = 'contact-'.$id.'-'.$action;
        $old = $record['steps'][$key] ?? null;
        if (($old['state'] ?? '') === 'verified') {
            return $record;
        }
        $current = $this->contact($id);
        if ($action === 'publish') {
            $decision = collect($record['reviewed']['plan']['decisions'] ?? [])->firstWhere('contact_id', $id);
            if (($decision['category'] ?? '') !== 'simple_measurements' || count($current['work_order_ids'] ?? []) !== 1
                || ($current['customer_requirement'] ?? '') !== $decision['translation_zh']) {
                throw new RuntimeException('Only reviewed supplemental measurements may be published.');
            }
        }
        if (in_array($old['state'] ?? '', ['confirming', 'unknown'], true)) {
            if ($this->matches($current, $old, $action)) {
                $record['steps'][$key]['state'] = 'verified';
                $record['steps'][$key]['readback'] = $current;
                $this->save($record);

                return $record;
            }
            throw new RuntimeException('Unknown comment write requires reconciliation; no automatic retry.');
        }
        if (($current['source'] ?? '') !== 'initial_comment' || ($current['oid'] ?? null) !== $record['oid']
            || data_get($current, 'order.number') !== $record['order_number'] || data_get($current, 'order.sid') !== $record['sid']
            || ! empty($current['released_at']) || ! empty($current['deleted_at'])) {
            throw new RuntimeException('Comment mutation target no longer matches.');
        }
        $freshness();
        $preview = $this->request($id, $action, $payload);
        $d = $preview['data'];
        $before = $d['diff']['before'] ?? null;
        $after = $d['diff']['after'] ?? null;
        if (($d['allowed'] ?? false) !== true || empty($d['confirm_token']) || empty($d['expires_at'])
            || ! is_array($before) || ! is_array($after) || CarbonImmutable::parse($d['expires_at'], 'Asia/Shanghai')->isPast()) {
            throw new RuntimeException('Invalid comment action preview.');
        }
        foreach ($before as $field => $value) {
            if ($field !== 'updated_at' && array_key_exists($field, $current) && $current[$field] !== $value) {
                throw new RuntimeException('Comment changed before actual preview.');
            }
        }
        $expected = $before;
        if ($action === 'edit') {
            $expected = [...$before, ...$payload['changes'], 'version' => $payload['version'] + 1];
            if (($before['customer_requirement'] ?? '') !== $payload['changes']['customer_requirement'] && isset($after['customer_revision'])) {
                if (! is_int($after['customer_revision']) || $after['customer_revision'] < 1) {
                    throw new RuntimeException('Invalid requirement revision in comment preview.');
                }
                $expected['customer_revision'] = $after['customer_revision'];
            }
        } elseif ($action === 'publish') {
            if (empty($after['last_published_at']) || ($after['has_publication'] ?? null) !== true || ($after['dirty'] ?? null) !== false) {
                throw new RuntimeException('Publish preview lacks the target requirement handoff.');
            }
            $expected = [...$expected, 'last_published_at' => $after['last_published_at'], 'has_publication' => true, 'dirty' => false];
        } else {
            if (empty($after['released_at']) || ! empty($before['released_at'])) {
                throw new RuntimeException('Release preview lacks the target release.');
            }
            $expected['released_at'] = $after['released_at'];
            // Source release may clear the order aggregate and perform its own normal supplier assignment.
            // No other order field is accepted in the target-contact preview.
            if (isset($before['order']['blocked'], $after['order']['blocked'])) {
                if (! is_bool($after['order']['blocked'])) {
                    throw new RuntimeException('Invalid order blocking aggregate.');
                }
                $expected['order']['blocked'] = $after['order']['blocked'];
            }
        }
        unset($expected['updated_at'], $after['updated_at']);
        if (CommentPolicy::hash($expected) !== CommentPolicy::hash($after)) {
            throw new RuntimeException('Unexpected fields in actual comment preview.');
        }
        if (CommentPolicy::hash($current) !== CommentPolicy::hash($this->contact($id))) {
            throw new RuntimeException('Preview did not roll back or colleague changed the contact.');
        }
        $freshness();
        $record['steps'][$key] = ['state' => 'confirming', 'action' => $action, 'request' => $payload, 'preview' => $preview,
            'before' => $current, 'authorization_id' => config('order_comments.authorization_id'),
            'idempotency_key' => 'csi:comment:'.$record['order_number'].':'.$id.':'.$action.':v1'];
        $this->save($record);
        try {
            $response = $this->request($id, $action, [...$payload, 'preview' => false, 'confirm_token' => $d['confirm_token'],
                'idempotency_key' => $record['steps'][$key]['idempotency_key']]);
            $record['steps'][$key]['response'] = $response;
            $readback = $this->contact($id);
            if (! $this->matches($readback, $record['steps'][$key], $action)) {
                throw new RuntimeException('Comment action readback mismatch.');
            }
            $record['steps'][$key]['state'] = 'verified';
            $record['steps'][$key]['readback'] = $readback;
            $this->save($record);
        } catch (\Throwable $e) {
            $record['steps'][$key]['state'] = 'unknown';
            $this->save($record);
            throw $e;
        }

        return $record;
    }

    public function contact(int $id): array
    {
        return $this->connections->connection('seawave')->read('customer-contact', [], (string) $id)['data'];
    }

    private function matches(array $c, array $step, string $action): bool
    {
        $expected = $step['before'];
        if ($action === 'edit') {
            $expected = [...$expected, ...$step['request']['changes'], 'version' => $step['request']['version'] + 1];
        } elseif ($action === 'publish') {
            if (empty($c['last_published_at']) || ($c['has_publication'] ?? null) !== true || ($c['dirty'] ?? null) !== false) {
                return false;
            }
            $expected = [...$expected, 'last_published_at' => $c['last_published_at'], 'has_publication' => true, 'dirty' => false];
        } else {
            if (empty($c['released_at'])) {
                return false;
            }
            $expected['released_at'] = $c['released_at'];
        }
        // Release changes the nested aggregate; verify target business fields independently.
        foreach (['id', 'oid', 'source', 'status', 'recorder', 'version', 'source_comment', 'customer_requirement',
            'internal_note', 'factory_reply', 'item_ids', 'work_order_ids', 'released_at', 'deleted_at', 'last_published_at',
            'production_released_at', 'customer_images', 'note_images', 'blocks_assignment', 'blocks_production', 'has_publication', 'dirty'] as $k) {
            if (($expected[$k] ?? null) !== ($c[$k] ?? null)) {
                return false;
            }
        }

        return data_get($c, 'order.number') === data_get($expected, 'order.number')
            && data_get($c, 'order.sid') === data_get($expected, 'order.sid');
    }

    private function request(int $id, string $action, array $payload): array
    {
        if (rtrim((string) config('services.console_new.base_url'), '/') !== 'https://console-new.seawavetech.com/api/admin'
            || ! in_array($action, ['edit', 'publish', 'release'], true)) {
            throw new RuntimeException('Unauthorized comment endpoint or action.');
        }
        if ($action === 'edit' && (array_keys($payload['changes'] ?? []) !== ['internal_note', 'recorder', 'status', 'customer_requirement']
            || $payload['changes']['recorder'] !== 'nosun-agent' || $payload['changes']['status'] !== 'done'
            || ! is_int($payload['version'] ?? null) || mb_strlen($payload['changes']['internal_note']) > 20000
            || mb_strlen($payload['changes']['customer_requirement']) > 3000)) {
            throw new RuntimeException('Unsupported phase-one comment edit.');
        }
        $http = Http::baseUrl(rtrim(config('services.console_new.base_url'), '/').'/')->withToken(config('services.console_new.token'))
            ->acceptJson()->connectTimeout(8)->timeout(25);
        $r = $action === 'edit' ? $http->patch('customer-contacts/'.$id, $payload) : $http->post('customer-contacts/'.$id.'/'.$action, $payload);
        if (! $r->successful() || $r->json('success') !== true || ! is_array($r->json('data'))) {
            throw new RuntimeException('Console comment action failed; private intent retained.');
        }

        return $r->json();
    }

    private function save(array $r): void
    {
        $this->store->write('order-'.$r['order_number'], $r);
    }
}
