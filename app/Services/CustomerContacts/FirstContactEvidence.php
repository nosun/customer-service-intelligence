<?php

namespace App\Services\CustomerContacts;

use App\Services\ConsoleNew\ConsoleNewConnections;
use App\Services\Gmail\GwsClient;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class FirstContactEvidence
{
    public function __construct(private readonly ConsoleContactReader $reader, private readonly ConsoleNewConnections $connections) {}

    public function facts(string $number): array
    {
        $this->assertEndpoint();

        return ['snapshot' => $this->reader->snapshot($number),
            'order' => $this->connections->connection('seawave')->read('order', [], $number)['data']];
    }

    public function assertEndpoint(): void
    {
        $url = $this->connections->connection('seawave')->source()['base_url'];
        if (rtrim($url, '/') !== 'https://console-new.seawavetech.com/api/admin') {
            throw new RuntimeException('Only the production Seawave Console endpoint is authorized.');
        }
    }

    public function communication(array $facts): array
    {
        $started = microtime(true);
        $communication = $this->helpdeskCommunication($facts);
        $site = $facts['snapshot']['identity']['site_key'];
        $email = $facts['order']['customer']['email'];
        $number = $facts['snapshot']['identity']['order_number'];
        $client = $this->gmail($site);
        $this->verifyAccount($site, $client);
        $ids = $client->listMessageIds('in:anywhere {from:'.$email.' to:'.$email.' "'.$number.'"}', (int) config('first_contact.page_limit', 100));
        if (microtime(true) - $started > 120) {
            throw new RuntimeException('Communication check exceeded freshness limit.');
        }

        return [...$communication, 'captured_at' => now()->toIso8601String(),
            'clear' => $communication['clear'] && $ids === [], 'source' => 'helpdesk_gmail', 'gmail_ids' => $ids];
    }

    /** Order comments use HelpDesk as the mail source, including archive, spam and trash. */
    public function helpdeskCommunication(array $facts): array
    {
        $i = $facts['snapshot']['identity'];
        $email = data_get($facts, 'order.customer.email', '');
        if (! filter_var($email, FILTER_VALIDATE_EMAIL) || preg_match('/[\s<>"\r\n]/', $email)) {
            throw new RuntimeException('Invalid customer search address.');
        }
        $number = $i['order_number'];
        $started = microtime(true);
        $tickets = [];
        $checks = [];
        foreach (['order', 'customer'] as $kind) {
            foreach (['tickets', 'archive', 'spam', 'trash'] as $silo) {
                $query = ['silo' => $silo, 'pageSize' => 100, 'sortBy' => 'updatedAt', 'order' => 'desc'];
                $query += $kind === 'order' ? ['query' => $number] : ['requester' => ['email' => $email]];
                $r = $this->helpdesk()->get('tickets', $query);
                if (! $r->successful() || ! is_array($r->json()) || ! array_is_list($r->json())) {
                    throw new RuntimeException('HelpDesk search failed.');
                }
                $batch = $r->json();
                $total = $r->header('X-Total-Results');
                if (is_numeric($total) ? (int) $total > count($batch) : count($batch) >= 100) {
                    throw new RuntimeException('HelpDesk search incomplete; manual review required.');
                }
                $checks[] = ['kind' => $kind, 'silo' => $silo, 'count' => count($batch)];
                foreach ($batch as $ticket) {
                    $tickets[$ticket['ID']] = $ticket;
                }
            }
        }
        // Use the full current ticket, rather than relying on list snippets or the local sync cache.
        foreach (array_keys($tickets) as $id) {
            $r = $this->helpdesk()->get('tickets/'.rawurlencode($id));
            if (! $r->successful() || $r->json('ID') !== $id || ! is_array($r->json('events'))) {
                throw new RuntimeException('HelpDesk detail unavailable.');
            }
            $tickets[$id] = $r->json();
        }
        $nonSystem = [];
        foreach ($tickets as $ticket) {
            if (! $this->systemCopy($ticket, $i['site_key'], $number, $facts)) {
                $nonSystem[] = $ticket['ID'];
            }
        }
        if (microtime(true) - $started > 120) {
            throw new RuntimeException('Communication check exceeded freshness limit.');
        }

        return ['captured_at' => now()->toIso8601String(), 'complete' => true,
            // Customer searches also return payment receipts mapped to the buyer.
            // Every full ticket has been classified; any real/uncertain activity still blocks.
            'clear' => $nonSystem === [], 'source' => 'helpdesk',
            'helpdesk_attention_ids' => $nonSystem,
            'helpdesk_tickets' => array_values($tickets), 'checks' => $checks];
    }

    public function gmail(string $site): GwsClient
    {
        $account = config('gmail.accounts.'.$site);
        if (! is_array($account)) {
            throw new RuntimeException('Unknown Gmail account.');
        }

        return new GwsClient($account['config_dir'], maxAttempts: 1);
    }

    public function verifyAccount(string $site, GwsClient $client): void
    {
        if (strcasecmp($client->profile()['emailAddress'] ?? '', config('gmail.accounts.'.$site.'.email', '')) !== 0) {
            throw new RuntimeException('Gmail account identity mismatch.');
        }
    }

    public function systemCopy(array $t, string $site, string $number, ?array $facts = null): bool
    {
        if ($facts !== null && data_get($facts, 'snapshot.identity.site_key') === $site
            && data_get($facts, 'order.order_no') === $number
            && app(FirstContactPaymentNotice::class)->matches($t, $facts)) {
            return true;
        }
        $allowed = $site === 'dressafford' ? ['support@dressafford-service.com'] : ['support@ellenbridals.com', 'ellenbridals.com@gmail.com'];
        if (! in_array(strtolower(data_get($t, 'requester.email', '')), $allowed, true) || filled(data_get($t, 'assignment.agent.ID'))) {
            return false;
        }
        $brand = $site === 'dressafford' ? 'Dress\s*Afford' : 'Ellen\s*Bridals';
        $n = preg_quote($number, '/');
        if (! preg_match('/\A(?:Important: Order Summary Regarding Your Order '.$n.'|Order '.$n.' Received at '.$brand.'|Payment Notice at\s+'.$brand.')\z/i', $t['subject'] ?? '')) {
            return false;
        }
        $messages = [];
        foreach ($t['events'] ?? [] as $event) {
            if (! in_array($event['type'] ?? '', ['message', 'silo'], true)) {
                return false;
            }
            if ($event['type'] === 'message') {
                $messages[] = $event;
            }
        }

        return count($messages) === 1 && data_get($messages[0], 'author.type') === 'client'
            && data_get($messages[0], 'message.isPrivate') === false
            && (str_contains(strtolower($t['subject']), strtolower($number))
                || preg_match('/\b'.$n.'\b/i', data_get($messages[0], 'message.text', '')) === 1);
    }

    private function helpdesk(): PendingRequest
    {
        if (! config('services.helpdesk.account_id') || ! config('services.helpdesk.personal_access_token')) {
            throw new RuntimeException('HelpDesk credentials unavailable.');
        }

        return Http::baseUrl('https://api.helpdesk.com/v1/')->withBasicAuth((string) config('services.helpdesk.account_id'),
            (string) config('services.helpdesk.personal_access_token'))->acceptJson()->connectTimeout(8)->timeout(20);
    }
}
