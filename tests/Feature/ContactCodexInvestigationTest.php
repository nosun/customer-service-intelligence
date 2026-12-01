<?php

namespace Tests\Feature;

use App\Services\CustomerContacts\FirstContactEvidence;
use App\Services\CustomerContacts\FirstContactStore;
use App\Services\CustomerContacts\Investigation\CodexInvestigationRunner;
use App\Services\CustomerContacts\Investigation\CodexInvestigationWorkflow;
use App\Services\CustomerContacts\Investigation\InvestigationContract;
use App\Services\CustomerContacts\Investigation\InvestigationEvidence;
use App\Services\CustomerContacts\Investigation\InvestigationStore;
use App\Services\CustomerContacts\Investigation\InvestigationTools;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Mockery;
use RuntimeException;
use Tests\Support\MultiDressScenario;
use Tests\TestCase;

class ContactCodexInvestigationTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/csi-contact-investigation-test-'.bin2hex(random_bytes(8));
        config(['contact_investigation' => require config_path('contact_investigation.php')]);
        config(['contact_investigation.directory' => $this->dir,
            'contact_investigation.codex_binary' => base_path('tests/fixtures/agents/contact-codex.py'),
            'contact_investigation.model' => 'valid', 'contact_investigation.timeout' => 20]);
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    public static function fixture(): array
    {
        $s = MultiDressScenario::snapshot();

        return ['facts' => ['snapshot' => $s, 'order' => ['id' => 900001, 'order_no' => 'ebd20990101-1',
            'site' => ['id' => 36], 'customer' => ['email' => 'customer@example.invalid']]],
            'communication' => ['complete' => true, 'gmail_ids' => [], 'helpdesk_tickets' => [[
                'ID' => 'fixture-original', 'subject' => 'Important Update About Your Order ebd20990101-1',
                'requester' => ['email' => 'customer@example.invalid'], 'events' => [['ID' => 'm1', 'type' => 'message',
                    'author' => ['type' => 'client', 'ID' => 'c1'], 'message' => ['isPrivate' => false, 'text' => 'Please keep both dresses as ordered.']]],
            ]]], 'first_contact' => ['facts' => ['snapshot' => $s]]];
    }

    public function test_real_process_and_stdio_mcp_produce_a_reviewed_plan_without_business_writes(): void
    {
        $run = app(CodexInvestigationWorkflow::class)->investigate('ebd20990101-1', self::fixture());
        $this->assertSame('awaiting_approval', $run['status']);
        $this->assertSame([], $run['business_writes']);
        $files = app(InvestigationStore::class)->runStore($run['id']);
        $this->assertCount(6, $files->read('investigator-evidence'));
        $this->assertCount(6, $files->read('reviewer-evidence'));
        $this->assertTrue($files->read('review')['approved']);
        $this->assertFalse(is_file($this->dir.'/case-ebd20990101-1.json'));
        $this->assertSame(0600, fileperms($this->dir.'/'.$run['id'].'/candidate.json') & 0777);
        Http::assertNothingSent();
    }

    public function test_rejected_or_invalid_model_outputs_never_become_ready(): void
    {
        foreach (['exit', 'forbidden', 'fabricated', 'missing_requirement', 'extra', 'bad_dependencies', 'wrong_hash', 'blocked', 'timeout', 'missing_tool', 'rate_limited'] as $mode) {
            config(['contact_investigation.model' => $mode]);
            config(['contact_investigation.timeout' => $mode === 'timeout' ? 1 : 20]);
            $run = app(CodexInvestigationWorkflow::class)->investigate('ebd20990101-1', self::fixture());
            $this->assertSame($mode === 'blocked' ? 'review_blocked' : 'failed', $run['status'], $mode);
            $this->assertSame([], $run['business_writes']);
            $this->assertSame($mode === 'rate_limited', $run['retryable_inference_failure'] ?? false);
            $this->assertStringNotContainsString('fixture-provider-secret', json_encode($run));
        }
        Http::assertNothingSent();
    }

    public function test_unattended_live_reads_are_off_and_foreign_orders_are_rejected(): void
    {
        foreach (['drw20261114-1', '../dad20261114-1', 'ebd20990101-1'] as $order) {
            try {
                app(CodexInvestigationWorkflow::class)->investigate($order);
                $this->fail('Expected scope/configuration rejection.');
            } catch (RuntimeException) {
                $this->assertTrue(true);
            }
        }
        Http::assertNothingSent();
    }

    public function test_identity_incomplete_and_ambiguous_thread_do_not_start_codex(): void
    {
        foreach (['sid', 'incomplete', 'ambiguous'] as $mode) {
            $f = self::fixture();
            if ($mode === 'sid') {
                $f['facts']['snapshot']['identity']['sid'] = 35;
            } elseif ($mode === 'incomplete') {
                $f['communication']['complete'] = false;
            } else {
                $other = $f['communication']['helpdesk_tickets'][0];
                $other['ID'] = 'another';
                $f['communication']['helpdesk_tickets'][] = $other;
            }
            $run = app(CodexInvestigationWorkflow::class)->investigate('ebd20990101-1', $f);
            $this->assertSame('failed', $run['status']);
            $this->assertFileDoesNotExist($this->dir.'/'.$run['id'].'/investigator-events.jsonl');
        }
        $run = app(CodexInvestigationWorkflow::class)->investigate('ebd20990101-1', $f, 301, 'fixture-original');
        $this->assertSame('awaiting_approval', $run['status']);
    }

    public function test_locks_are_per_order_and_released_when_owner_exits(): void
    {
        $store = app(InvestigationStore::class);
        $lock = $store->orderLock('ebd20990101-1');
        try {
            $store->orderLock('ebd20990101-1');
            $this->fail('Concurrent ownership must fail.');
        } catch (RuntimeException) {
            $other = $store->orderLock('dad20990101-1');
            fclose($other);
        } finally {
            fclose($lock);
        }
        fclose($store->orderLock('ebd20990101-1'));
        $this->assertTrue(true);
    }

    public function test_unknown_tools_out_of_scope_gmail_inactive_phase_and_budget_are_rejected(): void
    {
        $run = app(CodexInvestigationWorkflow::class)->investigate('ebd20990101-1', self::fixture());
        $files = app(InvestigationStore::class)->runStore($run['id']);
        $tools = app(InvestigationTools::class);
        foreach (['cancel_item', 'read_order'] as $tool) {
            try {
                $tools->call($run['id'], 'investigator', $tool, []);
                $this->fail('Must reject unknown tool or inactive run.');
            } catch (RuntimeException) {
                $this->assertTrue(true);
            }
        }
        $run['status'] = 'running';
        $run['phase'] = 'investigator';
        $files->write('run', $run);
        $result = $tools->call($run['id'], 'investigator', 'read_gmail_message', ['message_id' => 'foreign']);
        $this->assertSame('unavailable', $result['status']);
        config(['contact_investigation.max_tool_calls' => 1]);
        $this->expectException(RuntimeException::class);
        $tools->call($run['id'], 'investigator', 'read_case', []);
    }

    public function test_live_facts_changed_after_investigation_mark_plan_stale(): void
    {
        config(['contact_investigation.live_enabled' => true]);
        $f = self::fixture();
        $changed = $f;
        $changed['facts']['snapshot']['contacts'][0]['version'] = 99;
        $mock = Mockery::mock(InvestigationEvidence::class)->makePartial();
        $mock->shouldReceive('collect')->twice()->andReturn($f, $changed);
        $this->app->instance(InvestigationEvidence::class, $mock);
        // The real MCP subprocess has no live credentials in tests. Supply recorded phase ledgers via the runner double.
        $runner = Mockery::mock(CodexInvestigationRunner::class);
        $runner->shouldReceive('run')->twice()->andReturnUsing(function ($id, $phase) {
            $runFiles = app(InvestigationStore::class)->runStore($id);
            $run = $runFiles->read('run');
            $run['mode'] = 'replay';
            $runFiles->write('run', $run);

            // Reuse the actual process double with replay evidence; orchestrator still runs its final live recheck.
            return (new CodexInvestigationRunner)->run($id, $phase,
                $phase === 'investigator' ? InvestigationContract::planSchema() : InvestigationContract::reviewSchema(),
                $phase === 'reviewer' ? 'PLAN_SHA256: '.InvestigationEvidence::hash($runFiles->read('candidate')) : '');
        });
        $this->app->instance(CodexInvestigationRunner::class, $runner);
        $run = app(CodexInvestigationWorkflow::class)->investigate('ebd20990101-1');
        $this->assertSame('stale', $run['status']);
        $case = app(InvestigationStore::class)->read('case-ebd20990101-1');
        $this->assertSame('stale', $case['status']);
        $this->assertNull($case['plan']);
    }

    public function test_fingerprint_ignores_delivery_read_receipts_but_tracks_colleague_edits(): void
    {
        $e = app(InvestigationEvidence::class);
        $a = self::fixture();
        $b = $a;
        $b['communication']['helpdesk_tickets'][0]['events'][0]['deliveryStatus'] = [['status' => 'opened']];
        $this->assertSame($e->fingerprint($a), $e->fingerprint($b));
        $b['facts']['snapshot']['contacts'][0]['customer_requirement'] = 'colleague final requirement';
        $this->assertNotSame($e->fingerprint($a), $e->fingerprint($b));
    }

    public function test_next_run_marks_a_crashed_owner_interrupted_before_starting_again(): void
    {
        $store = app(InvestigationStore::class);
        fclose($store->lock());
        $oldId = str_repeat('a', 32);
        $store->runStore($oldId)->write('run', ['status' => 'running', 'phase' => 'investigator']);
        $store->write('active-ebd20990101-1', ['id' => $oldId, 'status' => 'running']);
        $run = app(CodexInvestigationWorkflow::class)->investigate('ebd20990101-1', self::fixture());
        $this->assertSame('awaiting_approval', $run['status']);
        $this->assertSame('interrupted', $store->runStore($oldId)->read('run')['status']);
        $this->assertSame('awaiting_approval', $store->read('active-ebd20990101-1')['status']);
    }

    public function test_clear_intent_with_missing_facts_is_saved_as_needs_evidence_not_ready(): void
    {
        config(['contact_investigation.model' => 'missing_evidence']);
        $run = app(CodexInvestigationWorkflow::class)->investigate('ebd20990101-1', self::fixture());
        $this->assertSame('needs_evidence', $run['status']);
        $this->assertFalse($run['execution_ready']);
        $this->assertTrue($run['actual_api_previews_required']);
    }

    public function test_plan_guard_rejects_wrong_specs_unknown_items_and_missing_financial_followup(): void
    {
        $run = app(CodexInvestigationWorkflow::class)->investigate('ebd20990101-1', self::fixture());
        $files = app(InvestigationStore::class)->runStore($run['id']);
        $original = $files->read('candidate');
        foreach (['specs', 'item', 'refund'] as $mode) {
            $plan = $original;
            if ($mode === 'specs') {
                $plan['customer_decisions'][0]['size'] = '18W';
            } elseif ($mode === 'item') {
                $plan['proposed_actions'][0]['item_id'] = 999;
            } else {
                $plan['branch'] = 'keep_one';
                $plan['customer_decisions'][1]['decision'] = 'cancel';
            }
            try {
                app(InvestigationContract::class)->validatePlan($plan, $run, self::fixture(), $files->read('investigator-evidence'));
                $this->fail('Unsafe plan must fail: '.$mode);
            } catch (RuntimeException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_same_live_facts_reuse_reviewed_plan_without_another_model_run(): void
    {
        config(['contact_investigation.live_enabled' => true]);
        $f = self::fixture();
        $evidence = Mockery::mock(InvestigationEvidence::class)->makePartial();
        $evidence->shouldReceive('collect')->times(3)->andReturn($f);
        $this->app->instance(InvestigationEvidence::class, $evidence);
        $runner = Mockery::mock(CodexInvestigationRunner::class);
        $runner->shouldReceive('run')->twice()->andReturnUsing(function ($id, $phase, $schema, $prompt) {
            $files = app(InvestigationStore::class)->runStore($id);
            $run = $files->read('run');
            $run['mode'] = 'replay';
            $files->write('run', $run);

            return (new CodexInvestigationRunner)->run($id, $phase, $schema, $prompt);
        });
        $this->app->instance(CodexInvestigationRunner::class, $runner);
        $workflow = app(CodexInvestigationWorkflow::class);
        $first = $workflow->investigate('ebd20990101-1');
        $second = $workflow->investigate('ebd20990101-1');
        $this->assertSame('awaiting_approval', $first['status']);
        $this->assertSame('reused', $second['status']);
        $this->assertSame($first['id'], $second['reused_run']);
    }

    public function test_evaluation_expectations_stay_outside_model_evidence(): void
    {
        $this->artisan('contacts:investigation-evaluate', ['--case' => ['keep-all']])->assertSuccessful();
        $report = json_decode(file_get_contents(glob($this->dir.'/evaluation-*.json')[0]), true);
        $this->assertTrue($report['passed']);
        $this->assertSame('keep-all', $report['results'][0]['case']);
        $files = app(InvestigationStore::class)->runStore($report['results'][0]['run_id']);
        $input = $files->read('input');
        $this->assertArrayNotHasKey('expectations', $input);
        $this->assertArrayNotHasKey('choices', $input);
        Http::assertNothingSent();
    }

    public function test_one_bounded_revision_preserves_initial_validation_or_review_failure(): void
    {
        foreach (['repair_once', 'review_repair'] as $mode) {
            config(['contact_investigation.model' => $mode]);
            $run = app(CodexInvestigationWorkflow::class)->investigate('ebd20990101-1', self::fixture());
            $this->assertSame('awaiting_approval', $run['status']);
            $this->assertSame(2, $run['attempt']);
            $files = app(InvestigationStore::class)->runStore($run['id']);
            $this->assertNotNull($files->read('candidate-attempt-1'));
            $this->assertNotNull($files->read('candidate-attempt-2'));
            $this->assertCount(12, $files->read('investigator-evidence'));
            $this->assertSame($mode === 'repair_once' ? 6 : 12, count($files->read('reviewer-evidence')));
            $this->assertTrue($files->read('review')['approved']);
            if ($mode === 'repair_once') {
                $this->assertSame('rejected', $files->read('validation-attempt-1')['status']);
            } else {
                $this->assertFalse($files->read('review-attempt-1')['approved']);
            }
        }
    }

    public function test_live_first_contact_context_excludes_confirm_tokens_and_volatile_monitor_state(): void
    {
        $fixture = self::fixture();
        $source = Mockery::mock(FirstContactEvidence::class);
        $source->shouldReceive('facts')->once()->with('ebd20990101-1')->andReturn($fixture['facts']);
        $source->shouldReceive('communication')->once()->with($fixture['facts'])->andReturn($fixture['communication']);
        $first = Mockery::mock(FirstContactStore::class);
        $first->shouldReceive('read')->once()->andReturn([
            'facts' => $fixture['facts'], 'receipt' => ['gmail_id' => 'fixture-message'],
            'notes' => [['preview' => ['confirm_token' => 'fixture-private-token']]],
            'last_checked_at' => 'volatile', 'review' => ['fingerprint' => 'volatile'],
        ]);
        $input = (new InvestigationEvidence($source, $first))->collect('ebd20990101-1');
        $this->assertArrayNotHasKey('notes', $input['first_contact']);
        $this->assertArrayNotHasKey('last_checked_at', $input['first_contact']);
        $this->assertStringNotContainsString('fixture-private-token', json_encode($input));
        $this->assertSame('fixture-message', $input['first_contact']['receipt']['gmail_id']);
    }

    public function test_evidence_only_review_block_saves_human_handoff_without_rewriting_or_approving(): void
    {
        config(['contact_investigation.model' => 'evidence_block']);
        $run = app(CodexInvestigationWorkflow::class)->investigate('ebd20990101-1', self::fixture());
        $this->assertSame('needs_evidence', $run['status']);
        $this->assertSame(1, $run['attempt']);
        $this->assertFalse($run['execution_ready']);
        $files = app(InvestigationStore::class)->runStore($run['id']);
        $this->assertFalse($files->read('review')['approved']);
        $this->assertCount(6, $files->read('investigator-evidence'));
        $this->assertCount(6, $files->read('reviewer-evidence'));
        $this->assertSame([], $run['business_writes']);
    }

    public function test_scoped_gmail_tool_returns_decoded_text_without_needing_model_shell_access(): void
    {
        $run = app(CodexInvestigationWorkflow::class)->investigate('ebd20990101-1', self::fixture());
        $files = app(InvestigationStore::class)->runStore($run['id']);
        $input = $files->read('input');
        $input['communication']['gmail_ids'] = ['fixture-gmail'];
        $input['gmail_messages']['fixture-gmail'] = ['id' => 'fixture-gmail', 'threadId' => 'fixture-gmail-thread',
            'payload' => ['mimeType' => 'text/plain', 'headers' => [['name' => 'From', 'value' => 'customer@example.invalid']],
                'body' => ['data' => rtrim(strtr(base64_encode('Please keep only TEST-A.'), '+/', '-_'), '=')]]];
        $files->write('input', $input);
        $run['status'] = 'running';
        $run['phase'] = 'investigator';
        $files->write('run', $run);
        $r = app(InvestigationTools::class)->call($run['id'], 'investigator', 'read_gmail_message', ['message_id' => 'fixture-gmail']);
        $this->assertSame('ok', $r['status']);
        $this->assertSame('Please keep only TEST-A.', data_get($r, 'data.message.body_text'));
        $this->assertSame('customer@example.invalid', data_get($r, 'data.message.from_address'));
        Http::assertNothingSent();
    }

    public function test_derived_human_hold_does_not_change_original_takeover_evidence_between_phases(): void
    {
        $run = app(CodexInvestigationWorkflow::class)->investigate('ebd20990101-1', self::fixture());
        $files = app(InvestigationStore::class)->runStore($run['id']);
        $run['status'] = 'running';
        $run['phase'] = 'reviewer';
        $run['initial_human_takeover'] = false;
        $run['human_takeover'] = true;
        $files->write('run', $run);
        $result = app(InvestigationTools::class)->call($run['id'], 'reviewer', 'read_case', []);
        $this->assertFalse(data_get($result, 'data.human_takeover'));
        $this->assertTrue($files->read('run')['human_takeover']);
        $run['initial_human_takeover'] = true;
        $files->write('run', $run);
        $result = app(InvestigationTools::class)->call($run['id'], 'reviewer', 'read_case', []);
        $this->assertTrue(data_get($result, 'data.human_takeover'));
    }

    public function test_model_process_excludes_dotenv_secrets_from_env_and_server_arrays(): void
    {
        $_ENV['CSI_INVESTIGATION_TEST_SECRET'] = 'fixture-private';
        $_SERVER['CSI_INVESTIGATION_TEST_SECRET'] = 'fixture-private';
        try {
            $run = app(CodexInvestigationWorkflow::class)->investigate('ebd20990101-1', self::fixture());
            $this->assertSame('awaiting_approval', $run['status']);
        } finally {
            unset($_ENV['CSI_INVESTIGATION_TEST_SECRET'], $_SERVER['CSI_INVESTIGATION_TEST_SECRET']);
        }
    }

    public function test_colleague_drafts_and_separate_attachment_events_invalidate_prior_evidence(): void
    {
        $e = app(InvestigationEvidence::class);
        $a = self::fixture();
        $b = $a;
        $b['communication']['helpdesk_tickets'][0]['drafts'] = [['ID' => 'colleague-draft', 'text' => 'working reply']];
        $this->assertNotSame($e->fingerprint($a), $e->fingerprint($b));
        $b = $a;
        $b['communication']['helpdesk_tickets'][0]['events'][] = ['ID' => 'attachment-event', 'type' => 'attachments', 'attachments' => [['ID' => 'file1']]];
        $this->assertNotSame($e->fingerprint($a), $e->fingerprint($b));
    }

    public function test_shell_command_supports_replay_then_read_only_show_without_restarting_model(): void
    {
        File::ensureDirectoryExists($this->dir);
        File::put($this->dir.'/fixture.json', json_encode(self::fixture()));
        $this->artisan('contacts:investigate', ['order' => 'ebd20990101-1', '--replay' => $this->dir.'/fixture.json'])->assertSuccessful();
        $paths = glob($this->dir.'/*/run.json');
        $id = basename(dirname($paths[0]));
        config(['contact_investigation.codex_binary' => '/unavailable']);
        $this->artisan('contacts:investigate', ['--show' => $id])->assertSuccessful();
        $this->artisan('contacts:investigate', ['--show' => '../bad'])->assertFailed();
    }
}
