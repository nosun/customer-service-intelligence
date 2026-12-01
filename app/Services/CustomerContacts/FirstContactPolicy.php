<?php

namespace App\Services\CustomerContacts;

use Carbon\CarbonImmutable;
use RuntimeException;

/** Bounded templates from the two approved real first-contact cases. No model-generated promises. */
class FirstContactPolicy
{
    public const SOURCES = ['multi_dress', 'customer_date_before_eta'];

    public function assess(array $facts): array
    {
        $s = $facts['snapshot'];
        $o = $facts['order'];
        $i = app(MultiDressPolicy::class)->identity($s);
        if (($o['id'] ?? null) !== $i['oid'] || data_get($o, 'site.id') !== $i['sid'] || ($o['order_no'] ?? '') !== $i['order_number']) {
            throw new RuntimeException('Order identity mismatch.');
        }
        // User's explicit Nov 14 definition: order 待处理/待确认 means not in production.
        if (data_get($o, 'status.payment_status') !== 1 || data_get($o, 'status.shipping_status') !== 0
            || ! in_array(data_get($o, 'status.order_status_text'), ['待处理', '待确认'], true)
            || ($o['production_started'] ?? false) === true || ! empty($o['refunds']) || data_get($o, 'status.refund_status', 0) !== 0) {
            return $this->manual('order_stage_or_refund');
        }
        $email = data_get($o, 'customer.email', '');
        if (! filter_var($email, FILTER_VALIDATE_EMAIL) || preg_match('/[\s<>"\r\n]/', $email)) {
            return $this->manual('invalid_customer_email');
        }
        foreach ($o['notes'] ?? [] as $note) {
            if (filled($note)) {
                return $this->manual('order_notes_require_review');
            }
        }
        $active = array_values(array_filter($s['contacts'], fn ($c) => empty($c['released_at']) && empty($c['deleted_at'])));
        if (! $active || count(array_unique(array_column($active, 'source'))) !== count($active)) {
            return $this->manual('ambiguous_contact_scope');
        }
        foreach ($active as $contact) {
            if (! in_array($contact['source'], self::SOURCES, true) || ! in_array($contact['status'], ['customer', 'service', 'contact'], true)
                || ($contact['order']['blocked'] ?? false) !== true || ($contact['blocks_assignment'] ?? false) !== true
                || ($contact['version'] ?? null) !== 1 || ($contact['recorder'] ?? '') !== '系统'
                || ! empty($contact['last_published_at']) || ! empty($contact['production_released_at'])
                || filled($contact['customer_requirement'] ?? '') || filled($contact['factory_reply'] ?? '')
                || ! empty($contact['customer_images']) || ! empty($contact['note_images']) || filled($contact['source_comment'] ?? '')) {
                return $this->manual('colleague_activity_or_other_blocker');
            }
            // An initial generated ETA note is permitted only when the sole history proves it is the original note.
            $history = array_values(array_filter($s['histories'], fn ($h) => (int) ($h['case_id'] ?? 0) === (int) $contact['id']));
            if (count($history) !== 1 || $history[0]['operation'] !== 'create' || ($history[0]['actor_id'] ?? '') !== 'system'
                || ($history[0]['after']['version'] ?? null) !== 1
                || ($history[0]['after']['internal_note'] ?? '') !== ($contact['internal_note'] ?? '')
                || ($contact['source'] === 'multi_dress' && filled($contact['internal_note'] ?? ''))) {
                return $this->manual('non_pristine_history');
            }
        }
        $sources = array_column($active, 'source');
        $dresses = app(MultiDressPolicy::class)->dresses($s);
        $count = 0;
        foreach ($dresses as $item) {
            foreach (['item_code', 'color', 'size'] as $field) {
                if (! is_string($item[$field] ?? null) || trim($item[$field]) === '' || preg_match('/[\r\n]/', $item[$field])) {
                    return $this->manual('missing_item_attributes');
                }
            }
            if (! is_int($item['quantity']) || $item['quantity'] < 1) {
                return $this->manual('invalid_quantity');
            }
            $count += $item['quantity'];
        }
        if (! $count || (in_array('multi_dress', $sources, true) && $count < 2)) {
            return $this->manual('item_scope_changed');
        }
        $event = $this->date(data_get($o, 'time.customer_event_date'));
        $arrival = $this->date(data_get($o, 'time.arrival_time'));
        $alternate = $this->date(data_get($o, 'time.estimated_delivery_date'));
        if ($alternate && $arrival && $alternate !== $arrival) {
            return $this->manual('conflicting_eta_fields');
        }
        $eta = $alternate ?? $arrival;
        $hasConflict = $event && $eta && $event < $eta;
        if (in_array('customer_date_before_eta', $sources, true) !== (bool) $hasConflict) {
            return $this->manual('eta_trigger_mismatch');
        }
        if ($hasConflict && ($event < now('Asia/Shanghai')->toDateString() || $eta < now('Asia/Shanghai')->toDateString())) {
            return $this->manual('dates_in_past');
        }

        return ['decision' => 'send', 'sources' => $sources, 'contacts' => $active, 'dresses' => $dresses,
            'dress_count' => $count, 'event_date' => $event, 'eta' => $eta];
    }

