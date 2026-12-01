<?php

namespace App\Services\CustomerContacts;

use App\Services\ConsoleNew\ConsoleNewConnections;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class FirstContactNote
{
    public function __construct(private readonly FirstContactStore $store, private readonly FirstContactEvidence $evidence,
        private readonly ConsoleNewConnections $connections) {}

    public function record(array $record): array
    {
        $this->evidence->assertEndpoint();
        if ($record['state'] !== 'sent' || empty($record['receipt']['gmail_id'])) {
            throw new RuntimeException('Only verified sent mail may be recorded in Console.');
        }
        foreach ($record['assessment']['contacts'] as $original) {
            $id = $original['id'];
            $previous = $record['notes'][$id] ?? [];
            $current = $this->connections->connection('seawave')->read('customer-contact', [], (string) $id)['data'];
            if (($previous['state'] ?? '') === 'written') {
                continue;
            }
            if (in_array($previous['state'] ?? '', ['confirming', 'unknown'], true)) {
                if ($this->matches($current, $previous['request'])) {
                    $record['notes'][$id]['state'] = 'written';
                    $this->save($record);

                    continue;
                }
                $record['attention'] = 'console_note_unknown_requires_review';
                $this->save($record);

                return $record;
            }
            foreach (['id', 'oid', 'version', 'status', 'recorder', 'released_at', 'deleted_at', 'internal_note', 'customer_requirement', 'item_ids', 'work_order_ids'] as $field) {
                if (($current[$field] ?? null) !== ($original[$field] ?? null)) {
                    $record['attention'] = 'console_changed_after_send';
                    $this->save($record);

                    return $record;
                }
            }
            if (($current['order']['blocked'] ?? false) !== true) {
                throw new RuntimeException('Order no longer blocked; do not overwrite colleague actions.');
            }
            $r = $record['receipt'];
            $sent = CarbonImmutable::parse($r['sent_at'])->setTimezone('Asia/Shanghai')->format('Y-m-d H:i:s');
            $until = CarbonImmutable::parse($record['review_due_at'])->setTimezone('Asia/Shanghai')->format('Y-m-d H:i:s');
            $dates = in_array('customer_date_before_eta', $record['assessment']['sources'], true)
                ? '用期'.$record['assessment']['event_date'].'，预计送达'.$record['assessment']['eta'].'；' : '';
            $marker = '[nosun-agent]['.$record['mail']['marker'].']';
            $append = $marker.' 首轮确认邮件已通过Gmail CLI以Alex发送并回查SENT及正文一致；'.$dates.'已告知订单暂停，等待客户回复。Gmail消息'.$r['gmail_id'].'，线程'.$r['thread_id'].'。发送时间'.$sent.'，48小时复核时间'.$until.'（北京时间）。保持订单阻断，后续HelpDesk人工接续。';
            $note = trim(($current['internal_note'] ?? '')."\n".$append);
            $payload = ['preview' => true, 'reason' => '已授权的自动首轮邮件记录；保持订单阻断', 'version' => $current['version'],
                'changes' => ['internal_note' => $note, 'recorder' => 'nosun-agent', 'status' => 'customer']];
            $preview = $this->patch($id, $payload);
            $data = $preview['data'];
            $before = $data['diff']['before'] ?? null;
            $after = $data['diff']['after'] ?? null;
            if (($data['allowed'] ?? false) !== true || empty($data['confirm_token']) || empty($data['expires_at'])
                || ! is_array($before) || ! is_array($after) || ($before['version'] ?? null) !== $current['version']) {
                throw new RuntimeException('Invalid Console preview.');
            }
            $expected = [...$before, ...$payload['changes'], 'version' => $current['version'] + 1];
            unset($expected['updated_at'], $after['updated_at']);
            if ($expected !== $after || ! empty($after['released_at']) || ! empty($after['production_released_at'])
                || CarbonImmutable::parse($data['expires_at'], 'Asia/Shanghai')->isPast()) {
                throw new RuntimeException('Unexpected Console preview side effects.');
            }
            // Standing user authorization covers only this restricted first-letter note/status diff.
            // Preserve the actual preview, consent id and exact request before submitting Confirm.
            $rollback = $this->connections->connection('seawave')->read('customer-contact', [], (string) $id)['data'];
            if ($rollback['version'] !== $current['version'] || $rollback['internal_note'] !== $current['internal_note']
                || $rollback['status'] !== $current['status'] || ($rollback['order']['blocked'] ?? false) !== true) {
                throw new RuntimeException('Console preview rollback/conflict check failed.');
            }
            $record['notes'][$id] = ['state' => 'confirming', 'request' => $payload, 'preview' => $preview,
                'authorization_id' => config('first_contact.authorization_id'), 'started_at' => now()->toIso8601String()];
            $this->save($record);
            try {
                $response = $this->patch($id, [...$payload, 'preview' => false, 'confirm_token' => $data['confirm_token'],
                    'idempotency_key' => 'csi:first-contact:'.$record['order_number'].':'.$id.':sent-note:v1']);
                $record['notes'][$id]['confirm_response'] = $response;
                $readback = $this->connections->connection('seawave')->read('customer-contact', [], (string) $id)['data'];
                $record['notes'][$id]['readback'] = $readback;
                if (! $this->matches($readback, $payload)) {
                    throw new RuntimeException('Console write readback mismatch.');
                }
                $record['notes'][$id]['state'] = 'written';
                $record['notes'][$id]['verified_at'] = now()->toIso8601String();
                $this->save($record);
            } catch (\Throwable $e) {
                $record['notes'][$id]['state'] = 'unknown';
                $record['attention'] = 'console_note_unknown_requires_review';
                $this->save($record);
                throw $e;
            }
        }

        return $record;
    }

    private function matches(array $contact, array $request): bool
    {
        foreach ($request['changes'] as $key => $value) {
            if (($contact[$key] ?? null) !== $value) {
                return false;
            }
        }

        return $contact['version'] === $request['version'] + 1 && empty($contact['released_at'])
            && ($contact['order']['blocked'] ?? false) === true;
    }

    private function save(array $record): void
    {
        $this->store->write('order-'.$record['order_number'], $record);
    }

    private function patch(int $id, array $payload): array
    {
        // This dedicated adapter permits only the explicit first-contact note + recorder + waiting status.
        if (array_keys($payload['changes']) !== ['internal_note', 'recorder', 'status'] || $payload['changes']['status'] !== 'customer'
            || $payload['changes']['recorder'] !== 'nosun-agent') {
            throw new RuntimeException('Unsupported first-contact mutation.');
        }
        $r = Http::baseUrl(rtrim(config('services.console_new.base_url'), '/').'/')
            ->withToken(config('services.console_new.token'))->acceptJson()->connectTimeout(8)->timeout(25)
            ->patch('customer-contacts/'.$id, $payload);
        if (! $r->successful() || $r->json('success') !== true || ! is_array($r->json('data'))) {
            throw new RuntimeException('Console first-contact update failed; inspect private evidence.');
        }

        return $r->json();
    }
}
