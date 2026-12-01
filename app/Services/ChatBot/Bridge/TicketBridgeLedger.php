<?php

namespace App\Services\ChatBot\Bridge;

use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;
use PDO;
use Throwable;

/**
 * Isolated SQLite prototype. No routes, container binding, HTTP client or automatic migration.
 * The caller supplies an authenticated binding and a verified transport; neither is implemented here.
 */
final class TicketBridgeLedger
{
    public function __construct(private PDO $db, private TicketCollection $collector)
    {
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    /** Explicitly initializes only the supplied isolated SQLite database. */
    public function initialize(): void
    {
        $this->db->exec('CREATE TABLE IF NOT EXISTS bridge_requests (
            id TEXT PRIMARY KEY, binding_hash TEXT NOT NULL, state_json TEXT NOT NULL,
            remote_id TEXT, remote_created_at TEXT
        )');
        $this->db->exec('CREATE TABLE IF NOT EXISTS bridge_events (
            request_id TEXT NOT NULL, event_id TEXT NOT NULL, payload_hash TEXT NOT NULL,
            response_json TEXT NOT NULL, PRIMARY KEY (request_id, event_id)
        )');
        $this->db->exec('CREATE TABLE IF NOT EXISTS bridge_operations (
            request_id TEXT NOT NULL, operation_key TEXT NOT NULL, kind TEXT NOT NULL,
            payload_hash TEXT NOT NULL, payload_json TEXT NOT NULL,
            target_id TEXT, status TEXT NOT NULL, result_json TEXT,
            PRIMARY KEY (request_id, operation_key)
        )');
    }

    public function start(array $binding, string $category, string $question): string
    {
        $id = bin2hex(random_bytes(16));
        $this->execute('INSERT INTO bridge_requests (id,binding_hash,state_json) VALUES (?,?,?)', [
            $id, $this->bindingHash($binding), $this->encode($this->collector->start($category, $question)),
        ]);

        return $id;
    }

    public function read(string $id, array $binding): array
    {
        $row = $this->request($id, $binding);

        return json_decode($row['state_json'], true, flags: JSON_THROW_ON_ERROR) + [
            'ticket_id' => $row['remote_id'], 'remote_created_at' => $row['remote_created_at'],
        ];
    }

    public function apply(string $id, array $binding, string $eventId, int $revision, array $command): array
    {
        $this->key($eventId);

        return $this->atomic(function () use ($id, $binding, $eventId, $revision, $command): array {
            $request = $this->request($id, $binding);
            $hash = hash('sha256', $this->encode([$revision, $command]));
            $event = $this->one('SELECT * FROM bridge_events WHERE request_id=? AND event_id=?', [$id, $eventId]);
            if ($event !== null) {
                if (! hash_equals($event['payload_hash'], $hash)) {
                    throw new LogicException('Event content changed under an existing ID.');
                }

                return json_decode($event['response_json'], true, flags: JSON_THROW_ON_ERROR);
            }
            $state = json_decode($request['state_json'], true, flags: JSON_THROW_ON_ERROR);
            if ($state['revision'] !== $revision) {
                throw new LogicException('Stale collection revision.');
            }
            $state = $this->collector->apply($state, $command);
            $json = $this->encode($state);
            $this->execute('UPDATE bridge_requests SET state_json=? WHERE id=?', [$json, $id]);
            $this->execute('INSERT INTO bridge_events VALUES (?,?,?,?)', [$id, $eventId, $hash, $json]);

            return $state;
        });
    }

    /**
     * Calls a supplied transport at most once per claimed operation.
     * A crash after the claim stays dispatching. It must never be automatically reclaimed.
     * $send must return {verified:true,ticket_id:string,created_at:string} AFTER remote verification.
     */
    public function dispatch(string $id, array $binding, string $key, callable $send): array
    {
        $this->key($key);
        $claim = $this->atomic(function () use ($id, $binding, $key): array {
            $request = $this->request($id, $binding);
            $state = json_decode($request['state_json'], true, flags: JSON_THROW_ON_ERROR);
            // Persisted collection is the only payload source. Adapters cannot substitute stale fields.
            $payload = array_intersect_key($state, array_flip([
                'category', 'original_question', 'fields', 'details', 'unavailable',
            ]));
            $op = $this->one('SELECT * FROM bridge_operations WHERE request_id=? AND operation_key=?', [$id, $key]);
            $kind = $op['kind'] ?? ($request['remote_id'] === null ? 'create' : 'update');
            $hash = hash('sha256', $this->encode([$kind, $payload]));
            if ($op !== null) {
                if (! hash_equals($op['payload_hash'], $hash)) {
                    throw new LogicException('Operation payload changed under an existing key.');
                }

                $saved = $op['result_json'] === null ? [] : json_decode($op['result_json'], true, flags: JSON_THROW_ON_ERROR);

                return ['claimed' => false] + $saved + ['status' => $op['status'], 'ticket_id' => $request['remote_id']];
            }
            $pending = $this->one("SELECT operation_key FROM bridge_operations WHERE request_id=? AND status IN ('dispatching','unknown') LIMIT 1", [$id]);
            if ($pending !== null) {
                throw new LogicException('Resolve the outstanding operation before another write.');
            }
            if ($state['state'] !== 'ready_to_submit') {
                throw new LogicException('Collection has not been submitted.');
            }
            $this->execute('INSERT INTO bridge_operations VALUES (?,?,?,?,?,?,?,NULL)', [
                $id, $key, $kind, $hash, $this->encode($payload), $request['remote_id'], 'dispatching',
            ]);
            $state['state'] = 'dispatching';
            $state['revision']++;
            $this->execute('UPDATE bridge_requests SET state_json=? WHERE id=?', [$this->encode($state), $id]);

            return ['claimed' => true, 'kind' => $kind, 'payload' => $payload, 'target_id' => $request['remote_id']];
        });
        if (! $claim['claimed']) {
            return $claim;
        }

        try {
            // Callback is deliberately outside the DB transaction. Never automatically retry it.
            $receipt = $send($claim['kind'], $claim['payload'], $claim['target_id']);
            if (($receipt['verified'] ?? false) !== true
                || ! is_string($receipt['ticket_id'] ?? null) || $receipt['ticket_id'] === ''
                || ! is_string($receipt['created_at'] ?? null) || $receipt['created_at'] === ''
                || ! preg_match('/^\d{4}-\d{2}-\d{2}T/', $receipt['created_at'])
                || ($claim['target_id'] !== null && $claim['target_id'] !== $receipt['ticket_id'])) {
                throw new LogicException('Remote receipt is missing verified identity or creation time.');
            }
            $createdAt = new DateTimeImmutable($receipt['created_at']);
        } catch (Throwable) {
            // Do not persist exception text, which may contain credentials or customer payloads.
            return $this->finish($id, $binding, $key, null, null);
        }

        return $this->finish($id, $binding, $key, $receipt['ticket_id'], $createdAt->format(DATE_ATOM));
    }

    private function finish(string $id, array $binding, string $key, ?string $ticketId, ?string $createdAt): array
    {
        return $this->atomic(function () use ($id, $binding, $key, $ticketId, $createdAt): array {
            $row = $this->request($id, $binding);
            $status = $ticketId === null ? 'unknown' : 'submitted';
            $state = json_decode($row['state_json'], true, flags: JSON_THROW_ON_ERROR);
            $state['state'] = $status;
            $state['revision']++;
            $result = ['status' => $status, 'ticket_id' => $ticketId];
            if ($ticketId !== null) {
                $remoteCreated = $row['remote_created_at'] ?? $createdAt;
                $result['reply_due_at'] = (new DateTimeImmutable($remoteCreated))->modify('+24 hours')->format(DATE_ATOM);
                $this->execute('UPDATE bridge_requests SET remote_id=?,remote_created_at=? WHERE id=?', [$ticketId, $remoteCreated, $id]);
            }
            $this->execute('UPDATE bridge_requests SET state_json=? WHERE id=?', [$this->encode($state), $id]);
            $this->execute('UPDATE bridge_operations SET status=?,result_json=? WHERE request_id=? AND operation_key=?', [$status, $this->encode($result), $id, $key]);

            return $result;
        });
    }

    private function request(string $id, array $binding): array
    {
        $row = $this->one('SELECT * FROM bridge_requests WHERE id=?', [$id]);
        if ($row === null || ! hash_equals($row['binding_hash'], $this->bindingHash($binding))) {
            throw new LogicException('Request is not accessible under this binding.');
        }

        return $row;
    }

    private function bindingHash(array $binding): string
    {
        $clean = [];
        foreach (['account', 'site', 'story', 'chat', 'user'] as $key) {
            if (! is_string($binding[$key] ?? null) || trim($binding[$key]) === '') {
                throw new InvalidArgumentException('Incomplete verified binding.');
            }
            $clean[$key] = $binding[$key];
        }

        return hash('sha256', $this->encode($clean));
    }

    private function key(string $key): void
    {
        if ($key === '' || strlen($key) > 200) {
            throw new InvalidArgumentException('Invalid event/operation key.');
        }
    }

    private function encode(mixed $value): string
    {
        $canonical = function (mixed $item) use (&$canonical): mixed {
            if (is_array($item)) {
                if (! array_is_list($item)) {
                    ksort($item);
                }

                return array_map($canonical, $item);
            }

            return $item;
        };

        return json_encode($canonical($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    private function one(string $sql, array $params): ?array
    {
        $row = $this->execute($sql, $params)->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    private function execute(string $sql, array $params): \PDOStatement
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($params);

        return $statement;
    }

    private function atomic(callable $action): mixed
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $result = $action();
            $this->db->exec('COMMIT');

            return $result;
        } catch (Throwable $exception) {
            $this->db->exec('ROLLBACK');
            throw $exception;
        }
    }
}