    public function render(array $facts, array $assessment): array
    {
        if ($assessment['decision'] !== 'send') {
            throw new RuntimeException('Not eligible for first contact.');
        }
        $i = $facts['snapshot']['identity'];
        $brand = config('customer_contacts.sites.'.$i['site_key'].'.brand');
        $number = $i['order_number'];
        $name = trim((string) data_get($facts, 'order.customer.name'));
        $first = preg_split('/\s+/u', $name)[0] ?? '';
        $greeting = preg_match('/\A[\p{L}\p{M}’\x{0027}-]{1,40}\z/u', $first) ? "Hi {$first}," : 'Hi there,';
        $multi = in_array('multi_dress', $assessment['sources'], true);
        $eta = in_array('customer_date_before_eta', $assessment['sources'], true);
        $body = $greeting."\n\nThank you for choosing {$brand}! We really appreciate your order";
        $body .= $multi ? " and would like to take a moment to confirm your dress selection for order {$number}.\n\n" : ".\n\n";
        if ($multi) {
            $body .= "Your order includes the following dresses:\n\n";
            foreach ($assessment['dresses'] as $item) {
                $body .= "- Item {$item['item_code']} — Color: {$item['color']}, Size: {$item['size']}, Quantity: {$item['quantity']}\n";
            }
            $url = config('customer_contacts.sites.'.$i['site_key'].'.policy_url');
            $body .= "\nWe’d also like to share a quick reminder that our return policy doesn’t support ordering multiple dresses just to try on and keeping only one while returning the others. You can find the full policy here:\n{$url}\n\n";
        }
        if ($eta) {
            $event = CarbonImmutable::parse($assessment['event_date'])->format('F j, Y');
            $arrival = CarbonImmutable::parse($assessment['eta'])->format('F j, Y');
            $body .= "We’re reaching out about the delivery timing for your order {$number}. We understand you need your order by {$event}, while the current estimated arrival date is {$arrival}. We’re sorry that this timing may not fit your plans. At the moment, we’re unable to guarantee arrival by {$event}.\n\nYour order is temporarily on hold while we check what works best for you.\n\nIf you’re happy to continue based on the current estimated arrival date, we’d be pleased to proceed with your order. If the timing doesn’t suit your needs, we completely understand. You’re also welcome to cancel and receive a full refund, as your order has not entered production.\n\n";
        }
        if ($multi) {
            $choice = $assessment['dress_count'] === 2 ? 'whether you’d like to keep both dresses or just one? If you’d prefer one, please let us know which item you’d like to keep.' : 'which dresses and quantities you’d like to keep, whether that is all of them or just some.';
            $body .= ($eta ? '' : 'Your order is temporarily on hold while we confirm your selection. ')."Could you please reply within the next 48 hours to let us know {$choice}\n\nIf the dresses are for different people or occasions, please feel free to let us know. And if you’re still deciding, we’re happy to help you review your options before production.\n\nThank you for your understanding. We’re here to help and want you to feel comfortable with your selection.\n\n";
        } else {
            $body .= "Whatever you decide, we’re here to help. Please reply to let us know your preference, and feel free to ask if there’s anything you’d like us to clarify.\n\n";
        }
        $body .= "Warm regards,\nAlex\nCustomer Service\n{$brand}\n";

        return ['site_key' => $i['site_key'], 'order_number' => $number,
            'from' => config('gmail.accounts.'.$i['site_key'].'.email'), 'to' => data_get($facts, 'order.customer.email'),
            'subject' => 'Important Update About Your Order '.$number, 'body' => $body,
            'marker' => 'first-contact-v1-'.$number, 'content_hash' => hash('sha256', $body),
            'template_version' => config('first_contact.template_version')];
    }

    private function manual(string $reason): array
    {
        return ['decision' => 'manual', 'reason' => $reason];
    }

    private function date(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_string($value) || ! preg_match('/\A(\d{4}-\d{2}-\d{2})(?:[ T]\d{2}:\d{2}:\d{2}(?:\.\d+)?Z?)?\z/', $value, $m)) {
            throw new RuntimeException('Invalid event/ETA date format.');
        }
        [$year, $month, $day] = array_map('intval', explode('-', $m[1]));
        if (! checkdate($month, $day, $year)) {
            throw new RuntimeException('Invalid event/ETA date.');
        }

        return $m[1];
    }
}
