<?php

namespace App\Services\Gmail;

use Closure;
use Illuminate\Support\Facades\Process;
use JsonException;
use RuntimeException;

class GwsClient
{
    private readonly ?Closure $progress;

    public function __construct(
        private readonly ?string $configDir = null,
        ?callable $progress = null,
        private readonly int $maxAttempts = 3,
        private readonly int $retryDelayMilliseconds = 2000,
    ) {
        $this->progress = $progress === null ? null : Closure::fromCallable($progress);
    }

    /** @return list<string> */
    public function listThreadIds(string $query, int $pageLimit): array
    {
        $output = $this->run([
            'gmail', 'users', 'threads', 'list',
            '--params', json_encode([
                'userId' => 'me',
                'q' => $query,
                'maxResults' => 100,
            ], JSON_THROW_ON_ERROR),
            '--page-all',
            '--page-limit', (string) $pageLimit,
        ]);

        $ids = [];
        foreach ($this->decodePages($output) as $page) {
            foreach ($page['threads'] ?? [] as $thread) {
                if (isset($thread['id'])) {
                    $ids[(string) $thread['id']] = true;
                }
            }
        }

        return array_keys($ids);
    }

    /** @return list<array<string, mixed>> */
    private function decodePages(string $output): array
    {
        $output = trim($output);
        if ($output === '') {
            return [];
        }

        try {
            $page = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

            return is_array($page) ? [$page] : [];
        } catch (JsonException) {
            // Multiple pages are emitted as newline-delimited JSON by gws.
        }

        $pages = [];
        foreach (preg_split('/\r\n|\n|\r/', $output) ?: [] as $line) {
            if ($line === '') {
                continue;
            }

            $page = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($page)) {
                throw new RuntimeException('gws returned an invalid Gmail page.');
            }
            $pages[] = $page;
        }

