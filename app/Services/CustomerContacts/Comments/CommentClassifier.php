<?php

namespace App\Services\CustomerContacts\Comments;

use App\Services\CustomerContacts\Investigation\CodexInvestigationRunner;
use App\Services\CustomerContacts\Investigation\InvestigationContract;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;

/** Two independent tool-free Codex processes receive the same bounded original evidence. */
class CommentClassifier
{
    public function __construct(private readonly CommentStore $store, private readonly CommentPolicy $policy) {}

    public function classify(array $input): array
    {
        $run = 'run-'.bin2hex(random_bytes(16));
        $this->store->write($run.'-input', $input);
        $plan = $this->invoke($run.'-classify', CommentPolicy::schema(),
            file_get_contents(resource_path('agents/order-comments/classify.md'))."\nFROZEN_EVIDENCE_JSON:\n".json_encode($input, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $this->policy->validate($plan, $input);
        $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['plan_hash', 'approved', 'issues'],
            'properties' => ['plan_hash' => ['type' => 'string'], 'approved' => ['type' => 'boolean'],
                'issues' => ['type' => 'array', 'items' => ['type' => 'string']]]];
        $review = $this->invoke($run.'-review', $schema, file_get_contents(resource_path('agents/order-comments/review.md'))
            ."\nPLAN_HASH: ".CommentPolicy::hash($plan)."\nORIGINAL_EVIDENCE_JSON:\n".json_encode($input, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
            ."\nPROPOSED_PLAN_JSON:\n".json_encode($plan, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        app(InvestigationContract::class)->shape($review, $schema);
        if (! $review['approved'] || $review['issues'] !== [] || $review['plan_hash'] !== CommentPolicy::hash($plan)) {
            throw new RuntimeException('Independent comment review rejected the plan.');
        }
        $this->store->write($run.'-reviewed', ['input_hash' => CommentPolicy::hash($input), 'plan' => $plan, 'review' => $review]);

        return ['run_id' => $run, 'input_hash' => CommentPolicy::hash($input), 'plan' => $plan, 'review' => $review];
    }

    private function invoke(string $key, array $schema, string $prompt): array
    {
        if (strlen($prompt) > 100000) {
            throw new RuntimeException('Comment evidence exceeds bounded context.');
        }
        $this->store->write($key.'-schema', $schema);
        $dir = $this->store->directory();
        $cwd = sys_get_temp_dir().'/csi-comment-'.bin2hex(random_bytes(12));
        if (! mkdir($cwd, 0700)) {
            throw new RuntimeException('Cannot create isolated comment workspace.');
        }
        $command = [config('order_comments.codex_binary'), 'exec', '--ignore-user-config', '--ignore-rules', '--ephemeral',
            '--skip-git-repo-check', '--sandbox', 'read-only', '--color', 'never', '--json', '--cd', $cwd,
            '--output-schema', $dir.'/'.$key.'-schema.json', '--output-last-message', $dir.'/'.$key.'-output.json'];
        foreach (['approval_policy' => 'never', 'web_search' => 'disabled', 'project_doc_max_bytes' => 0,
            'features.shell_tool' => false, 'features.view_image' => false, 'features.apps' => false, 'features.hooks' => false,
            'features.multi_agent' => false, 'features.multi_agent_v2' => false, 'features.skill_search' => false,
            'features.skip_host_skill_discovery' => true, 'features.skill_mcp_dependency_install' => false] as $k => $v) {
            array_push($command, '-c', $k.'='.json_encode($v));
        }
        $profile = CodexInvestigationRunner::inferenceSettings();
        foreach ($profile as $k => $v) {
            array_push($command, '-c', $k.'='.$this->toml($v));
        }
        $this->store->write($key.'-runtime', ['profile_hash' => CommentPolicy::hash($profile),
            'model' => $profile['model'] ?? 'cli-default', 'provider' => $profile['model_provider'] ?? 'openai', 'tools' => false]);
        $keep = ['PATH', 'HOME', 'USER', 'LOGNAME', 'LANG', 'LC_ALL', 'TMPDIR', 'CODEX_HOME', 'XDG_CONFIG_HOME',
            'XDG_CACHE_HOME', 'CODEX_API_KEY', 'OPENAI_API_KEY', 'OPENAI_BASE_URL', 'SSL_CERT_FILE', 'SSL_CERT_DIR'];
        foreach ($profile['model_providers'] ?? [] as $p) {
            if (isset($p['env_key'])) {
                $keep[] = $p['env_key'];
            }
        }
        $env = [];
        foreach (array_unique([...array_keys(getenv()), ...array_keys($_ENV), ...array_keys($_SERVER)]) as $k) {
            if (! in_array($k, $keep, true)) {
                $env[$k] = false;
            }
        }
        $env['CODEX_HOME'] = config('order_comments.codex_home');
        $command[] = '-';
        $events = fopen($dir.'/'.$key.'-events.jsonl', 'x');
        $errors = fopen($dir.'/'.$key.'-stderr.log', 'x');
        chmod($dir.'/'.$key.'-events.jsonl', 0600);
        chmod($dir.'/'.$key.'-stderr.log', 0600);
        $process = new Process($command, $cwd, $env, $prompt, (int) config('order_comments.timeout'));
        $bytes = 0;
        $buffer = '';
        try {
            $process->run(function ($type, $data) use ($events, $errors, &$bytes, &$buffer): void {
                $bytes += strlen($data);
                if ($bytes > 2000000) {
                    throw new RuntimeException('Comment model output exceeded limit.');
                }
                fwrite($type === Process::OUT ? $events : $errors, $data);
                if ($type !== Process::OUT) {
                    return;
                }
                $buffer .= $data;
                while (($n = strpos($buffer, "\n")) !== false) {
                    $event = json_decode(substr($buffer, 0, $n), true, 64, JSON_THROW_ON_ERROR);
                    $buffer = substr($buffer, $n + 1);
                    if (in_array(data_get($event, 'item.type'), ['command_execution', 'file_change', 'web_search', 'collab_tool_call', 'mcp_tool_call'], true)
                        || ($event['type'] ?? '') === 'error') {
                        throw new RuntimeException('Comment model failed or attempted an unavailable tool.');
                    }
                }
            });
            $out = $dir.'/'.$key.'-output.json';
            if (! $process->isSuccessful() || trim($buffer) !== '' || ! is_file($out) || filesize($out) > 100000) {
                throw new RuntimeException('Comment classification process failed; inspect private audit.');
            }
            chmod($out, 0600);

            return json_decode(file_get_contents($out), true, 64, JSON_THROW_ON_ERROR);
        } finally {
            $process->stop(1);
            fclose($events);
            fclose($errors);
            File::deleteDirectory($cwd);
        }
    }

    private function toml(mixed $v): string
    {
        if (! is_array($v)) {
            return json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }
        if (array_is_list($v)) {
            return '['.implode(',', array_map($this->toml(...), $v)).']';
        }
        $entries = [];
        foreach ($v as $k => $child) {
            $entries[] = json_encode((string) $k).'='.$this->toml($child);
        }

        return '{'.implode(',', $entries).'}';
    }
}
