<?php

namespace Tests\Feature;

use App\Services\ConsoleNew\ConsoleNewConnections;
use App\Services\CustomerContacts\ConsoleContactReader;
use App\Services\CustomerContacts\FirstContactEvidence;
use App\Services\Gmail\GwsClient;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class FirstContactPaymentNoticeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['first_contact' => require config_path('first_contact.php')]);
        config(['services.helpdesk.account_id' => 'fixture', 'services.helpdesk.personal_access_token' => 'fixture',
            'gmail.accounts.dressafford.email' => 'support@example.invalid']);
        Http::preventStrayRequests();
    }

    private function facts(): array
    {
        return ['snapshot' => ['identity' => ['site_key' => 'dressafford', 'order_number' => 'dad20990101-1']],
            'order' => ['order_no' => 'dad20990101-1', 'customer' => ['email' => 'buyer@example.invalid'],
                'status' => ['payment_status' => 1], 'payment_channel' => 'paypal', 'payment_method' => 'paypal-rest',
                'transaction_id' => '1234567890ABCDEFG', 'amounts' => ['pay_amount' => 190.96]]];
    }

    private function ticket(): array
    {
        $source = ['type' => 'email', 'from' => 'service@intl.paypal.com'];

        return ['ID' => 'fixture-receipt', 'createdByType' => 'system', 'subject' => '已收到付款通知',
            'source' => $source, 'requester' => ['email' => 'buyer@example.invalid'], 'assignment' => ['agent' => null],
            'events' => [['ID' => 0, 'type' => 'message', 'source' => $source,
                'author' => ['type' => 'client', 'email' => 'buyer@example.invalid'],
                'message' => ['isPrivate' => false, 'text' => "您已收到来自Jamie（buyer@example.invalid）的$190.96 USD元付款\n交易号\n1234567890ABCDEFG [https://example.invalid/transaction]\n给商家的说明\n买家没有输入任何说明。\n收款人：DRESSAFFORD+PAY@GMAIL.COM\n请勿回复本电子邮件。"]],
                ['ID' => 1, 'type' => 'silo', 'source' => $source]]];
    }

    public function test_only_original_receipt_with_matching_paid_order_is_system_mail(): void
    {
        $evidence = app(FirstContactEvidence::class);
        $facts = $this->facts();
        $ticket = $this->ticket();
        $this->assertTrue($evidence->systemCopy($ticket, 'dressafford', 'dad20990101-1', $facts));
        $this->assertFalse($evidence->systemCopy($ticket, 'dressafford', 'dad20990101-1'));
        $this->assertFalse($evidence->systemCopy($ticket, 'ellenbridals', 'dad20990101-1', $facts));
        $this->assertFalse($evidence->systemCopy($ticket, 'dressafford', 'dad20990101-2', $facts));
        foreach (['order.transaction_id' => '1234567890HIJKLMN', 'order.amounts.pay_amount' => 200,
            'order.payment_channel' => 'card', 'order.status.payment_status' => 0,
            'order.customer.email' => 'other@example.invalid'] as $path => $value) {
            $changed = $facts;
            data_set($changed, $path, $value);
            $this->assertFalse($evidence->systemCopy($ticket, 'dressafford', 'dad20990101-1', $changed), $path);
        }
        foreach (['source.from' => 'buyer@example.invalid', 'events.0.source.from' => 'buyer@example.invalid',
            'source.type' => 'api', 'createdByType' => 'agent', 'assignment.agent.ID' => 'colleague',
            'events.0.message.isPrivate' => true, 'events.0.author.type' => 'agent',
            'requester.email' => 'other@example.invalid', 'subject' => 'Re: 已收到付款通知'] as $path => $value) {
            $changed = $ticket;
            data_set($changed, $path, $value);
            $this->assertFalse($evidence->systemCopy($changed, 'dressafford', 'dad20990101-1', $facts), $path);
        }
        foreach (['买家没有输入任何说明。' => 'Please deliver before my event.',
            'DRESSAFFORD+PAY@GMAIL.COM' => 'OTHER@EXAMPLE.INVALID', 'USD' => 'EUR'] as $from => $to) {
            $changed = $ticket;
            $changed['events'][0]['message']['text'] = str_replace($from, $to, $changed['events'][0]['message']['text']);
            $this->assertFalse($evidence->systemCopy($changed, 'dressafford', 'dad20990101-1', $facts), $from);
        }
    }

    public function test_customer_search_containing_only_verified_receipt_does_not_block_first_letter(): void
    {
        $result = $this->communication($this->ticket());
        $this->assertTrue($result['complete']);
        $this->assertTrue($result['clear']);
        $this->assertSame([], $result['helpdesk_attention_ids']);
        $this->assertCount(1, $result['helpdesk_tickets']);
        Http::assertSentCount(9); // All eight searches plus a full, current ticket read.
    }

    public function test_new_customer_reply_or_colleague_activity_on_receipt_still_blocks_first_letter(): void
    {
        foreach (['message', 'assignment'] as $type) {
            $ticket = $this->ticket();
            $ticket['events'][] = ['ID' => 2, 'type' => $type, 'author' => ['type' => 'client'],
                'message' => ['isPrivate' => false, 'text' => 'Please cancel my order.']];
            $result = $this->communication($ticket);
            $this->assertFalse($result['clear']);
            $this->assertSame(['fixture-receipt'], $result['helpdesk_attention_ids']);
        }
    }

    public function test_gmail_communication_still_blocks_even_when_helpdesk_receipt_is_verified(): void
    {
        $result = $this->communication($this->ticket(), ['customer-reply']);
        $this->assertFalse($result['clear']);
        $this->assertSame(['customer-reply'], $result['gmail_ids']);
    }

    private function communication(array $ticket, array $gmailIds = []): array
    {
        Http::fake(function ($request) use ($ticket) {
            if ($request->url() === 'https://api.helpdesk.com/v1/tickets/fixture-receipt') {
                return Http::response($ticket);
            }
            $this->assertStringStartsWith('https://api.helpdesk.com/v1/tickets?', $request->url());
            parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);
            $tickets = isset($query['requester']) && $query['silo'] === 'spam' ? [['ID' => $ticket['ID']]] : [];

            return Http::response($tickets, 200, ['X-Total-Results' => count($tickets)]);
        });
        $client = Mockery::mock(GwsClient::class);
        $client->shouldReceive('profile')->once()->andReturn(['emailAddress' => 'support@example.invalid']);
        $client->shouldReceive('listMessageIds')->once()->andReturn($gmailIds);
        $evidence = Mockery::mock(FirstContactEvidence::class, [Mockery::mock(ConsoleContactReader::class),
            Mockery::mock(ConsoleNewConnections::class)])->makePartial();
        $evidence->shouldReceive('gmail')->with('dressafford')->once()->andReturn($client);

        return $evidence->communication($this->facts());
    }
}
