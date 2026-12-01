<?php

namespace App\Services\CustomerContacts\Comments;

use App\Services\CustomerContacts\Investigation\InvestigationContract;
use App\Services\CustomerContacts\Investigation\InvestigationEvidence;
use RuntimeException;

class CommentPolicy
{
    public function eligible(array $facts, array $ids, bool $resuming = false): ?string
    {
        $o = $facts['order'];
        $number = $o['order_no'] ?? '';
        $sid = data_get($o, 'site.id');
        if (! preg_match('/\A(dad|ebd)\d{8}-\d+\z/', $number, $m) || $sid !== ($m[1] === 'dad' ? 35 : 36)
            || data_get($facts, 'snapshot.identity.console_key') !== 'seawave'
            || data_get($facts, 'snapshot.identity.oid') !== ($o['id'] ?? null)
            || data_get($facts, 'snapshot.identity.sid') !== $sid
            || data_get($facts, 'snapshot.identity.order_number') !== $number) {
            return 'identity_mismatch';
        }
        if (data_get($o, 'status.payment_status') !== 1 || data_get($o, 'status.shipping_status') !== 0
            || ! in_array(data_get($o, 'status.order_status_text'), ['待处理', '待确认'], true)
            || ($o['production_started'] ?? false) === true || ! empty($o['refunds']) || data_get($o, 'status.refund_status', 0) !== 0) {
            return 'order_stage_or_refund';
        }
        foreach ($o['notes'] ?? [] as $v) {
            if (filled($v)) {
                return 'order_notes_need_review';
            }
        }
        $found = [];
        foreach ($facts['snapshot']['contacts'] as $c) {
            if (! empty($c['released_at']) || ! empty($c['deleted_at'])) {
                continue;
            }
            if (($c['source'] ?? '') !== 'initial_comment' || ! in_array($c['id'], $ids, true)) {
                return 'other_unresolved_contact';
            }
            $found[] = $c['id'];
            if (($c['oid'] ?? null) !== $o['id'] || data_get($c, 'order.sid') !== $sid
                || data_get($c, 'order.number') !== $number || ! ($c['blocks_assignment'] ?? false)
                || ! data_get($c, 'order.blocked') || ($c['blocks_production'] ?? false)
                || ! empty($c['last_published_at']) || ! empty($c['production_released_at'])
                || ! empty($c['customer_images']) || ! empty($c['note_images'])
                || filled($c['factory_reply'] ?? '') || ! is_string($c['source_comment'] ?? null) || trim($c['source_comment']) === '') {
                return 'contact_scope_or_content';
            }
            if (! $resuming && (($c['version'] ?? null) !== 1 || ($c['recorder'] ?? '') !== '系统'
                || ($c['status'] ?? '') !== 'service' || filled($c['customer_requirement'] ?? '') || filled($c['internal_note'] ?? ''))) {
                return 'human_owned';
            }
            $history = array_values(array_filter($facts['snapshot']['histories'], fn ($h) => ($h['case_id'] ?? null) === $c['id']));
            if (! $resuming && (count($history) !== 1 || $history[0]['operation'] !== 'create' || $history[0]['actor_id'] !== 'system')) {
                return 'human_owned';
            }
            foreach ($c['item_ids'] ?? [] as $id) {
                $item = collect($o['items'] ?? [])->firstWhere('id', $id);
                if (! $item || ($item['status'] ?? null) !== 1 || ($item['type'] ?? '') !== 'dress'
                    || trim((string) ($item['item_note'] ?? '')) !== trim($c['source_comment'])) {
                    return 'item_scope_or_note_mismatch';
                }
            }
            if (empty($c['item_ids'])) {
                return 'missing_item_scope';
            }
        }
        sort($found);
        sort($ids);

        return $found === $ids && $found !== [] ? null : 'contact_set_changed';
    }

    public function input(array $facts, array $ids): array
    {
        $contacts = array_values(array_filter($facts['snapshot']['contacts'], fn ($c) => in_array($c['id'], $ids, true)));
        $itemIds = array_unique(array_merge(...array_column($contacts, 'item_ids')));

        return ['policy_version' => config('order_comments.policy_version'), 'order' => $facts['order']['order_no'],
            'contacts' => array_map(fn ($c) => array_intersect_key($c, array_flip(['id', 'source_comment', 'item_ids'])), $contacts),
            'items' => array_values(array_map(fn ($i) => array_intersect_key($i, array_flip([
                'id', 'type', 'status', 'item_code', 'color', 'size', 'quantity', 'custom_measurements', 'additional_service', 'item_note',
            ])), array_filter($facts['order']['items'], fn ($i) => in_array($i['id'], $itemIds, true))))];
    }

