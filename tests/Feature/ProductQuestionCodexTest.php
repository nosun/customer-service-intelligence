<?php

namespace Tests\Feature;

use App\Models\CommerceSite;
use App\Models\KnowledgeArticle;
use App\Models\ProductQuestion;
use App\Models\ProductQuestionAgentRun;
use App\Models\ProductQuestionDraft;
use App\Services\Knowledge\KnowledgeResolver;
use App\Services\ProductQuestions\Codex\Evidence;
use App\Services\ProductQuestions\Codex\Store;
use App\Services\ProductQuestions\Codex\Tools;
use App\Services\ProductQuestions\Codex\Workflow;
use App\Services\TradeManager\ProductQuestionSyncService;
use Encore\Admin\Auth\Database\Administrator;
use Encore\Admin\Auth\Database\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProductQuestionCodexTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    private CommerceSite $site;

    private array $remote;

    private ?string $publicHtml = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/csi-qa-test-'.bin2hex(random_bytes(8));
        config(['qa_codex' => require config_path('qa_codex.php')]);
        config(['qa_codex.engine' => 'codex', 'qa_codex.directory' => $this->dir,
            'qa_codex.codex_binary' => base_path('tests/fixtures/agents/qa-codex.py'),
            'qa_codex.model' => 'valid', 'qa_codex.inherit_codex_runtime' => false, 'qa_codex.timeout' => 15]);
        $this->site = CommerceSite::create(['name' => 'DressAfford', 'site_key' => 'dressafford',
            'brand_name' => 'Dress Afford', 'admin_api_url' => 'https://dad.test/api/admin',
            'public_base_url' => 'https://www.dressafford.com', 'customer_service_email' => 'support@dressafford-service.com',
            'api_token' => 'fixture-secret', 'enabled' => true]);
        $this->remote = ['id' => 963, 'sn' => '740344', 'name' => 'Customer', 'question' => 'Can this dress have three-quarter sleeves?',
            'answer' => null, 'reply_status' => 'unanswered', 'status' => 1, 'created_at' => '2026-11-20T12:00:00Z', 'updated_at' => '2026-11-20T12:00:00Z'];
        $policy = KnowledgeArticle::create(['key' => 'qa-test-supported-sleeves', 'title' => 'Supported ordinary sleeve alterations',
            'knowledge_type' => 'policy', 'status' => 'verified', 'site_key' => 'dressafford',
            'version' => 1, 'policy_rules' => ['Ordinary three-quarter sleeve changes are supported. Record in Order Notes.']]);
        app(KnowledgeResolver::class)->bind($policy, 'product_question', 'request_add_sleeves');
        Http::fake(function ($request) {
            $this->assertSame('GET', $request->method(), 'Trial must not perform any upstream write.');
            if ($this->publicHtml !== null && $request->url() === 'https://www.dressafford.com/dress-p740344.html') {
                return Http::response($this->publicHtml);
            }
            if (str_contains($request->url(), 'product-questions/963')) {
                return Http::response(['success' => true, 'data' => ['question' => $this->remote]]);
            }
            if (str_contains($request->url(), '/options')) {
                return Http::response(['success' => true, 'data' => ['colors' => ['Ivory'], 'sizes' => ['2']]]);
            }
            if (str_contains($request->url(), 'products/740344')) {
                return Http::response(['success' => true, 'data' => ['product' => ['sn' => '740344', 'name' => 'Wedding dress',
                    'customizable' => 1, 'product_url' => 'https://www.dressafford.com/dress-p740344.html'],
                    'product_detail' => ['attributes' => ['field_sleevelength' => 'Long Sleeve']], 'images' => []]]);
            }
            throw new \RuntimeException('Unexpected URL in isolated test.');
        });
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function question(): ProductQuestion
    {
        return app(ProductQuestionSyncService::class)->storeQuestion($this->site, $this->remote);
    }

    public function test_one_agent_saves_a_draft_without_n8n_reviewer_or_customer_actions(): void
    {
        $q = $this->question();
        $workflow = app(Workflow::class);
        $run = $workflow->process($workflow->enqueue($q));
        $this->assertSame('review_ready', $run->status);
        $draft = ProductQuestionDraft::findOrFail($run->product_question_draft_id);
        $this->assertSame('codex-cli', $draft->provider);
        $this->assertTrue($draft->requires_human_review);
        $this->assertNull($draft->confidence);
        $this->assertFalse(data_get($draft->usage, 'codex.auto_publish_candidate'));
        $this->assertSame('single_agent', data_get($draft->usage, 'codex.pipeline'));
        $this->assertFalse($run->review['independently_reviewed']);
        $this->assertArrayNotHasKey('verdict', $run->review);
        $this->assertSame('unanswered', $q->fresh()->reply_status);
        $this->assertCount(4, app(Store::class)->runStore($run->id)->read('investigator-evidence'));
        $this->assertCount(1, glob($this->dir.'/'.$run->id.'/*-runtime.json'));
        $this->assertFileDoesNotExist($this->dir.'/'.$run->id.'/reviewer-attempt-1-output.json');
        $this->assertSame(0600, fileperms($this->dir.'/'.$run->id.'/candidate.json') & 0777);
        $this->assertSame($run->id, $workflow->enqueue($q->fresh())->id);
        $this->assertDatabaseCount('product_question_agent_runs', 1);
        $this->assertDatabaseCount('product_question_draft_requests', 0);
    }

    public function test_business_confirmation_retains_a_full_draft_and_a_specific_operator_question(): void
    {
        config(['qa_codex.model' => 'needs_confirmation']);
        $workflow = app(Workflow::class);
        $run = $workflow->process($workflow->enqueue($this->question()));
        $this->assertSame('needs_confirmation', $run->status);
        $this->assertNotEmpty($run->confirmation_questions);
        $this->assertNotEmpty(ProductQuestionDraft::findOrFail($run->product_question_draft_id)->answer_en);
        $q = $run->question;
        $q->update(['draft_guidance' => '已确认，可以制作此组合。']);
        $next = $workflow->enqueue($q->fresh());
        $this->assertNotSame($run->id, $next->id);
        $this->assertSame('queued', $next->status);
    }

    public function test_an_unrelated_failed_read_does_not_discard_a_supported_answer(): void
    {
        config(['qa_codex.model' => 'optional_read_failure']);
        $workflow = app(Workflow::class);
        $run = $workflow->process($workflow->enqueue($this->question()));
        $this->assertSame('review_ready', $run->status);
        $this->assertEmpty($run->confirmation_questions);
        $draft = ProductQuestionDraft::findOrFail($run->product_question_draft_id);
        $this->assertSame('generated', $draft->status);
        $this->assertNotEmpty($draft->answer_en);
        $this->assertNotEmpty($draft->safety_flags);
        $this->assertFalse(collect(app(Store::class)->runStore($run->id)->read('investigator-evidence'))->last()['ok']);
        $this->assertFalse(data_get($draft->usage, 'codex.auto_publish_candidate'));
    }

    public function test_an_essential_access_failure_is_technical_and_never_asks_for_business_approval(): void
    {
        config(['qa_codex.model' => 'technical_failure']);
        $workflow = app(Workflow::class);
        $run = $workflow->process($workflow->enqueue($this->question()));
        $this->assertSame('failed', $run->status);
        $this->assertEmpty($run->confirmation_questions);
        $this->assertNotEmpty($run->candidate['technical_issues']);
        $this->assertSame('blocked', ProductQuestionDraft::findOrFail($run->product_question_draft_id)->status);
    }

    public function test_model_subprocess_does_not_inherit_unrelated_application_secrets(): void
    {
        putenv('CSI_QA_TEST_SECRET=private-fixture-value');
        $_ENV['CSI_QA_TEST_SECRET'] = 'private-fixture-value';
        $_SERVER['CSI_QA_TEST_SECRET'] = 'private-fixture-value';
        try {
            $workflow = app(Workflow::class);
            $run = $workflow->process($workflow->enqueue($this->question()));
            $this->assertSame('review_ready', $run->status);
        } finally {
            putenv('CSI_QA_TEST_SECRET');
            unset($_ENV['CSI_QA_TEST_SECRET'], $_SERVER['CSI_QA_TEST_SECRET']);
        }
    }

    public function test_fabricated_evidence_wrong_binding_internal_policy_and_forbidden_tools_fail_closed(): void
    {
        $q = $this->question();
        foreach (['fabricated', 'wrong_hash', 'internal_id', 'forbidden', 'rate_limited'] as $mode) {
            config(['qa_codex.model' => $mode]);
            $workflow = app(Workflow::class);
            $run = $workflow->process($workflow->enqueue($q->fresh(), true));
            $this->assertSame('failed', $run->status, $mode);
            $this->assertNull($run->product_question_draft_id, $mode);
        }
        $this->assertSame('unanswered', $q->fresh()->reply_status);
    }

    public function test_explicit_operator_confirmation_needs_no_policy_or_image_tour_or_second_session(): void
    {
        config(['qa_codex.model' => 'operator_confirmed']);
        $q = $this->question();
        $q->update(['draft_guidance' => '工厂已确认，可以做七分袖，下单备注需求。']);
        $workflow = app(Workflow::class);
        $run = $workflow->process($workflow->enqueue($q->fresh()));
        $this->assertSame('review_ready', $run->status);
        $this->assertSame(['read_case'], array_column(app(Store::class)->runStore($run->id)->read('investigator-evidence'), 'tool'));
        $this->assertCount(1, glob($this->dir.'/'.$run->id.'/*-runtime.json'));
        $this->assertEmpty($run->confirmation_questions);
    }

    public function test_replay_guidance_is_ephemeral_and_does_not_rewrite_a_published_answer_or_draft(): void
    {
        config(['qa_codex.model' => 'operator_confirmed']);
        $this->remote['reply_status'] = 'answered';
        $this->remote['answer'] = 'Already published reply';
        $q = $this->question();
        File::ensureDirectoryExists($this->dir);
        $path = $this->dir.'/guidance.txt';
        file_put_contents($path, '工厂确认可以制作七分袖，下单备注。');

        $this->artisan('product-questions:codex-replay', ['question' => 963, '--site' => 'dressafford', '--guidance-file' => $path])->assertSuccessful();
        $this->assertSame('Already published reply', $q->fresh()->answer);
        $this->assertNull($q->fresh()->draft_guidance);
        $this->assertDatabaseCount('product_question_agent_runs', 0);
        $this->assertDatabaseCount('product_question_drafts', 0);
        $this->assertCount(1, glob($this->dir.'/*/investigator-attempt-1-output.json'));
        $this->assertEmpty(glob($this->dir.'/*/reviewer-*.json'));
    }

    public function test_actual_input_changes_invalidate_results_but_sync_timestamps_do_not(): void
    {
        $q = $this->question();
        $evidence = app(Evidence::class);
        $before = $evidence->fingerprint($evidence->snapshot($q));
        $q->update(['synced_at' => now()->addDay(), 'updated_at' => now()->addDay()]);
        $this->assertSame($before, $evidence->fingerprint($evidence->snapshot($q->fresh())));
        $q->update(['question' => 'Can you add sleeves and remove the train?']);
        $this->assertNotSame($before, $evidence->fingerprint($evidence->snapshot($q->fresh())));
    }

    public function test_answered_question_and_changed_input_are_never_processed_as_current(): void
    {
        $q = $this->question();
        $workflow = app(Workflow::class);
        $run = $workflow->enqueue($q);
        $this->remote['reply_status'] = 'answered';
        $this->remote['answer'] = 'Human reply';
        $this->assertSame('superseded', $workflow->process($run)->status);
        $this->assertDatabaseCount('product_question_drafts', 0);
    }

    public function test_historical_foreign_site_and_replay_records_are_excluded(): void
    {
        $q = $this->question();
        foreach (['historical', 'foreign', 'replay'] as $case) {
            $copy = clone $q;
            if ($case === 'historical') {
                $copy->remote_created_at = '2026-10-01';
            } elseif ($case === 'foreign') {
                $copy->site->site_key = 'dorriswedding';
            } else {
                $copy->name = '__CSI_N8N_REPLAY__';
            }
            try {
                app(Evidence::class)->assertScope($copy);
                $this->fail('Scope must reject '.$case);
            } catch (\RuntimeException) {
                $this->assertTrue(true);
            }
        }
        Http::assertNothingSent();
    }

    public function test_admin_button_queues_codex_and_renders_confirmation_without_calling_n8n(): void
    {
        $q = $this->question();
        $admin = Administrator::create(['username' => 'qa-codex-admin', 'name' => 'QA reviewer', 'password' => Hash::make('test')]);
        $admin->roles()->attach(Role::where('slug', 'administrator')->firstOrFail());
        $this->actingAs($admin, 'admin');
        $this->post('/admin/product-questions/963/generate-draft', ['site_id' => $this->site->id])
            ->assertRedirect('/admin/product-questions/963?site_id='.$this->site->id);
        Http::assertNothingSent();
        $run = ProductQuestionAgentRun::firstOrFail();
        $run->update(['status' => 'needs_confirmation', 'confirmation_questions' => ['请确认指定面料。'], 'candidate' => ['answer_zh' => '这是中文对照。']]);
        $this->get('/admin/product-questions/963?site_id='.$this->site->id)->assertOk()
            ->assertSee('通过 Codex 调查并生成草稿')->assertSee('等待业务确认')->assertSee('请确认指定面料。')->assertSee('这是中文对照。');
        $this->assertDatabaseCount('product_question_draft_requests', 0);
    }

    public function test_public_json_parser_handles_later_script_assignments_and_braces_inside_strings(): void
    {
        $data = ['detail' => ['sn' => '740344', 'name' => 'A "quoted" } name',
            'specifications' => [['key' => 'Back Style', 'val' => 'Zipper']], 'imgList' => []]];
        $this->publicHtml = '<script>$d.product = '.json_encode($data).'; $d.common["pageName"]="product";</script>';
        $input = ['site' => ['public_base_url' => 'https://www.dressafford.com'], 'question' => ['sn' => '740344'],
            'product' => ['product' => ['product_url' => 'https://www.dressafford.com/dress-p740344.html']]];
        $actual = app(Evidence::class)->publicProduct($input);
        $this->assertSame('A "quoted" } name', $actual['name']);
        $this->assertSame('Zipper', $actual['specifications'][0]['val']);
    }

    public function test_public_product_rejects_untrusted_hosts_before_any_network_request(): void
    {
        try {
            app(Evidence::class)->publicProduct(['site' => ['public_base_url' => 'https://www.dressafford.com'],
                'question' => ['sn' => '740344'], 'product' => ['product' => ['product_url' => 'http://127.0.0.1/dress-p740344.html']]]);
            $this->fail('Untrusted URL must be rejected.');
        } catch (\RuntimeException) {
            Http::assertNothingSent();
        }
    }

    public function test_trial_disables_legacy_dispatch_and_an_exhausted_failure_is_not_restarted(): void
    {
        $this->artisan('product-questions:reap-draft-requests')->assertSuccessful();
        Http::assertNothingSent();
        $run = app(Workflow::class)->enqueue($this->question());
        $run->update(['status' => 'failed', 'attempts' => 2, 'updated_at' => now()->subHour()]);
        $this->artisan('product-questions:codex-process')->assertSuccessful();
        Http::assertNothingSent();
        $this->assertSame(2, $run->fresh()->attempts);
    }

    public function test_failed_run_is_superseded_when_a_newer_run_already_has_a_review_result(): void
    {
        $question = $this->question();
        $workflow = app(Workflow::class);
        $old = $workflow->enqueue($question);
        $old->update(['status' => 'failed', 'attempts' => 1, 'updated_at' => now()->subHour(), 'created_at' => now()->subHour()]);
        $new = ProductQuestionAgentRun::create(['id' => bin2hex(random_bytes(16)),
            'product_question_id' => $question->id, 'status' => 'review_ready', 'input_hash' => $old->input_hash,
            'input_snapshot' => $old->input_snapshot, 'created_at' => now(), 'updated_at' => now()]);

        $this->assertSame('superseded', $workflow->process($old->fresh())->status);
        $this->assertSame(1, $old->fresh()->attempts);
        $this->assertSame('review_ready', $new->fresh()->status);
    }

    public function test_all_model_tools_are_explicitly_read_only_and_no_write_capability_is_exposed(): void
    {
        $definitions = app(Tools::class)->definitions();
        $this->assertSame(Tools::READS, array_column($definitions, 'name'));
        foreach ($definitions as $tool) {
            $this->assertTrue($tool['annotations']['readOnlyHint']);
            $this->assertFalse($tool['annotations']['destructiveHint']);
            $this->assertFalse($tool['inputSchema']['additionalProperties']);
        }
    }
}
