<?php

namespace Tests\Unit;

use App\Services\ChatBot\Bridge\TicketBridgeLedger;
use App\Services\ChatBot\Bridge\TicketCollection;
use InvalidArgumentException;
use LogicException;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ChatBotTicketBridgeTest extends TestCase
{
    private PDO $db;

    private TicketBridgeLedger $ledger;

    private array $binding = ['account' => 'test-account', 'site' => 'dressafford.com', 'story' => 'test-story', 'chat' => 'test-chat', 'user' => 'test-user'];

    protected function setUp(): void
    {
        // No Laravel boot, credentials, real DB, HTTP or mail transports are loaded.
        $this->db = new PDO('sqlite::memory:');
        $this->ledger = new TicketBridgeLedger($this->db, new TicketCollection);
        $this->ledger->initialize();
    }

    private function event(string $id, array $command, ?string $eventId = null): array
    {
        $state = $this->ledger->read($id, $this->binding);

        return $this->ledger->apply($id, $this->binding, $eventId ?? bin2hex(random_bytes(8)), $state['revision'], $command);
    }

    private function ready(string $category = 'order'): string
    {
        $id = $this->ledger->start($this->binding, $category, 'Synthetic original question; no customer data.');
        if ($category === 'order') {
            $this->event($id, ['type' => 'provide', 'field' => 'order_number', 'value' => 'SYNTHETIC-ORDER']);
        } elseif ($category === 'product') {
            $this->event($id, ['type' => 'provide', 'field' => 'product_reference', 'value' => 'SYNTHETIC-ITEM']);
        }
        $this->event($id, ['type' => 'provide', 'field' => 'email', 'value' => 'initial@example.com']);
        $this->event($id, ['type' => 'provide', 'field' => 'name', 'value' => 'SYNTHETIC TEST']);
        $this->event($id, ['type' => 'submit']);

        return $id;
    }

    private function receipt(string $ticketId = 'synthetic-ticket'): array
    {
        return ['verified' => true, 'ticket_id' => $ticketId, 'created_at' => '2026-11-24T08:00:00+00:00'];
    }

    public function test_collection_preserves_original_and_correction_and_requires_summary_before_submit(): void
    {
        $id = $this->ready();
        $state = $this->event($id, ['type' => 'correct_email', 'value' => 'synthetic@example.com']);
        self::assertSame('awaiting_confirmation', $state['state']);
        self::assertSame('synthetic@example.com', $state['fields']['email']);
        self::assertSame([], $state['details']);
        self::assertStringContainsString('original question', $state['original_question']);
        self::assertNull($this->ledger->read($id, $this->binding)['ticket_id']);
    }

    public function test_product_does_not_request_order_number(): void
    {
        $id = $this->ledger->start($this->binding, 'product', 'Synthetic fabric and color questions.');
        self::assertSame('product_reference', $this->ledger->read($id, $this->binding)['next_field']);
        $this->event($id, ['type' => 'skip', 'field' => 'product_reference']);
        self::assertSame('email', $this->ledger->read($id, $this->binding)['next_field']);
    }

    public function test_missing_order_and_name_have_explicit_exit_but_email_cannot_be_skipped(): void
    {
        $id = $this->ledger->start($this->binding, 'order', 'Synthetic refund issue.');
        $this->event($id, ['type' => 'skip', 'field' => 'order_number']);
        $this->event($id, ['type' => 'provide', 'field' => 'email', 'value' => 'synthetic@example.com']);
        $state = $this->event($id, ['type' => 'skip', 'field' => 'name']);
        self::assertSame('awaiting_confirmation', $state['state']);
        self::assertSame(['order_number', 'name'], $state['unavailable']);
        $this->expectException(InvalidArgumentException::class);
        $this->event($id, ['type' => 'skip', 'field' => 'email']);
    }

    public function test_invalid_email_does_not_advance_revision_or_become_description(): void
    {
        $id = $this->ready();
        $before = $this->ledger->read($id, $this->binding);
        try {
            $this->event($id, ['type' => 'correct_email', 'value' => 'not-an-email']);
            self::fail('Invalid email should not be saved.');
        } catch (InvalidArgumentException) {
            self::assertSame($before, $this->ledger->read($id, $this->binding));
        }
    }

    public function test_cancel_is_a_state_action_and_no_ticket_is_created(): void
    {
        $id = $this->ready();
        $state = $this->event($id, ['type' => 'cancel']);
        self::assertSame('cancelled', $state['state']);
        $called = false;
        try {
            $this->ledger->dispatch($id, $this->binding, 'create', function () use (&$called) {
                $called = true;
            });
            self::fail('Cancelled request must not dispatch.');
        } catch (LogicException) {
            self::assertFalse($called);
        }
    }

    public function test_submit_requires_complete_review(): void
    {
        $id = $this->ledger->start($this->binding, 'order', 'Synthetic question.');
        $this->expectException(LogicException::class);
        $this->event($id, ['type' => 'submit']);
    }

    public function test_message_replay_returns_saved_response_without_consuming_next_field(): void
    {
        $id = $this->ledger->start($this->binding, 'order', 'Synthetic question.');
        $command = ['type' => 'provide', 'field' => 'order_number', 'value' => 'SYNTHETIC'];
        $first = $this->ledger->apply($id, $this->binding, 'msg-1', 0, $command);
        self::assertSame($first, $this->ledger->apply($id, $this->binding, 'msg-1', 0, $command));
        self::assertSame(1, $this->ledger->read($id, $this->binding)['revision']);
    }

    public function test_same_message_id_with_changed_content_is_rejected(): void
    {
        $id = $this->ledger->start($this->binding, 'general', 'Synthetic question.');
        $this->event($id, ['type' => 'add_detail', 'value' => 'one'], 'same');
        $this->expectException(LogicException::class);
        $this->ledger->apply($id, $this->binding, 'same', 0, ['type' => 'add_detail', 'value' => 'two']);
    }

    public function test_stale_concurrent_input_is_rejected(): void
    {
        $id = $this->ledger->start($this->binding, 'general', 'Synthetic question.');
        $this->event($id, ['type' => 'add_detail', 'value' => 'one']);
        $this->expectException(LogicException::class);
        $this->ledger->apply($id, $this->binding, 'another', 0, ['type' => 'add_detail', 'value' => 'two']);
    }

    public function test_binding_isolation_prevents_cross_user_access(): void
    {
        $id = $this->ready();
        $this->expectException(LogicException::class);
        $this->ledger->read($id, array_replace($this->binding, ['user' => 'someone-else']));
    }

    public function test_verified_create_dispatches_once_and_sets_due_time(): void
    {
        $id = $this->ready();
        $calls = 0;
        $send = function () use (&$calls) {
            $calls++;

            return $this->receipt();
        };
        $first = $this->ledger->dispatch($id, $this->binding, 'create-1', $send);
        $again = $this->ledger->dispatch($id, $this->binding, 'create-1', $send);
        self::assertSame(1, $calls);
        self::assertSame('submitted', $again['status']);
        self::assertSame('2026-11-25T08:00:00+00:00', $first['reply_due_at']);
        self::assertSame($first['reply_due_at'], $again['reply_due_at']);
        self::assertSame('synthetic-ticket', $this->ledger->read($id, $this->binding)['ticket_id']);
    }

    public function test_changed_operation_payload_is_a_conflict(): void
    {
        $id = $this->ready();
        $this->ledger->dispatch($id, $this->binding, 'create', fn () => $this->receipt());
        $this->event($id, ['type' => 'add_detail', 'value' => 'Changed content under the old operation key.']);
        $this->event($id, ['type' => 'submit']);
        $this->expectException(LogicException::class);
        $this->ledger->dispatch($id, $this->binding, 'create', fn () => $this->receipt());
    }

    public function test_timeout_is_unknown_and_neither_same_nor_new_key_retries(): void
    {
        $id = $this->ready();
        $calls = 0;
        $send = function () use (&$calls) {
            $calls++;
            throw new RuntimeException('secret-token must not be persisted');
        };
        self::assertSame('unknown', $this->ledger->dispatch($id, $this->binding, 'create', $send)['status']);
        self::assertSame('unknown', $this->ledger->dispatch($id, $this->binding, 'create', $send)['status']);
        try {
            $this->ledger->dispatch($id, $this->binding, 'new-key', $send);
            self::fail('New key must not bypass unknown status.');
        } catch (LogicException) {
            self::assertSame(1, $calls);
            self::assertNull($this->ledger->read($id, $this->binding)['ticket_id']);
            self::assertStringNotContainsString('secret-token', json_encode($this->db->query('SELECT * FROM bridge_operations')->fetchAll()));
        }
    }

    public function test_http_success_without_verified_identity_is_not_submission(): void
    {
        $id = $this->ready();
        $result = $this->ledger->dispatch($id, $this->binding, 'create', fn () => ['status' => 200]);
        self::assertSame('unknown', $result['status']);
        self::assertArrayNotHasKey('reply_due_at', $result);
    }

    public function test_follow_up_updates_stored_ticket_and_does_not_reset_original_due_time(): void
    {
        $id = $this->ready();
        $this->ledger->dispatch($id, $this->binding, 'create', fn () => $this->receipt());
        $this->event($id, ['type' => 'correct_email', 'value' => 'corrected@example.com']);
        $this->event($id, ['type' => 'add_detail', 'value' => 'Synthetic follow-up.']);
        $this->event($id, ['type' => 'submit']);
        $result = $this->ledger->dispatch($id, $this->binding, 'update-1', function ($kind, $payload, $target) {
            self::assertSame('update', $kind);
            self::assertSame('synthetic-ticket', $target);

            return array_replace($this->receipt(), ['created_at' => '2026-11-26T08:00:00+00:00']);
        });
        self::assertSame('synthetic-ticket', $result['ticket_id']);
        self::assertSame('2026-11-25T08:00:00+00:00', $result['reply_due_at']);
    }

    public function test_dispatch_claim_is_durable_and_reentrant_retry_does_not_send(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'chatbot-ledger-');
        try {
            $this->db = new PDO('sqlite:'.$path);
            $this->ledger = new TicketBridgeLedger($this->db, new TicketCollection);
            $this->ledger->initialize();
            $id = $this->ready();
            $result = $this->ledger->dispatch($id, $this->binding, 'create', function () use ($id, $path) {
                // A separate connection sees the committed claim while the first transport is running.
                $reopened = new TicketBridgeLedger(new PDO('sqlite:'.$path), new TicketCollection);
                $retry = $reopened->dispatch($id, $this->binding, 'create', fn () => self::fail('Duplicate transport'));
                self::assertSame('dispatching', $retry['status']);

                return $this->receipt();
            });
            self::assertSame('submitted', $result['status']);
        } finally {
            unlink($path);
        }
    }

    public function test_update_receipt_cannot_rebind_to_another_ticket(): void
    {
        $id = $this->ready();
        $this->ledger->dispatch($id, $this->binding, 'create', fn () => $this->receipt());
        $this->event($id, ['type' => 'add_detail', 'value' => 'Synthetic follow-up.']);
        $this->event($id, ['type' => 'submit']);
        $result = $this->ledger->dispatch($id, $this->binding, 'update', fn () => $this->receipt('other-ticket'));
        self::assertSame('unknown', $result['status']);
        self::assertSame('synthetic-ticket', $this->ledger->read($id, $this->binding)['ticket_id']);
    }

    public function test_cancel_while_waiting_for_email_is_persistent_and_does_not_become_a_field(): void
    {
        $id = $this->ledger->start($this->binding, 'order', 'Synthetic unanswered refund request.');
        $this->event($id, ['type' => 'provide', 'field' => 'order_number', 'value' => 'SYNTHETIC-ORDER']);
        self::assertSame('email', $this->ledger->read($id, $this->binding)['next_field']);
        $this->event($id, ['type' => 'cancel']);
        $reopened = new TicketBridgeLedger($this->db, new TicketCollection);
        $state = $reopened->read($id, $this->binding);
        self::assertSame('cancelled', $state['state']);
        self::assertArrayNotHasKey('email', $state['fields']);
        self::assertSame([], $state['details']);
        $this->expectException(LogicException::class);
        $reopened->apply($id, $this->binding, 'late-email', $state['revision'], [
            'type' => 'provide', 'field' => 'email', 'value' => 'late@example.com',
        ]);
    }

    public function test_corrected_collection_is_the_actual_persisted_transport_payload(): void
    {
        $id = $this->ready('product');
        $this->event($id, ['type' => 'correct_email', 'value' => 'corrected@example.com']);
        $this->event($id, ['type' => 'add_detail', 'value' => 'Synthetic second question about detachable sleeves.']);
        $this->event($id, ['type' => 'submit']);
        $received = null;
        $this->ledger->dispatch($id, $this->binding, 'product-create', function ($kind, $payload, $target) use (&$received) {
            $received = [$kind, $payload, $target];

            return $this->receipt();
        });
        [$kind, $payload, $target] = $received;
        self::assertSame('create', $kind);
        self::assertNull($target);
        self::assertSame('corrected@example.com', $payload['fields']['email']);
        self::assertSame('SYNTHETIC-ITEM', $payload['fields']['product_reference']);
        self::assertArrayNotHasKey('order_number', $payload['fields']);
        self::assertSame('Synthetic original question; no customer data.', $payload['original_question']);
        self::assertSame(['Synthetic second question about detachable sleeves.'], $payload['details']);
        $saved = json_decode($this->db->query('SELECT payload_json FROM bridge_operations')->fetchColumn(), true);
        self::assertEquals($payload, $saved);
    }

    public function test_remote_success_then_local_result_write_failure_keeps_claim_and_does_not_retry(): void
    {
        $id = $this->ready();
        $this->db->exec("CREATE TRIGGER fail_result BEFORE UPDATE ON bridge_operations
            WHEN NEW.status = 'submitted' BEGIN SELECT RAISE(ABORT, 'synthetic storage failure'); END");
        $calls = 0;
        $send = function () use (&$calls) {
            $calls++;

            return $this->receipt();
        };
        try {
            $this->ledger->dispatch($id, $this->binding, 'create', $send);
            self::fail('Injected local storage failure must propagate.');
        } catch (\PDOException) {
            $reopened = new TicketBridgeLedger($this->db, new TicketCollection);
            $state = $reopened->read($id, $this->binding);
            self::assertSame('dispatching', $state['state']);
            self::assertNull($state['ticket_id']);
            $retry = $reopened->dispatch($id, $this->binding, 'create', $send);
            self::assertSame('dispatching', $retry['status']);
            self::assertArrayNotHasKey('reply_due_at', $retry);
            self::assertSame(1, $calls);
        }
    }

    public function test_process_exit_after_fake_remote_acceptance_does_not_resend_after_restart(): void
    {
        if (! function_exists('pcntl_fork')) {
            self::markTestSkipped('Requires pcntl to exercise actual process death.');
        }
        $path = tempnam(sys_get_temp_dir(), 'chatbot-crash-db-');
        $accepted = tempnam(sys_get_temp_dir(), 'chatbot-fake-remote-');
        try {
            $this->db = new PDO('sqlite:'.$path);
            $this->ledger = new TicketBridgeLedger($this->db, new TicketCollection);
            $this->ledger->initialize();
            $id = $this->ready();
            $pid = pcntl_fork();
            if ($pid === -1) {
                self::fail('Could not start the synthetic crash process.');
            }
            if ($pid === 0) {
                $child = new TicketBridgeLedger(new PDO('sqlite:'.$path), new TicketCollection);
                $child->dispatch($id, $this->binding, 'create', function () use ($accepted) {
                    // Fake remote accepts the write, then this process exits before local finish().
                    file_put_contents($accepted, "SYNTHETIC ACCEPTED\n", FILE_APPEND);
                    exit(42);
                });
                exit(43);
            }
            pcntl_waitpid($pid, $status);
            self::assertTrue(pcntl_wifexited($status));
            self::assertSame(42, pcntl_wexitstatus($status));
            $reopened = new TicketBridgeLedger(new PDO('sqlite:'.$path), new TicketCollection);
            self::assertSame('dispatching', $reopened->read($id, $this->binding)['state']);
            $send = function () use ($accepted) {
                file_put_contents($accepted, "DUPLICATE\n", FILE_APPEND);

                return $this->receipt();
            };
            $retry = $reopened->dispatch($id, $this->binding, 'create', $send);
            self::assertSame('dispatching', $retry['status']);
            try {
                $reopened->dispatch($id, $this->binding, 'another-key', $send);
                self::fail('A new key must not bypass a crashed dispatch claim.');
            } catch (LogicException) {
                self::assertSame("SYNTHETIC ACCEPTED\n", file_get_contents($accepted));
            }
        } finally {
            unlink($path);
            unlink($accepted);
        }
    }
}
