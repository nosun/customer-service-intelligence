<?php

namespace App\Services\CustomerContacts\Comments;

use App\Services\CustomerContacts\ConsoleContactReader;
use App\Services\CustomerContacts\FirstContactEvidence;
use App\Services\CustomerContacts\FirstContactNotifier;
use App\Services\CustomerContacts\Investigation\InvestigationEvidence;
use RuntimeException;

class CommentAutomation
{
    public function __construct(private readonly CommentStore $store, private readonly ConsoleContactReader $reader,
        private readonly FirstContactEvidence $evidence, private readonly CommentPolicy $policy,
        private readonly CommentClassifier $classifier, private readonly CommentExecutor $executor,
        private readonly FirstContactNotifier $notifier) {}

    public function run(bool $execute = false, bool $initialize = false): array
    {
        $lock = $this->store->lock();
        try {
            $this->evidence->assertEndpoint();
            $all = $this->scan();
            $baseline = $this->store->read('baseline');
            if ($initialize) {
                if ($baseline !== null) {
                    throw new RuntimeException('Baseline already exists and must not be reset.');
                }
                $baseline = ['created_at' => now()->toIso8601String(), 'contact_ids' => array_column($all, 'id'),
                    'policy_version' => config('order_comments.policy_version')];
                $this->store->write('baseline', $baseline);
            }
            if ($baseline === null) {
                throw new RuntimeException('Initialize a complete existing-contact baseline before running.');
            }
            if ($execute) {
                $this->authorize();
            }
            $groups = [];
            foreach ($all as $c) {
                if (empty($c['deleted_at']) && empty($c['released_at']) && ($c['status'] ?? '') !== 'done') {
                    $number = data_get($c, 'order.number', '');
                    if (! preg_match('/\A(?:dad|ebd)\d{8}-\d+\z/', $number) || ! in_array(data_get($c, 'order.sid'), [35, 36], true)) {
                        throw new RuntimeException('Unexpected site/order in comment scan.');
                    }
                    $groups[$number][] = $c;
                }
            }
            // Include interrupted/partially completed orders even if their contact is already done.
            foreach ($this->store->orders() as $r) {
                if (in_array($r['state'] ?? '', ['prepared', 'executing', 'reconcile_required'], true)) {
                    $groups[$r['order_number']] ??= [];
                }
            }
            ksort($groups);
            $report = ['started_at' => now()->toIso8601String(), 'console' => 'seawave', 'mode' => $execute ? 'live' : 'read_only',
                'complete_scan' => true, 'total_comment_contacts' => count($all), 'baseline_contacts' => count($baseline['contact_ids']),
                'orders' => [], 'errors' => 0];
            $processed = 0;
            foreach ($groups as $number => $contacts) {
                $old = $this->store->read('order-'.$number);
                if ($old === null && array_intersect(array_column($contacts, 'id'), $baseline['contact_ids']) !== []) {
                    $report['orders'][] = ['order' => $number, 'state' => 'baseline_human_owned'];

                    continue;
                }
                if ($old !== null && in_array($old['state'], ['released', 'manual_review', 'failed'], true)) {
                    $report['orders'][] = ['order' => $number, 'state' => $old['state']];

                    continue;
                }
                if ($processed >= (int) config('order_comments.limit', 3)) {
                    $report['orders'][] = ['order' => $number, 'state' => 'next_cycle'];

                    continue;
                }
                $processed++;
                try {
                    $report['orders'][] = ($old['state'] ?? '') === 'reconcile_required'
                        ? ($execute ? $this->reconcile($old) : ['order' => $number, 'state' => 'reconcile_required'])
                        : $this->process($number, array_column($contacts, 'id'), $old, $execute);
                } catch (\Throwable $e) {
                    $report['errors']++;
                    if ($execute) {
                        $r = $this->store->read('order-'.$number) ?? ['order_number' => $number, 'steps' => []];
                        $r['state'] = array_filter($r['steps'], fn ($s) => in_array($s['state'], ['confirming', 'unknown'], true))
                            ? 'reconcile_required' : 'failed';
                        $r['error_type'] = class_basename($e);
                        $r['reason'] = 'execution_or_evidence_failed';
                        $this->save($r);
                    }
                    $report['orders'][] = ['order' => $number, 'state' => 'failed', 'error_type' => class_basename($e)];
                }
            }
            $report['notifications'] = $execute ? $this->notifications() : ['sent' => 0, 'pending' => 0];
            $report['finished_at'] = now()->toIso8601String();
            $this->store->write($execute ? 'last-run' : 'last-read-only', $report);

            return $report;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function process(string $number, array $ids, ?array $record, bool $execute): array
    {
        $facts = $this->evidence->facts($number);
        if ($record === null) {
            $record = ['order_number' => $number, 'oid' => $facts['order']['id'], 'sid' => $facts['order']['site']['id'],
                'contact_ids' => $ids, 'state' => 'discovered', 'steps' => [], 'facts' => $facts, 'created_at' => now()->toIso8601String()];
            if ($reason = $this->policy->eligible($facts, $ids)) {
                return $this->manual($record, $reason, $execute);
            }
            $communication = $this->evidence->helpdeskCommunication($facts);
            if (($communication['complete'] ?? false) !== true || ($communication['clear'] ?? false) !== true) {
                return $this->manual($record, 'related_communication_needs_review', $execute);
            }
            $input = $this->policy->input($facts, $ids);
            $reviewed = $this->classifier->classify($input);
            $this->policy->validate($reviewed['plan'], $input);
            $record += ['reviewed' => $reviewed, 'facts' => $facts, 'communication' => $communication,
                'expected_business_hash' => $this->businessHash($facts),
                'communication_hash' => $this->communicationHash($communication)];
            if (collect($reviewed['plan']['decisions'])->contains(fn ($d) => $d['category'] === 'manual')) {
                return $this->manual($record, 'complex_comment', $execute);
            }
            $measurementWorkOrders = [];
            foreach ($reviewed['plan']['decisions'] as $d) {
                if ($d['category'] !== 'simple_measurements') {
                    continue;
                }
                $c = collect($facts['snapshot']['contacts'])->firstWhere('id', $d['contact_id']);
                $work = count($c['work_order_ids'] ?? []) === 1
                    ? collect($facts['snapshot']['work_orders'])->firstWhere('id', $c['work_order_ids'][0]) : null;
                if (count($c['item_ids'] ?? []) !== 1 || ! $work || ($work['order_no'] ?? '') !== $number
                    || ($work['customer_requirements'] ?? null) !== [] || in_array($work['id'], $measurementWorkOrders, true)) {
                    return $this->manual($record, 'measurement_handoff_scope', $execute);
                }
                $measurementWorkOrders[] = $work['id'];
            }
            $record['state'] = 'prepared';
            if ($execute) {
                $this->save($record);
            }
        }
        if (! $execute) {
            return ['order' => $number, 'state' => 'prepared_read_only',
                'categories' => array_column($record['reviewed']['plan']['decisions'], 'category')];
        }
        $this->authorize();
        $record['expected_business_hash'] = $this->expectedHash($record);
        // Resume only from the exact reviewed and persisted model artefact.
        $reviewed = $record['reviewed'];
        $saved = $this->store->read($reviewed['run_id'].'-reviewed');
        $input = $this->policy->input($record['facts'], $record['contact_ids']);
        $this->policy->validate($reviewed['plan'], $input);
        if (($saved['plan'] ?? null) !== $reviewed['plan'] || ($saved['review'] ?? null) !== $reviewed['review']
            || ($reviewed['review']['approved'] ?? false) !== true || ($reviewed['review']['issues'] ?? null) !== []
            || ($reviewed['review']['plan_hash'] ?? '') !== CommentPolicy::hash($reviewed['plan'])
            || ($saved['input_hash'] ?? '') !== $reviewed['input_hash'] || CommentPolicy::hash($input) !== $reviewed['input_hash']) {
            throw new RuntimeException('Reviewed comment artefact invalid or missing.');
        }
        foreach ($reviewed['plan']['decisions'] as $d) {
            if (! in_array($d['category'], ['no_request', 'same_color', 'simple_measurements'], true)) {
                throw new RuntimeException('Nonautomatic comment decision reached executor.');
            }
            $id = $d['contact_id'];
            $current = $this->executor->contact($id);
            $note = trim(($current['internal_note'] ?? '')."\n[nosun-agent][".config('order_comments.policy_version').'] '.
                match ($d['category']) {
                    'no_request' => '备注无具体业务诉求，无需工厂制作指令。',
                    'same_color' => '备注仅重申当前已选颜色，规格核对一致。',
                    'simple_measurements' => '备注补充明确的鞋跟高度／臂围，原始数值和单位已核对并保存至顾客制作要求。',
                });
            $payload = ['preview' => true, 'reason' => '用户授权下单备注自动处理；'.config('order_comments.authorization_id'),
                'version' => $current['version'], 'changes' => ['internal_note' => $note, 'recorder' => 'nosun-agent', 'status' => 'done',
                    'customer_requirement' => $d['category'] === 'no_request' ? '' : $d['translation_zh']]];
            $freshness = function () use (&$record): void {
                $this->assertFresh($record);
            };
            $record['state'] = 'executing';
            $this->save($record);
            foreach ($d['category'] === 'simple_measurements' ? ['edit', 'publish', 'release'] : ['edit', 'release'] as $action) {
                $key = 'contact-'.$id.'-'.$action;
                if (($record['steps'][$key]['state'] ?? '') === 'verified') {
                    continue;
                }
                $record = $this->executor->step($record, $id, $action, $action === 'edit' ? $payload
                    : ['preview' => true, 'reason' => $action === 'publish'
                        ? '用户授权将无歧义补充量体资料交接至对应工单'
                        : '用户授权完成简单下单备注后解除目标备注事项'], $freshness);
                // Derive expected facts only from the verified action readback, never absorb an unrelated fresh edit.
                $record['expected_business_hash'] = $this->expectedHash($record);
                $this->save($record);
                if ($action !== 'release') {
                    $this->assertFresh($record);
                }
            }
        }
        $readback = $this->evidence->facts($number);
        foreach ($record['contact_ids'] as $id) {
            $c = collect($readback['snapshot']['contacts'])->firstWhere('id', $id);
            if (! $c || empty($c['released_at']) || $c['status'] !== 'done') {
                throw new RuntimeException('Final comment release verification failed.');
            }
            $d = collect($reviewed['plan']['decisions'])->firstWhere('contact_id', $id);
            if ($d['category'] === 'simple_measurements') {
                $work = collect($readback['snapshot']['work_orders'])->firstWhere('id', $c['work_order_ids'][0]);
                $publication = collect($work['customer_requirements'] ?? [])->where('case_id', $id)->values()->all();
                if (($c['has_publication'] ?? false) !== true || ($c['dirty'] ?? true) !== false
                    || $c['customer_requirement'] !== $d['translation_zh']
                    || $publication !== [['case_id' => $id, 'text' => $d['translation_zh'],
                        'supplier_note' => $d['translation_zh'], 'images' => []]]) {
                    throw new RuntimeException('Final measurement handoff verification failed.');
                }
            }
        }
        $record['state'] = 'released';
        $record['completed_at'] = now()->toIso8601String();
        $record['final_facts'] = $readback;
        $this->save($record);

        return ['order' => $number, 'state' => 'released', 'contact_ids' => $record['contact_ids']];
    }

    private function assertFresh(array $r): void
    {
        $this->authorize();
        $facts = $this->evidence->facts($r['order_number']);
        if ($this->businessHash($facts) !== $r['expected_business_hash']) {
            throw new RuntimeException('Business facts changed after comment review.');
        }
        $communication = $this->evidence->helpdeskCommunication($facts);
        if (($communication['complete'] ?? false) !== true || ($communication['clear'] ?? false) !== true
            || $this->communicationHash($communication) !== $r['communication_hash']) {
            throw new RuntimeException('Communication changed after comment review.');
        }
    }

    private function reconcile(array $r): array
    {
        // Unknown results are ONLY read back. No alternate key, preview or new confirmation is issued here.
        foreach ($r['steps'] as $key => $step) {
            if (! in_array($step['state'], ['confirming', 'unknown'], true)) {
                continue;
            }
            if (! preg_match('/\Acontact-(\d+)-(edit|publish|release)\z/', $key, $m)) {
                throw new RuntimeException('Invalid reconciliation step.');
            }
            $r = $this->executor->step($r, (int) $m[1], $m[2], $step['request'],
                fn () => throw new RuntimeException('Reconciliation must remain read only.'));
        }
        $allReleased = true;
        foreach ($r['contact_ids'] as $id) {
            $allReleased = $allReleased && ($r['steps']['contact-'.$id.'-release']['state'] ?? '') === 'verified';
        }
        if ($allReleased) {
            $r['state'] = 'released';
            $r['completed_at'] = now()->toIso8601String();
            $r['final_facts'] = $this->evidence->facts($r['order_number']);
        } else {
            $r['expected_business_hash'] = $this->expectedHash($r);
            $r['state'] = 'executing';
            // Before any later write the next cycle checks this expected state and current communication again.
        }
        $this->save($r);

        return ['order' => $r['order_number'], 'state' => $r['state'], 'reconciled' => true];
    }

    private function expectedHash(array $r): string
    {
        $expected = $r['facts'];
        foreach ($r['steps'] as $step) {
            if ($step['state'] === 'verified') {
                foreach ($expected['snapshot']['contacts'] as &$c) {
                    if ($c['id'] === $step['readback']['id']) {
                        $c = $step['readback'];
                    }
                }
                unset($c);
                if (($step['action'] ?? '') === 'publish') {
                    $published = $step['readback'];
                    foreach ($expected['snapshot']['work_orders'] as &$work) {
                        if ($work['id'] === $published['work_order_ids'][0]) {
                            $work['customer_requirements'][] = ['case_id' => $published['id'],
                                'text' => $published['customer_requirement'], 'supplier_note' => $published['customer_requirement'],
                                'images' => $published['customer_images']];
                        }
                    }
                    unset($work);
                }
            }
        }

        return $this->businessHash($expected);
    }

    public function businessHash(array $facts): string
    {
        $o = $facts['order'];
        $contacts = array_map(fn ($c) => array_intersect_key($c, array_flip(['id', 'oid', 'source', 'source_comment', 'status',
            'version', 'recorder', 'customer_requirement', 'internal_note', 'factory_reply', 'released_at', 'deleted_at',
            'last_published_at', 'production_released_at', 'item_ids', 'work_order_ids', 'customer_images', 'note_images',
            'blocks_assignment', 'blocks_production', 'has_publication', 'dirty'])), $facts['snapshot']['contacts']);
        usort($contacts, fn ($a, $b) => $a['id'] <=> $b['id']);

        return CommentPolicy::hash(['order' => array_intersect_key($o, array_flip(['id', 'order_no', 'site', 'customer', 'status', 'items', 'notes', 'refunds', 'production_started'])),
            'contacts' => $contacts, 'work_orders' => $facts['snapshot']['work_orders']]);
    }

    private function communicationHash(array $c): string
    {
        return app(InvestigationEvidence::class)->fingerprint(['facts' => [], 'communication' => $c]);
    }

    private function authorize(): void
    {
        $a = $this->store->read('authorization');
        if (! config('order_comments.enabled') || ($a['enabled'] ?? false) !== true
            || ($a['id'] ?? '') !== config('order_comments.authorization_id')
            || ($a['policy_version'] ?? '') !== config('order_comments.policy_version')) {
            throw new RuntimeException('Order comment automation is not authorized.');
        }
    }

    private function scan(): array
    {
        $all = [];
        for ($page = 1; $page <= (int) config('order_comments.page_limit'); $page++) {
            $batch = $this->reader->candidates($page, 100);
            foreach ($batch['items'] as $c) {
                if (($c['source'] ?? '') === 'initial_comment') {
                    if (isset($all[$c['id']])) {
                        throw new RuntimeException('Duplicate contact across scan pages.');
                    }
                    $all[$c['id']] = $c;
                }
            }
            if ($batch['complete']) {
                return array_values($all);
            }
        }
        throw new RuntimeException('Comment scan incomplete.');
    }

    private function manual(array $r, string $reason, bool $execute): array
    {
        $r['state'] = 'manual_review';
        $r['reason'] = $reason;
        if ($execute) {
            $this->save($r);
        }

        return ['order' => $r['order_number'], 'state' => 'manual_review', 'reason' => $reason];
    }

    private function notifications(): array
    {
        $sent = $pending = 0;
        foreach ($this->store->orders() as $r) {
            if (! in_array($r['state'], ['manual_review', 'failed', 'reconcile_required'], true) || ! empty($r['notified_at'])
                || in_array($r['reason'] ?? '', ['human_owned', 'other_unresolved_contact'], true)) {
                continue;
            }
            try {
                $reason = match ($r['reason'] ?? '') {
                    'complex_comment' => '涉及尺寸、工艺、条件或其他复杂诉求',
                    'related_communication_needs_review' => '存在相关往来，需要核对最新客户要求',
                    'order_stage_or_refund' => '订单阶段或退款情况需要核对',
                    'order_notes_need_review' => '订单已有其他备注需要核对',
                    'execution_or_evidence_failed' => '事实读取、模型复核或执行发生异常',
                    'measurement_handoff_scope' => '补充量体资料需要核对目标工单或已有制作要求',
                    default => '身份、商品或备注资料需要核对',
                };
                if ($this->notifier->send('下单备注｜'.$r['order_number'].'｜需人工核查：'.$reason.'。翻译、证据和已执行步骤见服务器备注处理台账；后续自动动作已暂停，请核对最新状态。')) {
                    $r['notified_at'] = now()->toIso8601String();
                    $this->save($r);
                    $sent++;
                } else {
                    $pending++;
                }
            } catch (\Throwable) {
                $pending++;
            }
        }

        return ['sent' => $sent, 'pending' => $pending];
    }

    private function save(array $r): void
    {
        $this->store->write('order-'.$r['order_number'], $r);
    }
}
