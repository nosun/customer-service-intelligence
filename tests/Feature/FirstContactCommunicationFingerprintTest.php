<?php

namespace Tests\Feature;

use App\Services\CustomerContacts\FirstContactCommunicationFingerprint as Fingerprint;
use Tests\TestCase;

class FirstContactCommunicationFingerprintTest extends TestCase
{
    private function ticket(): array
    {
        return ['ID' => 'ticket-1', 'requester' => ['email' => 'customer@example.invalid'], 'deliveryStatus' => 'sent',
            'updatedAt' => '2026-11-15T00:00:00Z', 'events' => [
                ['ID' => 0, 'type' => 'message', 'author' => ['type' => 'client', 'ID' => 'customer-1'],
                    'message' => ['text' => 'Keep both dresses', 'isPrivate' => false]],
                ['ID' => 1, 'type' => 'message', 'author' => ['type' => 'agent', 'ID' => 'alex'],
                    'message' => ['text' => 'Thank you', 'isPrivate' => false],
                    'deliveryStatus' => [['entityID' => 'customer@example.invalid', 'status' => 'sent', 'date' => '2026-11-15T00:00:00Z']]],
            ]];
    }

    public function test_opened_delivery_and_metadata_changes_are_the_same_communication(): void
    {
        $t = $this->ticket();
        $original = Fingerprint::make(['gmail-2', 'gmail-1'], [$t]);
        foreach (['queued', 'sent', 'delivered', 'opened'] as $status) {
            $changed = $t;
            $changed['deliveryStatus'] = $status;
            $changed['updatedAt'] = '2026-11-15T02:00:00Z';
            $changed['ratingRequestSent'] = true;
            $changed['events'][1]['deliveryStatus'][0] = ['status' => $status, 'date' => '2026-11-15T02:00:00Z'];
            $changed['events'] = array_reverse($changed['events']);
            $this->assertSame($original, Fingerprint::make(['gmail-1', 'gmail-2', 'gmail-1'], [$changed]));
        }
    }

    public function test_new_messages_edits_and_delivery_failures_remain_distinct(): void
    {
        $t = $this->ticket();
        $original = Fingerprint::make(['gmail-1'], [$t]);
        $newMessage = $t;
        $newMessage['events'][] = [...$t['events'][0], 'ID' => 2];
        $this->assertNotSame($original, Fingerprint::make(['gmail-1'], [$newMessage]));
        $edited = $t;
        $edited['events'][0]['message']['text'] = 'Keep only one';
        $this->assertNotSame($original, Fingerprint::make(['gmail-1'], [$edited]));
        $failed = $t;
        $failed['events'][1]['deliveryStatus'][0]['status'] = 'failed';
        $this->assertNotSame($original, Fingerprint::make(['gmail-1'], [$failed]));
        $this->assertNotSame($original, Fingerprint::make(['gmail-1', 'gmail-new'], [$t]));
    }
}
