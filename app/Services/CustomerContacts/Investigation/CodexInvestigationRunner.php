<?php

namespace App\Services\CustomerContacts\Investigation;

use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;

class CodexInvestigationRunner
{
    public function run(string $runId, string $phase, array $schema, string $prompt, int $attempt = 1): array
    {
        $store = app(InvestigationStore::class);
        $dir = $store->runDirectory($runId);
        $files = $store->runStore($runId);
        if (! in_array($phase, ['investigator', 'reviewer'], true) || ! in_array($attempt, [1, 2], true)) {
            throw new RuntimeException('Invalid investigation phase or attempt.');
        }
        $prefix = $phase.($attempt === 1 ? '' : '-revision');
        $files->write($prefix.'-schema', $schema);
        $cwd = sys_get_temp_dir().'/csi-contact-'.bin2hex(random_bytes(12));
        $command = [(string) config('contact_investigation.codex_binary'), 'exec', '--ignore-user-config', '--ignore-rules',
            '--ephemeral', '--skip-git-repo-check', '--sandbox', 'read-only', '--color', 'never', '--json',
            '--cd', $cwd, '--output-schema', $dir.'/'.$prefix.'-schema.json', '--output-last-message', $dir.'/'.$prefix.'-output.json'];
        foreach (['approval_policy' => 'never', 'web_search' => 'disabled', 'project_doc_max_bytes' => 0,
            'features.shell_tool' => false, 'features.view_image' => false, 'features.apps' => false,
            'features.hooks' => false, 'features.multi_agent' => false, 'features.multi_agent_v2' => false,
            'features.skill_search' => false, 'features.skip_host_skill_discovery' => true,
            'features.skill_mcp_dependency_install' => false] as $key => $value) {
            array_push($command, '-c', $key.'='.json_encode($value, JSON_THROW_ON_ERROR));
        }
        $tomlString = fn ($s) => json_encode($s, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $server = 'mcp_servers.csi_case={command='.$tomlString(PHP_BINARY).',args=['
            .$tomlString(base_path('ops/contact-followup/mcp.php')).','.$tomlString($runId).','.$tomlString($phase).'],required=true,env={CONTACT_INVESTIGATION_DIRECTORY='
            .$tomlString($store->directory()).'}}';
        array_push($command, '-c', $server);
        $profile = self::inferenceSettings();
        foreach ($profile as $key => $value) {
            array_push($command, '-c', $key.'='.$this->toml($value));
        }
        if (filled(config('contact_investigation.model'))) {
            array_push($command, '--model', (string) config('contact_investigation.model'));
        }
        $version = new Process([(string) config('contact_investigation.codex_binary'), '--version'], timeout: 10);
        $version->run();
        if (! $version->isSuccessful() || ! preg_match('/\Acodex-cli [a-zA-Z0-9. _-]+\s*\z/', $version->getOutput())) {
            throw new RuntimeException('Codex CLI version could not be verified.');
        }
        $provider = $profile['model_provider'] ?? 'openai';
        $files->write($prefix.'-runtime', ['cli_version' => trim($version->getOutput()),
            'model' => config('contact_investigation.model') ?: ($profile['model'] ?? 'cli-default'),
            'provider' => $provider, 'reasoning_effort' => $profile['model_reasoning_effort'] ?? null,
            'endpoint_hash' => hash('sha256', (string) data_get($profile, 'model_providers.'.$provider.'.base_url', 'default')),
            'profile_hash' => InvestigationEvidence::hash($profile), 'shell' => false, 'business_writes' => false]);
        $command[] = '-';
        // Preserve the existing account's auth location; never copy credentials into a run.
        // Remove unrelated inherited application secrets from the model process environment.
        $keep = ['PATH', 'HOME', 'USER', 'LOGNAME', 'LANG', 'LC_ALL', 'TMPDIR', 'CODEX_HOME', 'XDG_CONFIG_HOME',
            'XDG_CACHE_HOME', 'CODEX_API_KEY', 'OPENAI_API_KEY', 'OPENAI_BASE_URL', 'SSL_CERT_FILE', 'SSL_CERT_DIR'];
        foreach ($profile['model_providers'] ?? [] as $provider) {
            if (isset($provider['env_key'])) {
                $keep[] = $provider['env_key'];
            }
        }
        $env = [];
        // Symfony also imports $_ENV/$_SERVER, which Dotenv populates without putenv().
        // Filter all three sources so application credentials cannot slip through.
        $inheritedKeys = array_unique([...array_keys(getenv()), ...array_keys($_ENV), ...array_keys($_SERVER)]);
        foreach ($inheritedKeys as $key) {
            if (! in_array($key, $keep, true)) {
                $env[$key] = false;
            }
        }
        if (! mkdir($cwd, 0700)) {
            throw new RuntimeException('Cannot create isolated investigation workspace.');
        }
        $events = fopen($dir.'/'.$prefix.'-events.jsonl', 'x');
        $errors = fopen($dir.'/'.$prefix.'-stderr.log', 'x');
        if (! $events || ! $errors) {
            throw new RuntimeException('Cannot create private Codex logs.');
        }
        chmod($dir.'/'.$prefix.'-events.jsonl', 0600);
        chmod($dir.'/'.$prefix.'-stderr.log', 0600);
        $process = new Process($command, $cwd, $env, $prompt, (int) config('contact_investigation.timeout'));
        $bytes = 0;
        $buffer = '';
        try {
            $process->run(function ($type, $data) use ($events, $errors, &$bytes, &$buffer): void {
                $bytes += strlen($data);
                if ($bytes > config('contact_investigation.max_output_bytes')) {
                    throw new RuntimeException('Codex output limit exceeded.');
                }
                fwrite($type === Process::OUT ? $events : $errors, $data);
                if ($type !== Process::OUT) {
                    return;
                }
                $buffer .= $data;
                while (($n = strpos($buffer, "\n")) !== false) {
                    $event = json_decode(substr($buffer, 0, $n), true, 64, JSON_THROW_ON_ERROR);
                    $buffer = substr($buffer, $n + 1);
                    if (($event['type'] ?? '') === 'error' && preg_match('/\b429\b|Too Many Requests|rate.limit/i', (string) ($event['message'] ?? ''))) {
                        // This is a read-only investigation failure, not a business retry.
                        // Do not leave a worker waiting through the CLI's long reconnect loop.
                        throw new RuntimeException('Codex inference rate limited; investigation retained for a later retry.');
                    }
                    $item = $event['item'] ?? [];
                    if (in_array($item['type'] ?? '', ['command_execution', 'file_change', 'web_search', 'collab_tool_call'], true)
                        || (($item['type'] ?? '') === 'mcp_tool_call' && (($item['server'] ?? '') !== 'csi_case'
                            || ! in_array($item['tool'] ?? '', InvestigationTools::READS, true)))) {
                        throw new RuntimeException('Codex attempted a tool outside the investigation scope.');
                    }
                }
            });
            if (! $process->isSuccessful() || trim($buffer) !== '') {
                throw new RuntimeException('Codex investigation failed; inspect the private run logs.');
            }
            $path = $dir.'/'.$prefix.'-output.json';
            if (! is_file($path) || filesize($path) > 200000) {
                throw new RuntimeException('Codex did not return a bounded structured result.');
            }
            chmod($path, 0600);

            return json_decode(file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
        } finally {
            $process->stop(1);
            fclose($events);
            fclose($errors);
            File::deleteDirectory($cwd);
        }
    }

    public static function inferenceSettings(): array
    {
        if (! config('contact_investigation.inherit_codex_runtime')) {
            return [];
        }
        $readProfile = new Process(['python3', base_path('ops/contact-followup/runtime-profile.py')], base_path(), timeout: 10);
        $readProfile->run();
        if (! $readProfile->isSuccessful()) {
            throw new RuntimeException('Cannot load scoped Codex inference settings.');
        }
        $profile = json_decode($readProfile->getOutput(), true, 32, JSON_THROW_ON_ERROR);
        foreach ($profile as $key => $value) {
            if (! in_array($key, ['model', 'model_reasoning_effort', 'model_provider', 'model_providers'], true)) {
                throw new RuntimeException('Unsupported Codex runtime setting.');
            }
        }

        return $profile;
    }

    private function toml(mixed $value): string
    {
        if (is_array($value)) {
            if (array_is_list($value)) {
                return '['.implode(',', array_map($this->toml(...), $value)).']';
            }
            $entries = [];
            foreach ($value as $key => $v) {
                $entries[] = json_encode((string) $key, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).'='.$this->toml($v);
            }

            return '{'.implode(',', $entries).'}';
        }

        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