        return $pages;
    }

    /** @return array<string, mixed> */
    public function getThread(string $threadId): array
    {
        return json_decode($this->run([
            'gmail', 'users', 'threads', 'get',
            '--params', json_encode([
                'userId' => 'me',
                'id' => $threadId,
                'format' => 'full',
            ], JSON_THROW_ON_ERROR),
        ]), true, 512, JSON_THROW_ON_ERROR);
    }

    public function profile(): array
    {
        return $this->gmailRequest('getProfile', ['userId' => 'me']);
    }

    /** @return list<string> */
    public function listSpamMessageIds(?int $days = null, int $pageLimit = 100): array
    {
        $ids = [];
        $token = null;
        for ($page = 0; $page < $pageLimit; $page++) {
            $result = $this->gmailRequest('messages', [
                'userId' => 'me',
                'q' => 'in:spam'.($days === null ? '' : " newer_than:{$days}d"),
                'includeSpamTrash' => true,
                'maxResults' => 100,
                ...($token === null ? [] : ['pageToken' => $token]),
            ], 'list');
            foreach ($result['messages'] ?? [] as $message) {
                $ids[(string) $message['id']] = true;
            }
            $token = $result['nextPageToken'] ?? null;
            if (! $token) {
                return array_keys($ids);
            }
        }

        throw new RuntimeException('Spam listing exceeded page limit; scan is incomplete. Increase --page-limit.');
    }

    public function getMessage(string $messageId): array
    {
        return $this->gmailRequest('messages', ['userId' => 'me', 'id' => $messageId, 'format' => 'full'], 'get');
    }

    /** Complete all-folder message search; partial results cannot prove no reply. */
    public function listMessageIds(string $query, int $pageLimit = 100): array
    {
        $ids = [];
        $token = null;
        for ($page = 0; $page < max(1, $pageLimit); $page++) {
            $result = $this->gmailRequest('messages', ['userId' => 'me', 'q' => $query,
                'includeSpamTrash' => true, 'maxResults' => 100,
                ...($token ? ['pageToken' => $token] : [])], 'list');
            foreach ($result['messages'] ?? [] as $message) {
                $ids[(string) $message['id']] = true;
            }
            $token = $result['nextPageToken'] ?? null;
            if (! $token) {
                return array_keys($ids);
            }
        }
        throw new RuntimeException('Gmail search is incomplete; page limit reached.');
    }

    public function getRawMessage(string $messageId): array
    {
        return $this->gmailRequest('messages', ['userId' => 'me', 'id' => $messageId, 'format' => 'raw'], 'get');
    }

    /** Find recent forward candidates; the caller matches hidden source headers before confirming. */
    public function findSentForwardIds(string $recipient, int $sentAfter): array
    {
        $ids = [];
        $token = null;
        for ($page = 0; $page < 10; $page++) {
            $result = $this->gmailRequest('messages', ['userId' => 'me',
                'q' => 'in:sent to:'.$recipient.' after:'.$sentAfter.' {subject:"foward from spam:" subject:"转发spam"}',
                'maxResults' => 100, ...($token ? ['pageToken' => $token] : [])], 'list');
            array_push($ids, ...array_column($result['messages'] ?? [], 'id'));
            $token = $result['nextPageToken'] ?? null;
            if (! $token) {
                return array_values(array_unique($ids));
            }
        }

        throw new RuntimeException('Forward reconciliation exceeded page limit; no resend allowed.');
    }

    public function sendMimeFile(string $path): array
    {
        // Sending is not idempotent. Never use the generic transient-error retries here.
        return json_decode($this->run([
            'gmail', 'users', 'messages', 'send',
            '--params', json_encode(['userId' => 'me'], JSON_THROW_ON_ERROR),
            '--json', '{}', '--upload', $path, '--upload-content-type', 'message/rfc822',
        ], attempts: 1), true, 512, JSON_THROW_ON_ERROR);
    }

    public function restoreSpamMessage(string $messageId): array
    {
        return json_decode($this->run([
            'gmail', 'users', 'messages', 'modify',
            '--params', json_encode(['userId' => 'me', 'id' => $messageId], JSON_THROW_ON_ERROR),
            '--json', json_encode(['removeLabelIds' => ['SPAM'], 'addLabelIds' => ['INBOX']], JSON_THROW_ON_ERROR),
        ]), true, 512, JSON_THROW_ON_ERROR);
    }

    private function gmailRequest(string $resource, array $params, ?string $method = null): array
    {
        return json_decode($this->run([
            'gmail', 'users', $resource, ...($method === null ? [] : [$method]),
            '--params', json_encode($params, JSON_THROW_ON_ERROR),
        ]), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @param list<string> $arguments */
    private function run(array $arguments, ?int $attempts = null): string
    {
        $attempts ??= $this->maxAttempts;
        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $process = Process::timeout(120);
            if ($this->configDir !== null && $this->configDir !== '') {
                $credentials = rtrim($this->configDir, '/').'/credentials.json';
                $process = $process->env([
                    'GOOGLE_WORKSPACE_CLI_CONFIG_DIR' => $this->configDir,
                    'GOOGLE_WORKSPACE_CLI_CREDENTIALS_FILE' => is_file($credentials) ? $credentials : false,
                    'GOOGLE_WORKSPACE_CLI_TOKEN' => false,
                    'GOOGLE_WORKSPACE_CLI_KEYRING_BACKEND' => 'file',
                ]);
            }

            $result = $process->run(array_merge([
                (string) config('services.gmail.gws_binary', 'gws'),
            ], $arguments));

            if ($result->successful()) {
                return $result->output();
            }

            if ($attempt < $attempts && ! in_array($result->exitCode(), [2, 3], true)) {
                $delay = $this->retryDelayMilliseconds * $attempt;
                $this->progress?->__invoke("Gmail 请求失败，{$delay} 毫秒后进行第 ".($attempt + 1).' 次尝试');
                usleep($delay * 1000);

                continue;
            }

            throw new RuntimeException($this->failureMessage(
                $result->output(),
                $result->errorOutput(),
                $result->exitCode(),
            ));
        }

        throw new RuntimeException('gws request failed.');
    }

    private function failureMessage(string $output, string $errorOutput, int $exitCode): string
    {
        try {
            $decoded = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
            $apiMessage = $decoded['error']['message'] ?? null;
        } catch (JsonException) {
            $apiMessage = null;
        }

        return trim(implode("\n", array_filter([
            trim($errorOutput),
            is_string($apiMessage) ? trim($apiMessage) : null,
        ]))) ?: "gws exited with code {$exitCode}";
    }
}
