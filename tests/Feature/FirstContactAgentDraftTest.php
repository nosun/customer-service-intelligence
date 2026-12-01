<?php

namespace Tests\Feature;

use App\Services\CustomerContacts\FirstContactAgentDraft;
use App\Services\CustomerContacts\FirstContactPolicy;
use App\Services\CustomerContacts\FirstContactScenario;
use App\Services\CustomerContacts\Investigation\InvestigationStore;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class FirstContactAgentDraftTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/csi-first-agent-'.bin2hex(random_bytes(8));
        foreach (['contact_investigation', 'first_contact', 'customer_contacts', 'gmail'] as $k) {
            config([$k => require config_path($k.'.php')]);
        }
        config(['contact_investigation.directory' => $this->dir,
            'contact_investigation.codex_binary' => base_path('tests/fixtures/agents/first-contact-codex.py'),
            'contact_investigation.inherit_codex_runtime' => false, 'contact_investigation.model' => 'valid', 'contact_investigation.timeout' => 20]);
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    public static function fixture(string $scenario = 'different_styles_same_size'): array
    {
        $f = FirstContactAutomationTest::facts();
        $items = $f['snapshot']['items'];
        if ($scenario === 'same_style_different_sizes') {
            $items[1]['item_code'] = $items[0]['item_code'];
            $items[1]['size'] = '4';
        } elseif (in_array($scenario, ['identical_custom_quantity', 'identical_standard_quantity'], true)) {
            $items = [$items[0]];
            $items[0]['quantity'] = 2;
            if ($scenario === 'identical_custom_quantity') {
                $items[0]['size'] = 'Custom Size';
            }
        } elseif ($scenario === 'different_custom_measurements') {
            foreach ($items as &$i) {
                $i['size'] = 'Custom Size';
            }
            unset($i);
        }
        $f['snapshot']['items'] = $items;
        $f['snapshot']['contacts'][0]['item_ids'] = array_column($items, 'id');
        $f['snapshot']['trigger']['item_ids'] = array_column($items, 'id');
        $f['order']['items'] = array_map(fn ($i) => [...$i, 'custom_measurements' => str_contains($i['size'], 'Custom')
            ? ['Bust' => $i['id'] === 101 ? 48.5 : 46, 'Waist' => 40, 'Hips' => 52, 'Height' => 60, 'Hollow To Floor' => 52] : [], 'measurement_unit' => 'inch'], $items);

        return ['facts' => $f, 'communication' => ['complete' => true, 'clear' => true,
            'captured_at' => now()->toIso8601String(), 'gmail_ids' => [], 'helpdesk_attention_ids' => [], 'helpdesk_tickets' => []]];
    }

    public function test_combinations_use_original_measurements_and_quantities_not_just_custom_labels(): void
    {
        foreach (['identical_custom_quantity', 'different_styles_same_size', 'same_style_different_sizes',
            'identical_standard_quantity', 'different_custom_measurements'] as $branch) {
            $f = self::fixture($branch)['facts'];
            $a = app(FirstContactPolicy::class)->assess($f);
            $s = app(FirstContactScenario::class)->describe($f, $a);
            $this->assertSame($branch, $s['branch']);
            $this->assertSame(2, $s['dress_count']);
        }
        $f = self::fixture('different_custom_measurements')['facts'];
        foreach ($f['order']['items'] as &$item) {
            unset($item['measurement_unit']);
        }
        unset($item);
        $s = app(FirstContactScenario::class)->describe($f, app(FirstContactPolicy::class)->assess($f));
        $this->assertSame('custom_or_mixed_needs_clarification', $s['branch']);
        $this->assertTrue($s['measurement_comparison_uncertain']);
    }

    public function test_scoped_cli_drafter_and_independent_reviewer_inspect_original_evidence_for_each_scenario(): void
    {
        foreach (['identical_custom_quantity', 'different_styles_same_size', 'same_style_different_sizes',
            'identical_standard_quantity', 'different_custom_measurements'] as $branch) {
            $input = self::fixture($branch);
            $a = app(FirstContactPolicy::class)->assess($input['facts']);
            $mail = app(FirstContactAgentDraft::class)->draft($input['facts'], $a, $input['communication'], true);
            $this->assertSame($branch, $mail['scenario']);
            $this->assertSame('Important Update About Your Order ebd20990101-1', $mail['subject']);
            $this->assertSame('customer@example.invalid', $mail['to']);
            $files = app(InvestigationStore::class)->runStore($mail['draft_run_id']);
            $this->assertSame('reviewed_draft', $files->read('run')['status']);
            $this->assertSame([], $files->read('run')['business_writes']);
            $this->assertCount(6, $files->read('investigator-evidence'));
            $this->assertCount(6, $files->read('reviewer-evidence'));
            $this->assertTrue($files->read('review')['approved']);
            $this->assertFileDoesNotExist($this->dir.'/first-draft-ebd20990101-1.json');
        }
        Http::assertNothingSent();
    }

    public function test_failed_invalid_or_unreviewed_drafts_never_produce_a_sendable_mail(): void
    {
        $input = self::fixture();
        foreach (['exit', 'forbidden', 'missing_tool', 'fabricated', 'hidden_timeout', 'wrong_item', 'extra', 'blocked', 'wrong_hash', 'human'] as $mode) {
            config(['contact_investigation.model' => $mode]);
            try {
                app(FirstContactAgentDraft::class)->draft($input['facts'], app(FirstContactPolicy::class)->assess($input['facts']), $input['communication'], true);
                $this->fail('Invalid mode must fail: '.$mode);
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('draft/review failed', $e->getMessage(), $mode);
            }
        }
        Http::assertNothingSent();
    }

    public function test_only_identical_live_inputs_reuse_a_reviewed_draft_and_replay_never_changes_live_pointer(): void
    {
        $input = self::fixture();
        $p = app(FirstContactPolicy::class);
        $a = $p->assess($input['facts']);
        $service = app(FirstContactAgentDraft::class);
        $first = $service->draft($input['facts'], $a, $input['communication']);
        $second = $service->draft($input['facts'], $a, [...$input['communication'], 'captured_at' => now()->addMinutes(5)->toIso8601String()]);
        $this->assertSame($first['draft_run_id'], $second['draft_run_id']);
        $service->assertSendable($first, $input['facts'], $input['communication']);
        $altered = $first;
        $altered['body'] .= 'Unexpected extra promise.';
        try {
            $service->assertSendable($altered, $input['facts'], $input['communication']);
            $this->fail('An altered reviewed body must be rejected.');
        } catch (RuntimeException) {
            $this->assertTrue(true);
        }
        $replay = $service->draft($input['facts'], $a, $input['communication'], true);
        $this->assertNotSame($first['draft_run_id'], $replay['draft_run_id']);
        $this->assertSame($first['draft_run_id'], app(InvestigationStore::class)->read('first-draft-ebd20990101-1')['run_id']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('replay-only');
        $service->assertSendable($replay, $input['facts'], $input['communication']);
    }

    public function test_manual_contacts_without_verified_hold_are_not_silently_added_to_automatic_scope(): void
    {
        $input = self::fixture('identical_custom_quantity');
        $input['facts']['snapshot']['contacts'][0]['source'] = 'manual';
        $this->assertSame('manual', app(FirstContactPolicy::class)->assess($input['facts'])['decision']);
        $input = self::fixture();
        $input['facts']['snapshot']['order']['on_hold'] = false;
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('verified hold');
        app(FirstContactAgentDraft::class)->draft($input['facts'], app(FirstContactPolicy::class)->assess($input['facts']), $input['communication'], true);
    }

    public function test_equivalent_measurements_with_known_inch_and_cm_units_are_compared_numerically(): void
    {
        $f = self::fixture('different_custom_measurements')['facts'];
        $f['snapshot']['items'][1]['item_code'] = $f['snapshot']['items'][0]['item_code'];
        $f['snapshot']['items'][1]['color'] = $f['snapshot']['items'][0]['color'];
        $f['order']['items'][1] = [...$f['order']['items'][1], ...$f['snapshot']['items'][1],
            'measurement_unit' => 'cm', 'custom_measurements' => array_map(fn ($v) => (string) ($v * 2.54), $f['order']['items'][0]['custom_measurements'])];
        $p = app(FirstContactPolicy::class);
        $this->assertSame('identical_custom_quantity', app(FirstContactScenario::class)->describe($f, $p->assess($f))['branch']);
        unset($f['order']['items'][1]['custom_measurements']['Hips']);
        $s = app(FirstContactScenario::class)->describe($f, $p->assess($f));
        $this->assertSame('custom_or_mixed_needs_clarification', $s['branch']);
    }

    public function test_eta_only_and_combined_cases_keep_verified_dates_options_and_one_letter(): void
    {
        foreach (['eta-only' => 'eta_only', 'custom-and-eta' => 'identical_custom_quantity'] as $name => $branch) {
            $input = json_decode(file_get_contents(base_path('tests/fixtures/customer-contacts/first/'.$name.'.json')), true, 64, JSON_THROW_ON_ERROR);
            $a = app(FirstContactPolicy::class)->assess($input['facts']);
            $mail = app(FirstContactAgentDraft::class)->draft($input['facts'], $a, $input['communication'], true);
            $this->assertSame($branch, $mail['scenario']);
            foreach (['January 30, 2099', 'February 2, 2099', 'full refund', 'cannot guarantee', '48 hours'] as $text) {
                $this->assertStringContainsString($text, $mail['body']);
            }
        }
        Http::assertNothingSent();
    }
}
