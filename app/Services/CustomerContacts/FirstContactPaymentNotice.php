<?php

namespace App\Services\CustomerContacts;

/** Recognize only the observed PayPal receipt, cross-checked against the paid order. */
class FirstContactPaymentNotice
{
    public function matches(array $ticket, array $facts): bool
    {
        $order = $facts['order'];
        $site = data_get($facts, 'snapshot.identity.site_key');
        $recipients = config('first_contact.paypal_receipt_recipients.'.$site, []);
        $email = strtolower((string) data_get($order, 'customer.email', ''));
        $transaction = $order['transaction_id'] ?? '';
        $amount = data_get($order, 'amounts.pay_amount');
        if (! $recipients || data_get($order, 'status.payment_status') !== 1
            || ($order['payment_channel'] ?? '') !== 'paypal' || ($order['payment_method'] ?? '') !== 'paypal-rest'
            || ! is_string($transaction) || ! preg_match('/\A[A-Z0-9]{17}\z/', $transaction)
            || ! is_numeric($amount) || (float) $amount <= 0 || ! filter_var($email, FILTER_VALIDATE_EMAIL)
            || strtolower((string) data_get($ticket, 'requester.email')) !== $email
            || ($ticket['createdByType'] ?? '') !== 'system' || ($ticket['subject'] ?? '') !== '已收到付款通知'
            || filled(data_get($ticket, 'assignment.agent.ID'))
            || data_get($ticket, 'source.type') !== 'email'
            || strtolower((string) data_get($ticket, 'source.from')) !== 'service@intl.paypal.com') {
            return false;
        }
        $messages = [];
        foreach ($ticket['events'] ?? [] as $event) {
            if (! in_array($event['type'] ?? '', ['message', 'silo'], true)) {
                return false;
            }
            if ($event['type'] === 'message') {
                $messages[] = $event;
            }
        }
        if (count($messages) !== 1 || data_get($messages[0], 'author.type') !== 'client'
            || strtolower((string) data_get($messages[0], 'author.email')) !== $email
            || data_get($messages[0], 'message.isPrivate') !== false
            || data_get($messages[0], 'source.type') !== 'email'
            || strtolower((string) data_get($messages[0], 'source.from')) !== 'service@intl.paypal.com') {
            return false;
        }
        $text = str_replace(["\r\n", "\r", "\u{00a0}"], ["\n", "\n", ' '], (string) data_get($messages[0], 'message.text', ''));
        $paid = preg_quote(number_format((float) $amount, 2, '.', ''), '/');
        if (! preg_match('/您已收到来自[^\n]*'.preg_quote($email, '/').'[^\n]*\$'.$paid.'\s*USD[^\n]*付款/iu', $text)
            || ! preg_match('/交易号\s*\n'.preg_quote($transaction, '/').'(?![A-Z0-9])/u', $text)
            || ! preg_match('/给商家的说明\s*\n买家没有输入任何说明。/u', $text)
            || ! str_contains($text, '请勿回复本电子邮件。')) {
            return false;
        }
        foreach ($recipients as $recipient) {
            if (preg_match('/收款人[：:]\s*'.preg_quote($recipient, '/').'(?![a-z0-9@._+\-])/iu', $text)) {
                return true;
            }
        }

        return false;
    }
}