    public static function schema(): array
    {
        $str = ['type' => 'string'];
        $obj = fn ($p) => ['type' => 'object', 'additionalProperties' => false, 'required' => array_keys($p), 'properties' => $p];

        return $obj(['order' => $str, 'decisions' => ['type' => 'array', 'items' => $obj([
            'contact_id' => ['type' => 'integer'], 'category' => ['type' => 'string', 'enum' => ['no_request', 'same_color', 'simple_measurements', 'manual']],
            'translation_zh' => $str, 'reason_zh' => $str, 'evidence_quote' => $str,
        ])]]);
    }

    public function validate(array $plan, array $input): void
    {
        app(InvestigationContract::class)->shape($plan, self::schema());
        if ($plan['order'] !== $input['order'] || count($plan['decisions']) !== count($input['contacts'])) {
            throw new RuntimeException('Comment classification identity or coverage mismatch.');
        }
        $seen = [];
        foreach ($plan['decisions'] as $d) {
            $c = collect($input['contacts'])->firstWhere('id', $d['contact_id']);
            if (! $c || in_array($d['contact_id'], $seen, true) || trim($d['reason_zh']) === ''
                || trim($d['translation_zh']) === '' || trim($d['evidence_quote']) === ''
                || ! str_contains($c['source_comment'], $d['evidence_quote']) || mb_strlen($d['translation_zh']) > 3000) {
                throw new RuntimeException('Comment classification evidence mismatch.');
            }
            $seen[] = $d['contact_id'];
            // Initial production whitelist deliberately requires both semantic review and a narrow lexical gate.
            // An unrecognised sentence still receives Codex analysis, but always goes to a person.
            $text = trim(preg_replace('/\s+/u', ' ', $c['source_comment']));
            if ($d['category'] === 'no_request' && ! preg_match('/\A(?:thank you(?: very much)?|thanks(?: so much)?|hope it will fit me|i hope it fits(?: me)?)[.!\s]*\z/iu', $text)) {
                throw new RuntimeException('Outside initial no-request whitelist.');
            }
            if ($d['category'] === 'same_color') {
                if (! preg_match('/\Aplease make sure this dress is in (ivory|white|black)[.!\s]*\z/iu', $text, $m)) {
                    throw new RuntimeException('Outside initial same-color whitelist.');
                }
                foreach ($c['item_ids'] as $id) {
                    $item = collect($input['items'])->firstWhere('id', $id);
                    if (! $item || strcasecmp(trim($item['color'] ?? ''), $m[1]) !== 0) {
                        throw new RuntimeException('Requested color conflicts with current item.');
                    }
                }
            }
            if ($d['category'] === 'simple_measurements') {
                $translation = $this->measurementTranslation($c['source_comment']);
                if ($translation === null || $d['translation_zh'] !== $translation) {
                    throw new RuntimeException('Simple measurement content, values, units or translation mismatch.');
                }
            }
        }
    }

    /** Preserve explicitly supplied reference measurements; never infer units or change dress sizing. */
    public function measurementTranslation(string $text): ?string
    {
        $lines = preg_split('/[\r\n;；]+/u', trim($text));
        $translated = [];
        $seen = [];
        foreach ($lines as $line) {
            if (! preg_match('/\A\s*(Heel height|Arm girth)\s*:\s*(\d+(?:\.\d+)?)\s*("|″|inches|inch|in|cm|centimeters|centimetres)\s*\z/iu', $line, $m)
                || (float) $m[2] <= 0 || isset($seen[strtolower($m[1])])) {
                return null;
            }
            $seen[strtolower($m[1])] = true;
            $label = strtolower($m[1]) === 'heel height' ? '鞋跟高度' : '臂围';
            $unit = in_array(strtolower($m[3]), ['cm', 'centimeters', 'centimetres'], true) ? '厘米' : '英寸';
            $translated[] = $label.'：'.$m[2].$unit;
        }

        return $translated === [] ? null : implode('；', $translated);
    }

    public static function hash(array $value): string
    {
        return InvestigationEvidence::hash($value);
    }
}
