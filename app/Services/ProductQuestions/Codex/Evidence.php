<?php

namespace App\Services\ProductQuestions\Codex;

use App\Models\CommerceProduct;
use App\Models\ProductQuestion;
use App\Services\Knowledge\KnowledgeResolver;
use App\Services\TradeManager\ProductClient;
use App\Services\TradeManager\ProductQuestionClient;
use App\Services\TradeManager\ProductQuestionSyncService;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class Evidence
{
    public const VERSION = 'qa-codex-simple-v2';

    public function __construct(private readonly KnowledgeResolver $knowledge) {}

    public function assertScope(ProductQuestion $question, bool $replay = false): void
    {
        $question->loadMissing('site');
        if (! $question->site->enabled || ! in_array($question->site->site_key, config('qa_codex.sites'), true)
            || $question->name === '__CSI_N8N_REPLAY__' || ! $question->remote_present
            || (! $replay && ((int) $question->status !== 1 || $question->reply_status !== 'unanswered'))
            || $question->remote_created_at === null
            || $question->remote_created_at->lt(config('qa_codex.new_questions_since'))) {
            throw new RuntimeException('Question is outside the authorized new-question scope.');
        }
    }

    public function snapshot(ProductQuestion $question, bool $refresh = false, bool $replay = false): array
    {
        $this->assertScope($question, $replay);
        if ($refresh) {
            $remote = app(ProductQuestionClient::class)->question($question->site, (int) $question->external_id);
            if ((int) ($remote['id'] ?? 0) !== (int) $question->external_id) {
                throw new RuntimeException('Remote question identity mismatch.');
            }
            if (! $replay) {
                app(ProductQuestionSyncService::class)->storeQuestion($question->site, $remote);
                $question->refresh();
                $this->assertScope($question);
            } elseif ((string) ($remote['sn'] ?? '') !== $question->sn || ($remote['question'] ?? '') !== $question->question) {
                throw new RuntimeException('Replay question changed since synchronization.');
            }
            $product = app(ProductClient::class)->product($question->site, $question->sn);
            try {
                $options = app(ProductClient::class)->options($question->site, $question->sn);
            } catch (\Throwable) {
                // An unrelated option lookup must not erase an otherwise answerable question.
                $options = ['_retrieval_error' => 'Current product options could not be retrieved. Do not invent option availability.'];
            }
            if ((string) data_get($product, 'product.sn') !== (string) $question->sn) {
                throw new RuntimeException('Remote product identity mismatch.');
            }
            // Keep the normal product page current as well; never mutate upstream products.
            if (! $replay) {
                CommerceProduct::updateOrCreate(['commerce_site_id' => $question->commerce_site_id, 'sn' => $question->sn], [
                    'name' => data_get($product, 'product.name'), 'product_url' => data_get($product, 'product.product_url'),
                    'product' => $product['product'], 'product_detail' => $product['product_detail'] ?? [],
                    'images' => $product['images'] ?? [], 'options' => $options, 'sync_status' => 'completed',
                    'payload_hash' => Store::hash([$product, $options]), 'synced_at' => now(),
                ]);
            }
        } else {
            $p = CommerceProduct::where('commerce_site_id', $question->commerce_site_id)->where('sn', $question->sn)->first();
            $product = $p ? ['product' => $p->product, 'product_detail' => $p->product_detail, 'images' => $p->images] : [];
            $options = $p?->options ?? [];
        }
        $policies = $this->knowledge->available('product_question', $question->site->site_key)
            ->map(fn ($p) => $p->only(['id', 'key', 'title', 'version', 'site_key', 'site_keys', 'applicability',
                'required_facts', 'policy_rules', 'prohibited_claims', 'escalation_rules', 'reply_strategy']))->values()->all();

        return [
            'question_key' => $question->site->site_key.':'.$question->external_id,
            'question' => $question->only(['external_id', 'sn', 'question', 'reply_status', 'status', 'remote_present']),
            'operator_guidance' => $question->draftGuidance(),
            'site' => $question->site->only(['id', 'site_key', 'brand_name', 'public_base_url', 'customer_service_email',
                'operates_online_only', 'try_on_policy', 'live_chat_enabled', 'public_phone']),
            'product' => $product, 'options' => $options, 'policies' => $policies,
            'workflow_version' => self::VERSION, 'runtime_hash' => $this->runtimeHash(),
        ];
    }

    public function fingerprint(array $snapshot): string
    {
        // Local synchronization and upstream bookkeeping timestamps do not change business meaning.
        $clean = function (mixed $v) use (&$clean): mixed {
            if (! is_array($v)) {
                return $v;
            }
            foreach (['created_at', 'updated_at', 'synced_at', 'fetched_at'] as $key) {
                unset($v[$key]);
            }

            return array_map($clean, $v);
        };

        return Store::hash($clean($snapshot));
    }

    public function runtimeHash(): string
    {
        $paths = [...glob(__DIR__.'/*.php'), ...glob(resource_path('agents/qa-codex/*.md')),
            base_path('ops/qa-codex/mcp.php'), base_path('ops/qa-codex/runtime-profile.py')];
        $hashes = [];
        foreach ($paths as $path) {
            $hashes[basename($path)] = hash_file('sha256', $path);
        }

        $manifest = config('qa_codex.runtime_manifest');
        $runtime = is_string($manifest) && is_readable($manifest)
            ? json_decode(file_get_contents($manifest), true, 32, JSON_THROW_ON_ERROR) : ['profile' => 'unregistered'];

        return Store::hash(['code' => $hashes, 'model' => config('qa_codex.model'),
            'runtime' => $runtime, 'binary' => config('qa_codex.codex_binary')]);
    }

    public function publicProduct(array $input): array
    {
        $base = rtrim($input['site']['public_base_url'], '/');
        $url = data_get($input, 'product.product.product_url');
        if (! is_string($url) || parse_url($url, PHP_URL_SCHEME) !== 'https'
            || parse_url($url, PHP_URL_HOST) !== parse_url($base, PHP_URL_HOST)
            || ! str_contains((string) parse_url($url, PHP_URL_PATH), '-p'.$input['question']['sn'].'.html')) {
            throw new RuntimeException('Untrusted product page URL.');
        }
        $response = Http::withHeaders(['User-Agent' => 'CSI-QA-review/1.0'])->withoutRedirecting()->timeout(20)->get($url);
        $response->throw();
        $html = $response->body();
        if (strlen($html) > 8000000 || ! preg_match('/\$d\.product\s*=\s*/', $html, $match, PREG_OFFSET_CAPTURE)) {
            throw new RuntimeException('Public product data is unavailable.');
        }
        // The script contains assignments after the product object. Parse only the balanced
        // JSON object; do not evaluate JavaScript or assume it is adjacent to </script>.
        $start = $match[0][1] + strlen($match[0][0]);
        $depth = 0;
        $quoted = false;
        $escaped = false;
        $json = null;
        for ($i = $start, $n = strlen($html); $i < $n; $i++) {
            $char = $html[$i];
            if ($quoted) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($char === '\\') {
                    $escaped = true;
                } elseif ($char === '"') {
                    $quoted = false;
                }
            } elseif ($char === '"') {
                $quoted = true;
            } elseif ($char === '{') {
                $depth++;
            } elseif ($char === '}' && --$depth === 0) {
                $json = substr($html, $start, $i - $start + 1);
                break;
            }
        }
        if ($json === null) {
            throw new RuntimeException('Public product JSON is incomplete.');
        }
        $product = json_decode($json, true, 64, JSON_THROW_ON_ERROR)['detail'] ?? [];
        if ((string) ($product['sn'] ?? '') !== (string) $input['question']['sn']) {
            throw new RuntimeException('Public product identity mismatch.');
        }

        return array_intersect_key($product, array_flip(['sn', 'name', 'specifications', 'imgList', 'eta', 'etaContext',
            'colorList', 'processing', 'isInStock', 'fastDispatch', 'customizationServices']));
    }
}
