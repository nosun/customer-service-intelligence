<?php

namespace Tests\Feature;

use App\Models\CommerceProduct;
use App\Models\CommerceSite;
use App\Models\ProductQuestion;
use App\Models\ProductQuestionSyncRun;
use App\Services\TradeManager\ProductCatalogSyncService;
use App\Services\TradeManager\ProductQuestionClient;
use App\Services\TradeManager\ProductQuestionSyncService;
use App\Services\TradeManager\TradeManagerApiException;
use Encore\Admin\Auth\Database\Administrator;
use Encore\Admin\Auth\Database\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProductQuestionIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_site_configuration_encrypts_token_and_never_renders_it(): void
    {
        $this->actingAs($this->administrator(), 'admin');

        $this->post('/admin/commerce-sites', [
            'name' => 'DressAfford',
            'brand_name' => 'Dress Afford',
            'site_key' => 'dressafford',
            'admin_api_url' => 'https://dressafford.test/api/admin',
            'public_base_url' => 'https://www.dressafford.test',
            'customer_service_email' => 'support@dressafford.test',
            'operates_online_only' => '1',
            'live_chat_enabled' => '0',
            'public_phone' => '+1 555 0100',
            'try_on_policy' => 'appointment_only',
            'physical_store_info' => 'Appointments are available at the configured showroom.',
            'api_token' => 'adm_super_secret',
            'enabled' => '1',
        ])->assertRedirect('/admin/commerce-sites');

        $site = CommerceSite::firstOrFail();
        $this->assertSame('adm_super_secret', $site->api_token);
        $this->assertSame('Dress Afford', $site->brand_name);
        $this->assertSame('https://www.dressafford.test', $site->public_base_url);
        $this->assertSame('support@dressafford.test', $site->customer_service_email);
        $this->assertTrue($site->operates_online_only);
        $this->assertFalse($site->live_chat_enabled);
        $this->assertSame('+1 555 0100', $site->public_phone);
        $this->assertSame('appointment_only', $site->try_on_policy);
        $this->assertSame('Appointments are available at the configured showroom.', $site->physical_store_info);
        $this->assertNotSame('adm_super_secret', DB::table('commerce_sites')->value('api_token'));
        $this->get("/admin/commerce-sites/{$site->id}/edit")
            ->assertOk()
            ->assertSee('Dress Afford')
            ->assertSee('support@dressafford.test')
            ->assertSee('Appointments are available at the configured showroom.')
            ->assertDontSee('adm_super_secret');

        $operationInputs = DB::table(config('admin.database.operation_log_table'))->pluck('input')->implode('\n');
        $this->assertStringNotContainsString('adm_super_secret', $operationInputs);
    }

    public function test_unknown_site_capabilities_remain_null(): void
    {
        $this->actingAs($this->administrator(), 'admin');

        $this->post('/admin/commerce-sites', [
            'name' => 'Unknown Site',
            'brand_name' => 'Unknown Brand',
            'site_key' => 'unknown-site',
            'admin_api_url' => 'https://unknown.test/api/admin',
            'public_base_url' => 'https://www.unknown.test',
            'customer_service_email' => '',
            'operates_online_only' => '',
            'live_chat_enabled' => '',
            'public_phone' => '',
            'try_on_policy' => '',
            'physical_store_info' => '',
            'api_token' => 'secret',
        ])->assertRedirect('/admin/commerce-sites');

        $site = CommerceSite::where('site_key', 'unknown-site')->firstOrFail();
        $this->assertNull($site->operates_online_only);
        $this->assertNull($site->live_chat_enabled);
        $this->assertNull($site->customer_service_email);
        $this->assertNull($site->public_phone);
        $this->assertNull($site->try_on_policy);
        $this->assertNull($site->physical_store_info);
        $this->assertFalse($site->enabled);
    }

    public function test_administrator_can_read_questions_from_the_selected_site(): void
    {
        $this->actingAs($this->administrator(), 'admin');
        $site = $this->site();
        app(ProductQuestionSyncService::class)->storeQuestion($site, $this->question());

        $this->get("/admin/product-questions?site_id={$site->id}&reply_status=unanswered&sn=QA100")
            ->assertOk()
            ->assertSee('When will this ship?')
            ->assertSee('customer@example.com')
            ->assertSee('待回复');
        Http::assertNothingSent();
    }

    public function test_administrator_can_search_questions_by_keyword_and_product_context(): void
    {
        $this->actingAs($this->administrator(), 'admin');
        $site = $this->site();
        app(ProductQuestionSyncService::class)->storeQuestion($site, $this->question());
        app(ProductQuestionSyncService::class)->storeQuestion($site, $this->question([
            'id' => 121,
            'sn' => 'POCKET100',
            'product' => ['name' => 'A-Line Dress With Pockets'],
            'question' => 'Does this dress have pockets?',
            'answer' => 'Yes, it has side pockets.',
        ]));

        $this->get("/admin/product-questions?site_id={$site->id}&keyword=pockets")
            ->assertOk()
            ->assertSee('Does this dress have pockets?')
            ->assertDontSee('When will this ship?');
        $this->get("/admin/product-questions?site_id={$site->id}&keyword=POCKET100")
            ->assertOk()
            ->assertSee('Does this dress have pockets?');
        Http::assertNothingSent();
    }

    public function test_safe_individual_case_can_be_previewed_publicly_despite_hidden_recommendation(): void
    {
        $this->actingAs($this->administrator(), 'admin');
        $site = $this->site();
        app(ProductQuestionSyncService::class)->storeQuestion($site, $this->question([
            'id' => 908,
            'question' => 'Can you use my daughter’s measurements and add an adjustable back?',
        ]));
        $question = ProductQuestion::where('external_id', 908)->firstOrFail();
        $draft = $question->drafts()->create([
            'status' => 'generated',
            'model' => 'test',
            'prompt_version' => 'test',
            'input_hash' => hash('sha256', '908'),
            'intents' => ['request_custom_size', 'request_change_back'],
            'recommended_visible' => false,
            'safety_flags' => [],
            'answer_en' => 'Yes, please select Custom Size and describe the adjustable back in Order Notes.',
            'usage' => ['decision_review' => ['plan' => ['service_strategy' => [
                'public_value' => 'individual_case',
                'recommended_visible' => false,
            ]]]],
        ]);
        Http::fake(['*' => Http::response([
            'success' => true,
            'code' => 'OK',
            'data' => ['operation' => ['confirm_token' => 'public-preview-token']],
        ])]);

        $this->post('/admin/product-questions/908/preview-reply', [
            'site_id' => $site->id,
            'answer' => $draft->answer_en,
            'visible' => '1',
        ])->assertSessionHasNoErrors()
            ->assertRedirect("/admin/product-questions/908?site_id={$site->id}");

        $this->assertSame(1, session("product_question_preview.{$site->id}.908.payload.visible"));
        $this->assertFalse($draft->fresh()->recommended_visible);
        Http::assertSentCount(1);
    }

    public function test_backend_editor_controls_visibility_despite_ai_review_flags(): void
    {
        $administrator = $this->administrator();
        $this->actingAs($administrator, 'admin');
        $site = $this->site();
        app(ProductQuestionSyncService::class)->storeQuestion($site, $this->question());
        $question = ProductQuestion::where('external_id', 120)->firstOrFail();
        $draft = $question->drafts()->create([
            'status' => 'generated',
            'model' => 'test',
            'prompt_version' => 'test',
            'input_hash' => hash('sha256', 'private'),
            'recommended_visible' => true,
        ]);

        Http::fake(['*' => Http::response([
            'success' => true,
            'code' => 'OK',
            'data' => ['operation' => ['confirm_token' => 'editor-preview-token']],
        ])]);
        $draft->update([
            'status' => 'blocked',
            'recommended_visible' => false,
            'safety_flags' => ['missing_essential_product_construction_evidence', 'human_verification_required'],
        ]);
        $draftBefore = $draft->fresh()->getAttributes();
        foreach (['1', '0'] as $visible) {
            $this->post('/admin/product-questions/120/preview-reply', [
                'site_id' => $site->id,
                'answer' => 'The blouse is shown in the product images.',
                'visible' => $visible,
            ])->assertSessionHasNoErrors()
                ->assertRedirect("/admin/product-questions/120?site_id={$site->id}");

            $this->assertSame((int) $visible, session("product_question_preview.{$site->id}.120.payload.visible"));
            $this->assertDatabaseHas('product_question_draft_feedback', [
                'id' => session("product_question_preview.{$site->id}.120.draft_feedback_id"),
                'product_question_draft_id' => $draft->id,
                'final_visible' => (int) $visible,
                'reviewed_by' => $administrator->id,
            ]);
            $this->assertSame($draftBefore, $draft->fresh()->getAttributes());
        }

        Http::assertSentCount(2);
    }

    public function test_public_preview_still_blocks_private_intents_and_identifiers(): void
    {
        $this->actingAs($this->administrator(), 'admin');
        $site = $this->site();
        app(ProductQuestionSyncService::class)->storeQuestion($site, $this->question());
        $question = ProductQuestion::where('external_id', 120)->firstOrFail();
        $draft = $question->drafts()->create([
            'status' => 'generated',
            'model' => 'test',
            'prompt_version' => 'test',
            'input_hash' => hash('sha256', 'private'),
            'recommended_visible' => true,
        ]);

        Http::fake();
        foreach ([
            ['intents' => ['ask_order_status']],
            ['intents' => ['ask_tracking']],
            ['intents' => ['ask_refund']],
            ['missing_facts' => ['private_order_lookup']],
            ['answer' => 'We will email customer@example.com.'],
            ['answer' => 'Your order DA12345678 is being made.'],
        ] as $case) {
            $answer = $case['answer'] ?? 'We can help with your request.';
            unset($case['answer']);
            $draft->update(array_merge(['intents' => [], 'missing_facts' => [], 'safety_flags' => []], $case));
            $this->post('/admin/product-questions/120/preview-reply', [
                'site_id' => $site->id,
                'answer' => $answer,
                'visible' => '1',
            ])->assertSessionHasErrors('visible');
        }

        Http::assertNothingSent();
    }

    public function test_reply_requires_preview_and_confirm_reuses_the_saved_payload_and_idempotency_key(): void
    {
        $this->actingAs($this->administrator(), 'admin');
        $site = $this->site();
        app(ProductQuestionSyncService::class)->storeQuestion($site, $this->question());
        $draft = ProductQuestion::where('external_id', 120)->firstOrFail()->drafts()->create([
            'status' => 'blocked',
            'model' => 'test',
            'prompt_version' => 'test',
            'input_hash' => hash('sha256', 'flagged-draft'),
            'recommended_visible' => false,
            'safety_flags' => ['human_verification_required'],
            'answer_en' => 'We need to verify the shipping estimate.',
        ]);
        $previewCalls = 0;
        Http::fake(function (Request $request) use (&$previewCalls) {
            if ($request->method() === 'PATCH' && ($request->data()['preview'] ?? false)) {
                $previewCalls++;

                return Http::response([
                    'success' => true,
                    'code' => 'OK',
                    'data' => [
                        'operation' => [
                            'preview' => true,
                            'changes' => ['answer' => ['before' => null, 'after' => '<p>Ships in 48 hours.</p>']],
                            'confirm_token' => 'confirm-token',
                            'confirm_expires_at' => '2026-10-14 13:00:00',
                        ],
                        'notification' => ['status' => 'will_queue'],
                    ],
                    'request_id' => 'req-preview',
                ]);
            }

            return Http::response([
                'success' => true,
                'code' => 'OK',
                'data' => [
                    'question' => $this->question(['answer' => '<p>Ships in 48 hours.</p>', 'reply_status' => 'answered']),
                    'notification' => ['status' => 'queued'],
                ],
                'request_id' => 'req-confirm',
            ]);
        });

        $this->post('/admin/product-questions/120/confirm-reply', ['site_id' => $site->id])
            ->assertStatus(422);

        $this->post('/admin/product-questions/120/preview-reply', [
            'site_id' => $site->id,
            'answer' => '<p>Ships in 48 hours.</p>',
            'visible' => '1',
            'reason' => 'Ticket CS-300 reviewed',
        ])->assertRedirect("/admin/product-questions/120?site_id={$site->id}");
        $this->assertSame(1, $previewCalls);

        $saved = session("product_question_preview.{$site->id}.120");
        $this->assertSame('confirm-token', $saved['confirm_token']);
        $this->assertNotEmpty($saved['idempotency_key']);
        $this->assertNotEmpty($saved['draft_feedback_id']);
        $this->assertDatabaseHas('product_question_draft_feedback', [
            'id' => $saved['draft_feedback_id'],
            'product_question_id' => ProductQuestion::where('external_id', 120)->value('id'),
            'product_question_draft_id' => $draft->id,
            'status' => 'previewed',
            'final_answer' => '<p>Ships in 48 hours.</p>',
            'review_reason' => 'Ticket CS-300 reviewed',
        ]);
        $this->get("/admin/product-questions/120?site_id={$site->id}")
            ->assertOk()
            ->assertSee('确认回复差异')
            ->assertSee('id="qa-answer-source"', false)
            ->assertSee('id="qa-answer-preview"', false)
            ->assertSee('<div class="qa-content">Ships in 48 hours.</div>', false)
            ->assertSee('Ships in 48 hours.')
            ->assertSee('后台编辑可自主决定是否公开。')
            ->assertSee('human_verification_required')
            ->assertSee('will_queue');

        $this->post('/admin/product-questions/120/confirm-reply', ['site_id' => $site->id])
            ->assertRedirect("/admin/product-questions/120?site_id={$site->id}");
        $this->assertNull(session("product_question_preview.{$site->id}.120"));
        $this->assertDatabaseHas('product_question_draft_feedback', [
            'id' => $saved['draft_feedback_id'],
            'status' => 'confirmed',
        ]);
        $this->assertDatabaseHas('product_questions', [
            'commerce_site_id' => $site->id,
            'external_id' => 120,
            'reply_status' => 'answered',
        ]);
        $this->assertSame('blocked', $draft->fresh()->status);
        $this->assertSame(['human_verification_required'], $draft->fresh()->safety_flags);
        $this->assertFalse($draft->fresh()->recommended_visible);

        Http::assertSent(function (Request $request) use ($saved): bool {
            return $request->method() === 'PATCH'
                && ($request->data()['confirm_token'] ?? null) === 'confirm-token'
                && ($request->data()['answer'] ?? null) === '<p>Ships in 48 hours.</p>'
                && ($request->data()['visible'] ?? null) === 1
                && ($request->data()['reason'] ?? null) === 'Ticket CS-300 reviewed'
                && $request->hasHeader('Idempotency-Key', $saved['idempotency_key']);
        });
    }

    public function test_failed_confirm_keeps_preview_and_same_idempotency_key_for_retry(): void
    {
        $this->actingAs($this->administrator(), 'admin');
        $site = $this->site();
        $sessionKey = "product_question_preview.{$site->id}.120";
        $preview = [
            'payload' => ['answer' => 'Answer', 'visible' => 1, 'reason' => 'CS-301'],
            'confirm_token' => 'confirm-token',
            'idempotency_key' => 'fixed-idempotency-key',
        ];
        session()->put($sessionKey, $preview);
        Http::fake(['*' => Http::response([
            'success' => false,
            'code' => 'IDEMPOTENCY_IN_PROGRESS',
            'message' => 'Still processing.',
            'data' => null,
            'request_id' => 'req-progress',
        ], 409)]);

        $this->from("/admin/product-questions/120?site_id={$site->id}")
            ->post('/admin/product-questions/120/confirm-reply', ['site_id' => $site->id])
            ->assertRedirect("/admin/product-questions/120?site_id={$site->id}");

        $this->assertSame($preview, session($sessionKey));
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Idempotency-Key', 'fixed-idempotency-key'));
    }

    public function test_preview_reply_uses_a_default_operation_reason_when_omitted(): void
    {
        $this->actingAs($this->administrator(), 'admin');
        $site = $this->site();
        app(ProductQuestionSyncService::class)->storeQuestion($site, $this->question());
        Http::fake(['*' => Http::response([
            'success' => true,
            'code' => 'OK',
            'data' => [
                'operation' => [
                    'confirm_token' => 'confirm-token-without-reason',
                    'confirm_expires_at' => now()->addMinutes(10)->toIso8601String(),
                    'changes' => [],
                ],
                'notification' => ['status' => 'will_queue'],
            ],
            'request_id' => 'req-preview-without-reason',
        ])]);

        $this->post('/admin/product-questions/120/preview-reply', [
            'site_id' => $site->id,
            'answer' => 'A reviewed answer.',
            'visible' => '1',
            'reason' => '',
        ])->assertRedirect("/admin/product-questions/120?site_id={$site->id}");

        $saved = session("product_question_preview.{$site->id}.120");
        $this->assertSame('confirm-token-without-reason', $saved['confirm_token']);
        $this->assertSame('CSI reviewed product question reply #120', $saved['payload']['reason']);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH'
            && ($request->data()['reason'] ?? null) === 'CSI reviewed product question reply #120');
    }

    public function test_client_preserves_admin_api_error_context(): void
    {
        $site = $this->site();
        Http::fake(['*' => Http::response([
            'success' => false,
            'code' => 'FORBIDDEN',
            'message' => 'Missing permission.',
            'data' => null,
            'request_id' => 'req-forbidden',
        ], 403)]);

        try {
            app(ProductQuestionClient::class)->questions($site);
            $this->fail('Expected TradeManagerApiException.');
        } catch (TradeManagerApiException $exception) {
            $this->assertSame(403, $exception->statusCode);
            $this->assertSame('FORBIDDEN', $exception->errorCode);
            $this->assertSame('req-forbidden', $exception->requestId);
        }
    }

    public function test_client_reads_product_eta_for_the_configured_site_and_country(): void
    {
        $site = $this->site();
        Http::fake(['*' => Http::response([
            'success' => true,
            'code' => 'OK',
            'message' => 'ok',
            'data' => [
                'product' => ['sn' => 'QA/100', 'name' => 'Test Dress'],
                'country' => ['code' => 'US', 'supported' => true],
                'fast_dispatch' => ['mode' => 'none', 'selection_required' => false],
                'options' => [[
                    'key' => 'level-3',
                    'available' => false,
                    'unavailable_reason' => 'rush_temporarily_unavailable',
                    'shipping_methods' => [],
                ]],
            ],
            'request_id' => 'req-eta',
        ])]);

        $eta = app(ProductQuestionClient::class)->productEta($site, 'QA/100', 'us');

        $this->assertSame('QA/100', $eta['product']['sn']);
        $this->assertFalse($eta['options'][0]['available']);
        Http::assertSent(function (Request $request): bool {
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?: '', $query);

            return $request->method() === 'GET'
                && str_contains($request->url(), '/products/QA%2F100/eta?')
                && ! isset($query['site'])
                && ($query['country'] ?? null) === 'US';
        });
    }

    public function test_client_reads_localization_options_for_the_configured_site(): void
    {
        $site = $this->site();
        Http::fake(['*' => Http::response([
            'success' => true,
            'code' => 'OK',
            'message' => 'ok',
            'data' => [
                'site' => 'dressafford',
                'languages' => [
                    ['code' => 'en', 'name' => 'English', 'type' => 'original'],
                    ['code' => 'fr', 'name' => 'French', 'type' => 'google'],
                ],
                'currencies' => [
                    ['code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$'],
                    ['code' => 'EUR', 'name' => 'Euro', 'symbol' => '€'],
                ],
            ],
            'request_id' => 'req-localization',
        ])]);

        $options = app(ProductQuestionClient::class)->localizationOptions($site);

        $this->assertSame('dressafford', $options['site']);
        $this->assertSame(['en', 'fr'], array_column($options['languages'], 'code'));
        $this->assertSame(['USD', 'EUR'], array_column($options['currencies'], 'code'));
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && $request->url() === 'https://dressafford.test/api/admin/localization/options');
    }

    public function test_full_sync_saves_every_page_preserves_analysis_and_marks_missing_records(): void
    {
        $site = $this->site();
        $reviewed = app(ProductQuestionSyncService::class)->storeQuestion($site, $this->question());
        $reviewed->update(['review_status' => 'reviewed', 'analysis_notes' => 'Keep this review.', 'tags' => ['shipping']]);
        app(ProductQuestionSyncService::class)->storeQuestion($site, $this->question([
            'id' => 999,
            'question' => 'Removed remotely',
        ]));
        Http::fake(function (Request $request) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?: '', $query);
            $page = (int) ($query['page'] ?? 1);
            $items = $page === 1
                ? [
                    $this->question(['question' => 'Updated question']),
                    $this->question(['id' => 121, 'question' => 'Second question']),
                ]
                : [$this->question(['id' => 122, 'question' => 'Third question'])];

            return Http::response([
                'success' => true,
                'code' => 'OK',
                'data' => [
                    'items' => $items,
                    'pagination' => ['current_page' => $page, 'per_page' => 2, 'total' => 3, 'last_page' => 2],
                ],
                'request_id' => 'req-page-'.$page,
            ]);
        });

        $progress = [];
        $result = app(ProductQuestionSyncService::class)->sync(
            $site,
            2,
            function (int $page, int $lastPage, int $seen) use (&$progress): void {
                $progress[] = [$page, $lastPage, $seen];
            },
        );

        $this->assertSame(3, $result['records_seen']);
        $this->assertSame(1, $result['missing_marked']);
        $this->assertSame([[1, 2, 2], [2, 2, 3]], $progress);
        $this->assertSame(3, ProductQuestion::where('remote_present', true)->count());
        $this->assertFalse(ProductQuestion::where('external_id', 999)->firstOrFail()->remote_present);
        $reviewed->refresh();
        $this->assertSame('Updated question', $reviewed->question);
        $this->assertSame('reviewed', $reviewed->review_status);
        $this->assertSame('Keep this review.', $reviewed->analysis_notes);
        $this->assertSame(['shipping'], $reviewed->tags);
        $this->assertSame('completed', $site->refresh()->product_question_sync_status);
        $this->assertNotNull($site->product_questions_last_synced_at);
        $this->assertDatabaseHas('product_question_sync_runs', [
            'commerce_site_id' => $site->id,
            'status' => 'completed',
            'reported_total' => 3,
            'records_seen' => 3,
            'missing_marked' => 1,
        ]);
    }

    public function test_incremental_sync_rewinds_cursor_five_minutes_and_does_not_mark_missing_records(): void
    {
        $site = $this->site();
        $site->update([
            'product_question_sync_status' => 'completed',
            'product_questions_last_synced_at' => '2026-10-16 10:01:00',
            'product_questions_cursor_updated_at' => '2026-10-16 10:00:00',
            'product_questions_cursor_id' => 120,
        ]);
        $missingFromIncrement = app(ProductQuestionSyncService::class)->storeQuestion(
            $site,
            $this->question(['id' => 999]),
        );

        Http::fake(['*' => Http::response([
            'success' => true,
            'code' => 'OK',
            'data' => [
                'items' => [
                    $this->question(['question' => 'Updated question', 'updated_at' => '2026-10-16 10:04:00']),
                    $this->question(['id' => 121, 'updated_at' => '2026-10-16 10:06:00']),
                ],
                'pagination' => ['current_page' => 1, 'per_page' => 100, 'total' => 2, 'last_page' => 1],
            ],
            'request_id' => 'req-incremental',
        ])]);

        $result = app(ProductQuestionSyncService::class)->sync($site);

        $this->assertSame('incremental', $result['mode']);
        $this->assertSame(0, $result['missing_marked']);
        $this->assertTrue($missingFromIncrement->refresh()->remote_present);
        $this->assertSame('Updated question', ProductQuestion::where('external_id', 120)->firstOrFail()->question);
        $this->assertSame('2026-10-16 10:06:00', $site->refresh()->product_questions_cursor_updated_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(121, $site->product_questions_cursor_id);
        Http::assertSent(function (Request $request): bool {
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?: '', $query);

            return ($query['updated_after'] ?? null) === '2026-10-16T09:55:00+00:00'
                && ($query['after_id'] ?? null) === '0';
        });
    }

    public function test_incremental_sync_bootstraps_cursor_from_the_last_completed_snapshot(): void
    {
        $site = $this->site();
        app(ProductQuestionSyncService::class)->storeQuestion($site, $this->question([
            'id' => 120,
            'updated_at' => '2026-10-16 10:00:00',
        ]));
        $site->update([
            'product_question_sync_status' => 'completed',
            'product_questions_last_synced_at' => '2026-10-16 10:01:00',
        ]);
        Http::fake(['*' => Http::response([
            'success' => true,
            'code' => 'OK',
            'data' => [
                'items' => [],
                'pagination' => ['current_page' => 1, 'per_page' => 100, 'total' => 0, 'last_page' => 1],
            ],
            'request_id' => 'req-bootstrap-incremental',
        ])]);

        $result = app(ProductQuestionSyncService::class)->sync($site);

        $this->assertSame('incremental', $result['mode']);
        $site->refresh();
        $this->assertSame('2026-10-16 10:00:00', $site->product_questions_cursor_updated_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(120, $site->product_questions_cursor_id);
        Http::assertSent(function (Request $request): bool {
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?: '', $query);

            return ($query['updated_after'] ?? null) === '2026-10-16T09:55:00+00:00'
                && ($query['after_id'] ?? null) === '0';
        });
    }

    public function test_failed_incremental_sync_does_not_advance_cursor(): void
    {
        $site = $this->site();
        $site->update([
            'product_question_sync_status' => 'completed',
            'product_questions_last_synced_at' => '2026-10-16 10:01:00',
            'product_questions_cursor_updated_at' => '2026-10-16 10:00:00',
            'product_questions_cursor_id' => 120,
        ]);
        Http::fake(function (Request $request) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?: '', $query);
            $page = (int) ($query['page'] ?? 1);
            if ($page === 2) {
                return Http::response(['success' => false, 'message' => 'temporary failure'], 503);
            }

            return Http::response([
                'success' => true,
                'code' => 'OK',
                'data' => [
                    'items' => [$this->question(['id' => 121, 'updated_at' => '2026-10-16 10:01:00'])],
                    'pagination' => ['current_page' => 1, 'per_page' => 1, 'total' => 2, 'last_page' => 2],
                ],
                'request_id' => 'req-incremental-page-1',
            ]);
        });

        try {
            app(ProductQuestionSyncService::class)->sync($site, 1);
            $this->fail('Expected the second page to fail.');
        } catch (TradeManagerApiException) {
            // Expected.
        }

        $site->refresh();
        $this->assertSame('2026-10-16 10:00:00', $site->product_questions_cursor_updated_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(120, $site->product_questions_cursor_id);
        $this->assertSame('failed', $site->product_question_sync_status);
    }

    public function test_sync_persists_new_question_status_and_reply_provenance_fields(): void
    {
        $site = $this->site();
        $question = app(ProductQuestionSyncService::class)->storeQuestion($site, $this->question([
            'status' => 0,
            'status_text' => 'Closed',
            'reply_operator' => [
                'admin_user_id' => 8,
                'name' => 'AI Agent',
                'source' => 'api',
                'replied_at' => '2026-10-15 10:00:00',
            ],
            'close_reason' => 'Duplicate question',
            'close_operator' => [
                'admin_user_id' => 9,
                'name' => 'Reviewer',
                'source' => 'admin',
                'closed_at' => '2026-10-15 11:00:00',
            ],
        ]));

        $this->assertSame(0, $question->status);
        $this->assertSame('api', $question->reply_source);
        $this->assertSame('AI Agent', $question->reply_operator['name']);
        $this->assertNotNull($question->replied_at);
        $this->assertSame('Duplicate question', $question->close_reason);
        $this->assertSame('admin', $question->close_operator['source']);
    }

    public function test_product_catalog_sync_saves_product_attributes_images_and_options(): void
    {
        $site = $this->site();
        Http::fake(function (Request $request) {
            if (str_ends_with($request->url(), '/products/QA100/options')) {
                return Http::response([
                    'success' => true,
                    'data' => [
                        'product' => ['sn' => 'QA100', 'name' => 'Blue Dress'],
                        'colors' => ['Blue', 'Red'],
                        'sizes' => ['US 2', 'US 4'],
                        'stock_specs' => [],
                        'additional_services' => [['name' => 'Custom size']],
                    ],
                    'request_id' => 'product-options',
                ]);
            }

            return Http::response([
                'success' => true,
                'data' => [
                    'product' => [
                        'sn' => 'QA100', 'name' => 'Blue Dress', 'status' => 1, 'visible' => 1,
                        'status_text' => 'Published', 'product_url' => 'https://dressafford.test/products/blue-dress.html',
                    ],
                    'product_detail' => ['attributes' => ['field_fabric' => 'Chiffon']],
                    'images' => [['url' => 'https://cdn.test/qa100.jpg', 'is_main' => true]],
                ],
                'request_id' => 'product-show',
            ]);
        });

        $result = app(ProductCatalogSyncService::class)->sync($site, 'QA100');

        $this->assertSame('completed', $result['status']);
        $product = CommerceProduct::firstOrFail();
        $this->assertSame('Blue Dress', $product->name);
        $this->assertSame('Chiffon', $product->product_detail['attributes']['field_fabric']);
        $this->assertSame('https://cdn.test/qa100.jpg', $product->images[0]['url']);
        $this->assertSame(['Blue', 'Red'], $product->options['colors']);
        Http::assertSentCount(2);
    }

    public function test_failed_snapshot_does_not_mark_existing_questions_missing(): void
    {
        $site = $this->site();
        $existing = app(ProductQuestionSyncService::class)->storeQuestion($site, $this->question(['id' => 999]));
        Http::fake(function (Request $request) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?: '', $query);
            $page = (int) ($query['page'] ?? 1);

            return Http::response([
                'success' => true,
                'code' => 'OK',
                'data' => [
                    'items' => [$this->question(['id' => $page])],
                    'pagination' => [
                        'current_page' => $page,
                        'per_page' => 1,
                        'total' => $page === 1 ? 2 : 3,
                        'last_page' => 2,
                    ],
                ],
                'request_id' => 'req-'.$page,
            ]);
        });

        try {
            app(ProductQuestionSyncService::class)->sync($site, 1);
            $this->fail('Expected an inconsistent snapshot failure.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('total changed', $exception->getMessage());
        }

        $this->assertTrue($existing->refresh()->remote_present);
        $this->assertSame('failed', $site->refresh()->product_question_sync_status);
        $this->assertSame('failed', ProductQuestionSyncRun::latest('id')->firstOrFail()->status);
    }

    public function test_administrator_can_save_local_question_analysis(): void
    {
        $this->actingAs($this->administrator(), 'admin');
        $site = $this->site();
        app(ProductQuestionSyncService::class)->storeQuestion($site, $this->question());

        $this->from("/admin/product-questions/120?site_id={$site->id}")
            ->post('/admin/product-questions/120/review', [
                'site_id' => $site->id,
                'review_status' => 'reviewed',
                'tags' => 'shipping, delivery，shipping',
                'analysis_notes' => 'Clear presales shipping question.',
            ])
            ->assertRedirect("/admin/product-questions/120?site_id={$site->id}");

        $question = ProductQuestion::firstOrFail();
        $this->assertSame('reviewed', $question->review_status);
        $this->assertSame(['shipping', 'delivery'], $question->tags);
        $this->assertSame('Clear presales shipping question.', $question->analysis_notes);
        $this->assertNotNull($question->reviewed_at);
    }

    public function test_qa_menus_are_created_by_migration(): void
    {
        $this->assertDatabaseHas(config('admin.database.menu_table'), ['title' => '售前问答', 'uri' => 'product-questions']);
        $this->assertDatabaseHas(config('admin.database.menu_table'), ['title' => '站点配置', 'uri' => 'commerce-sites']);
    }

    public function test_replay_questions_are_excluded_from_business_list_and_counts(): void
    {
        $this->actingAs($this->administrator(), 'admin');
        $site = $this->site();
        foreach (['', '__CSI_N8N_REPLAY__'] as $index => $name) {
            ProductQuestion::create([
                'commerce_site_id' => $site->id,
                'external_id' => 120 + $index,
                'synced_at' => now(),
                'raw_payload' => [],
                'sn' => 'QA100',
                'name' => $name,
                'question' => $index === 0 ? 'Real customer question' : 'Leaked replay question',
                'remote_present' => true,
                'reply_status' => 'unanswered',
            ]);
        }

        $this->get('/admin/product-questions?site_id='.$site->id)
            ->assertOk()
            ->assertSee('Real customer question')
            ->assertDontSee('Leaked replay question')
            ->assertSee('<strong>1</strong><span>当前问答</span>', false)
            ->assertSee('<strong>1</strong><span>待回复</span>', false);
    }

    public function test_administrator_can_sync_questions_for_only_the_selected_site(): void
    {
        $this->actingAs($this->administrator(), 'admin');
        $site = $this->site();
        $other = $site->replicate();
        $other->site_key = 'other';
        $other->save();
        Http::fake(['dressafford.test/*' => Http::response([
            'success' => true,
            'data' => [
                'items' => [$this->question()],
                'pagination' => ['current_page' => 1, 'last_page' => 1, 'total' => 1],
            ],
        ])]);

        $this->get('/admin/product-questions?site_id='.$site->id)
            ->assertOk()->assertSee('同步问题')->assertDontSee('同步商品信息');
        $this->postJson('/admin/product-questions/sync', ['site_id' => $site->id])
            ->assertOk()->assertJson(['message' => '问题同步完成：保存 1 条。']);
        $this->assertDatabaseHas('product_questions', ['commerce_site_id' => $site->id, 'external_id' => 120]);
        $this->assertDatabaseMissing('product_questions', ['commerce_site_id' => $other->id]);
        Http::assertSentCount(1);
    }

    public function test_sync_actions_require_a_valid_enabled_site_and_admin_login(): void
    {
        $site = $this->site();
        $site->update(['enabled' => false]);
        foreach (['sync', '120/sync-product'] as $action) {
            $this->post('/admin/product-questions/'.$action, ['site_id' => $site->id])
                ->assertRedirect('/admin/auth/login');
        }
        $this->actingAs($this->administrator(), 'admin');
        foreach (['sync', '120/sync-product'] as $action) {
            $this->postJson('/admin/product-questions/'.$action, [])->assertUnprocessable();
            $this->postJson('/admin/product-questions/'.$action, ['site_id' => 'invalid'])->assertUnprocessable();
            $this->postJson('/admin/product-questions/'.$action, ['site_id' => $site->id])->assertNotFound();
            $this->postJson('/admin/product-questions/'.$action, ['site_id' => 9999])->assertNotFound();
        }
        Http::assertNothingSent();
    }

    public function test_question_sync_failure_is_reported_without_claiming_success(): void
    {
        $this->actingAs($this->administrator(), 'admin');
        $site = $this->site();
        Http::fake(['*' => Http::response(['success' => false, 'code' => 'FORBIDDEN', 'message' => 'Access denied'], 403)]);
        $this->postJson('/admin/product-questions/sync', ['site_id' => $site->id])
            ->assertStatus(502)->assertJson(['message' => 'FORBIDDEN: Access denied']);
        $this->assertSame('failed', $site->fresh()->product_question_sync_status);
    }

    public function test_product_sync_only_refreshes_the_current_questions_product(): void
    {
        $this->actingAs($this->administrator(), 'admin');
        $site = $this->site();
        $sync = app(ProductQuestionSyncService::class);
        $sync->storeQuestion($site, $this->question(['sn' => 'CURRENT']));
        $sync->storeQuestion($site, $this->question(['id' => 121, 'sn' => 'OTHER']));
        $other = $site->replicate();
        $other->site_key = 'other';
        $other->save();
        $sync->storeQuestion($other, $this->question(['sn' => 'OTHER-SITE']));
        Http::fake([
            'dressafford.test/api/admin/products/CURRENT' => Http::response([
                'success' => true, 'data' => ['product' => ['name' => 'Updated dress']],
            ]),
            'dressafford.test/api/admin/products/CURRENT/options' => Http::response([
                'success' => true, 'data' => ['colors' => ['Blue'], 'sizes' => ['S']],
            ]),
        ]);
        $this->get('/admin/product-questions/120?site_id='.$site->id)
            ->assertOk()->assertSee('同步当前商品信息');
        $this->post('/admin/product-questions/120/sync-product', [
            'site_id' => $site->id, 'sn' => 'OTHER',
        ])->assertRedirect('/admin/product-questions/120?site_id='.$site->id);
        Http::assertSentCount(2);
        $this->assertDatabaseHas('commerce_products', [
            'commerce_site_id' => $site->id, 'sn' => 'CURRENT', 'name' => 'Updated dress', 'sync_status' => 'completed',
        ]);
        $this->assertSame(1, CommerceProduct::count());
        $this->get('/admin/product-questions/120?site_id='.$site->id)
            ->assertOk()->assertSee('Updated dress')->assertSee('Blue');
    }

    public function test_product_sync_rejects_missing_deleted_replay_and_empty_sn_questions(): void
    {
        $this->actingAs($this->administrator(), 'admin');
        $site = $this->site();
        $sync = app(ProductQuestionSyncService::class);
        $empty = $sync->storeQuestion($site, $this->question(['sn' => '']));
        $deleted = $sync->storeQuestion($site, $this->question(['id' => 121]));
        $deleted->update(['remote_present' => false]);
        $sync->storeQuestion($site, $this->question(['id' => 122, 'name' => '__CSI_N8N_REPLAY__']));
        $other = $site->replicate();
        $other->site_key = 'other';
        $other->save();
        $sync->storeQuestion($other, $this->question(['id' => 123]));
        foreach ([121, 122, 123, 999] as $id) {
            $this->post('/admin/product-questions/'.$id.'/sync-product', ['site_id' => $site->id])->assertNotFound();
        }
        $this->post('/admin/product-questions/120/sync-product', ['site_id' => $site->id])
            ->assertRedirect('/admin/product-questions/120?site_id='.$site->id);
        $this->assertSame('当前问题没有商品 SN，无法同步。', session('toastr')->first('message'));
        $empty->update(['sn' => '   ']);
        $this->post('/admin/product-questions/120/sync-product', ['site_id' => $site->id])->assertRedirect();
        Http::assertNothingSent();
    }

    public function test_product_sync_failure_returns_to_current_question_and_can_be_retried(): void
    {
        $this->actingAs($this->administrator(), 'admin');
        $site = $this->site();
        app(ProductQuestionSyncService::class)->storeQuestion($site, $this->question());
        $this->mock(ProductCatalogSyncService::class, function ($mock) use ($site): void {
            $mock->shouldReceive('sync')->twice()->withArgs(fn ($selected, $sn) => $selected->is($site) && $sn === 'QA100')
                ->andReturn(
                    ['status' => 'failed', 'product_id' => null, 'error' => 'connection failed'],
                    ['status' => 'completed', 'product_id' => null, 'error' => null],
                );
        });
        $url = '/admin/product-questions/120/sync-product';
        $redirect = '/admin/product-questions/120?site_id='.$site->id;
        $this->post($url, ['site_id' => $site->id])->assertRedirect($redirect);
        $this->assertSame('error', session('toastr')->first('type'));
        $this->post($url, ['site_id' => $site->id])->assertRedirect($redirect);
        $this->assertSame('success', session('toastr')->first('type'));
    }

    public function test_question_close_requires_preview_then_confirms_with_the_same_reason_and_syncs_state(): void
    {
        $this->actingAs($this->administrator(), 'admin');
        $site = $this->site();
        $question = app(ProductQuestionSyncService::class)->storeQuestion($site, $this->question());
        $key = "product_question_close_preview.{$site->id}.120";
        Http::preventStrayRequests();
        Http::fake(['dressafford.test/api/admin/product-questions/120/close' => Http::sequence()
            ->push(['success' => true, 'data' => ['operation' => [
                'confirm_token' => 'close-token', 'confirm_expires_at' => now()->addMinutes(10)->toIso8601String(),
                'changes' => ['status' => ['before' => 1, 'after' => 0], 'close_reason' => ['before' => null, 'after' => 'No reply needed']],
            ]]])
            ->push(['success' => true, 'data' => ['question' => $this->question([
                'status' => 0, 'status_text' => '已关闭', 'needs_reply' => false, 'close_reason' => 'No reply needed',
                'close_operator' => ['source' => 'api', 'closed_at' => now()->toDateTimeString()],
            ])]])]);
        $this->post('/admin/product-questions/120/confirm-close', ['site_id' => $site->id])->assertUnprocessable();
        Http::assertNothingSent();
        $this->get('/admin/product-questions/120?site_id='.$site->id)->assertOk()->assertSee('关闭问题');
        $this->post('/admin/product-questions/120/preview-close', [
            'site_id' => $site->id, 'reason' => 'No reply needed',
        ])->assertRedirect('/admin/product-questions/120?site_id='.$site->id);
        $saved = session($key);
        $this->assertSame('close-token', $saved['confirm_token']);
        $this->assertNotEmpty($saved['idempotency_key']);
        $this->assertSame(1, $question->fresh()->status);
        $this->get('/admin/product-questions/120?site_id='.$site->id)
            ->assertOk()->assertSee('确认关闭差异')->assertSee('No reply needed');
        $this->post('/admin/product-questions/120/confirm-close', [
            'site_id' => $site->id, 'reason' => 'Tampered reason',
        ])->assertRedirect('/admin/product-questions/120?site_id='.$site->id);
        $this->assertNull(session($key));
        $this->assertSame(0, $question->fresh()->status);
        $this->assertFalse($question->fresh()->needs_reply);
        $this->assertSame('No reply needed', $question->fresh()->close_reason);
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH'
            && ($request->data()['preview'] ?? false) === true && $request['reason'] === 'No reply needed');
        Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH'
            && ($request->data()['confirm_token'] ?? null) === 'close-token' && $request['reason'] === 'No reply needed'
            && $request->hasHeader('Idempotency-Key', $saved['idempotency_key']));
        $this->get('/admin/product-questions/120?site_id='.$site->id)
            ->assertOk()->assertSee('已关闭')->assertDontSee('生成关闭 Preview');
        $this->get('/admin/product-questions?site_id='.$site->id.'&reply_status=unanswered')
            ->assertOk()->assertDontSee('When will this ship?');
        $this->get('/admin/product-questions?site_id='.$site->id.'&reply_status=closed')
            ->assertOk()->assertSee('When will this ship?')->assertSee('已关闭');
    }

    public function test_close_rejects_invalid_reason_disabled_sites_and_non_business_questions(): void
    {
        $this->actingAs($this->administrator(), 'admin');
        $site = $this->site();
        $question = app(ProductQuestionSyncService::class)->storeQuestion($site, $this->question());
        foreach ([null, '', '   ', str_repeat('x', 1001)] as $reason) {
            $this->postJson('/admin/product-questions/120/preview-close', ['site_id' => $site->id, 'reason' => $reason])
                ->assertUnprocessable();
        }
        foreach (['preview-close', 'confirm-close'] as $action) {
            $this->postJson('/admin/product-questions/120/'.$action, ['reason' => 'Duplicate'])->assertUnprocessable();
            $this->postJson('/admin/product-questions/999/'.$action, ['site_id' => $site->id, 'reason' => 'Duplicate'])->assertNotFound();
            foreach ([['status' => 0], ['remote_present' => false], ['name' => '__CSI_N8N_REPLAY__']] as $changes) {
                $question->update(['status' => 1, 'remote_present' => true, 'name' => 'Customer', ...$changes]);
                $this->postJson('/admin/product-questions/120/'.$action, ['site_id' => $site->id, 'reason' => 'Duplicate'])->assertNotFound();
            }
        }
        $site->update(['enabled' => false]);
        $this->postJson('/admin/product-questions/120/preview-close', ['site_id' => $site->id, 'reason' => 'Duplicate'])->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_failed_close_keeps_confirmation_and_idempotency_for_retry(): void
    {
        $this->actingAs($this->administrator(), 'admin');
        $site = $this->site();
        app(ProductQuestionSyncService::class)->storeQuestion($site, $this->question());
        $key = "product_question_close_preview.{$site->id}.120";
        $preview = ['payload' => ['reason' => 'Duplicate'], 'confirm_token' => 'close-token', 'idempotency_key' => 'close-retry'];
        session()->put($key, $preview);
        Http::fake(['*' => Http::response(['success' => false, 'code' => 'CONFIRMATION_INVALID', 'message' => 'Target changed'], 409)]);
        $this->from('/admin/product-questions/120?site_id='.$site->id)
            ->post('/admin/product-questions/120/confirm-close', ['site_id' => $site->id])
            ->assertRedirect('/admin/product-questions/120?site_id='.$site->id);
        $this->assertSame($preview, session($key));
        $this->assertSame(1, ProductQuestion::where('external_id', 120)->value('status'));
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Idempotency-Key', 'close-retry'));
    }

    public function test_close_cannot_use_a_reply_or_another_sites_confirmation(): void
    {
        $this->actingAs($this->administrator(), 'admin');
        $site = $this->site();
        app(ProductQuestionSyncService::class)->storeQuestion($site, $this->question());
        session()->put("product_question_preview.{$site->id}.120", ['payload' => ['reason' => 'Reply'], 'confirm_token' => 'reply-token', 'idempotency_key' => 'reply']);
        session()->put('product_question_close_preview.999.120', ['payload' => ['reason' => 'Other site'], 'confirm_token' => 'other-token', 'idempotency_key' => 'other']);
        $this->post('/admin/product-questions/120/confirm-close', ['site_id' => $site->id])->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_qa_image_upload_stages_a_jpeg_without_replying_and_invalidates_old_preview(): void
    {
        $this->actingAs($this->administrator(), 'admin');
        $site = $this->site();
        app(ProductQuestionSyncService::class)->storeQuestion($site, $this->question());
        $key = "product_question_uploaded_images.{$site->id}.120";
        session()->put("product_question_preview.{$site->id}.120", ['confirm_token' => 'old']);
        Http::fake(['*' => Http::response(['success' => true, 'data' => ['image' => [
            'id' => 99, 'path' => 'upload/questions/example.jpg', 'url' => 'https://cdn.example.com/example.jpg',
            'mime' => 'image/jpeg', 'width' => 100, 'height' => 100, 'size' => 1000, 'deduplicated' => false,
        ]]], 201)]);

        $this->postJson('/admin/product-questions/120/images', [
            'site_id' => $site->id,
            'image' => UploadedFile::fake()->image('design.jpg', 100, 100),
            'reason' => 'Design illustration for customer confirmation',
        ])->assertCreated()->assertJsonPath('image.path', 'upload/questions/example.jpg');

        $this->assertSame('upload/questions/example.jpg', session($key)[0]['path']);
        $this->assertNull(session("product_question_preview.{$site->id}.120"));
        $this->assertDatabaseHas('product_questions', ['external_id' => 120, 'answer' => null, 'reply_status' => 'unanswered']);
        $this->assertSame([], ProductQuestion::where('external_id', 120)->firstOrFail()->images);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://dressafford.test/api/admin/product-questions/images'
            && $request->method() === 'POST' && $request->hasFile('image')
            && collect($request->data())->contains(fn (array $part): bool => $part['name'] === 'reason' && $part['contents'] === 'Design illustration for customer confirmation')
            && $request->hasHeader('Authorization', 'Bearer adm_site_token'));
        $this->get("/admin/product-questions/120?site_id={$site->id}")->assertOk()
            ->assertSee('回复图片')->assertSee('upload/questions/example.jpg')->assertSee('qa-image-upload', false);
    }

    public function test_qa_image_upload_rejects_invalid_files_before_calling_site(): void
    {
        $this->actingAs($this->administrator(), 'admin');
        $site = $this->site();
        app(ProductQuestionSyncService::class)->storeQuestion($site, $this->question());
        Http::fake();
        foreach ([UploadedFile::fake()->image('image.png'), UploadedFile::fake()->create('large.jpg', 2049, 'image/jpeg'),
            UploadedFile::fake()->createWithContent('pretend.jpg', 'not an image')] as $image) {
            $this->postJson('/admin/product-questions/120/images', ['site_id' => $site->id, 'image' => $image])
                ->assertUnprocessable()->assertJsonValidationErrors('image');
        }
        Http::assertNothingSent();
    }

    public function test_qa_image_upload_checks_question_scope_and_status(): void
    {
        $this->actingAs($this->administrator(), 'admin');
        $site = $this->site();
        app(ProductQuestionSyncService::class)->storeQuestion($site, $this->question());
        $question = ProductQuestion::where('external_id', 120)->firstOrFail();
        Http::fake();
        foreach ([['remote_present' => false], ['status' => 0], ['name' => '__CSI_N8N_REPLAY__']] as $change) {
            $question->update(array_merge(['remote_present' => true, 'status' => 1, 'name' => 'Customer'], $change));
            $this->postJson('/admin/product-questions/120/images', ['site_id' => $site->id,
                'image' => UploadedFile::fake()->image('design.jpg')])->assertNotFound();
        }
        $this->postJson('/admin/product-questions/999/images', ['site_id' => $site->id,
            'image' => UploadedFile::fake()->image('design.jpg')])->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_qa_image_upload_failure_preserves_existing_preview_and_does_not_stage_an_image(): void
    {
        $this->actingAs($this->administrator(), 'admin');
        $site = $this->site();
        app(ProductQuestionSyncService::class)->storeQuestion($site, $this->question());
        session()->put("product_question_preview.{$site->id}.120", ['confirm_token' => 'keep']);
        Http::fake(['*' => Http::response(['success' => false, 'code' => 'UPLOAD_DISABLED', 'message' => 'Upload unavailable.',
            'request_id' => 'upload-error-1'], 503)]);
        $this->postJson('/admin/product-questions/120/images', ['site_id' => $site->id,
            'image' => UploadedFile::fake()->image('design.jpg')])->assertStatus(502)
            ->assertJsonFragment(['message' => 'UPLOAD_DISABLED: Upload unavailable.（request_id: upload-error-1）']);
        $this->assertNull(session("product_question_uploaded_images.{$site->id}.120"));
        $this->assertSame('keep', session("product_question_preview.{$site->id}.120")['confirm_token']);
        Http::assertSentCount(1);
    }

    public function test_reply_images_are_bound_to_preview_and_confirm_uses_exact_saved_selection(): void
    {
        $this->actingAs($this->administrator(), 'admin');
        $site = $this->site();
        $legacy = ['path' => 'questions/legacy.jpg', 'url' => 'https://cdn.example.com/legacy.jpg'];
        app(ProductQuestionSyncService::class)->storeQuestion($site, $this->question(['images' => [$legacy]]));
        session()->put("product_question_uploaded_images.{$site->id}.120", [
            ['path' => 'upload/questions/design.jpg', 'url' => 'https://cdn.example.com/design.jpg'],
        ]);
        Http::fake(['*' => Http::response(['success' => true, 'data' => ['operation' => ['confirm_token' => 'images-token']]])]);
        $selection = ['questions/legacy.jpg', 'upload/questions/design.jpg'];
        $this->post('/admin/product-questions/120/preview-reply', ['site_id' => $site->id,
            'answer' => 'Please confirm this design illustration.', 'visible' => 0, 'images_present' => 1, 'images' => $selection])
            ->assertSessionHasNoErrors()->assertRedirect();
        $saved = session("product_question_preview.{$site->id}.120");
        $this->assertSame($selection, $saved['payload']['images']);
        $this->assertArrayNotHasKey('images_present', $saved['payload']);
        $this->get("/admin/product-questions/120?site_id={$site->id}")->assertOk()->assertSee('本次回复的图片')
            ->assertSee('https://cdn.example.com/design.jpg');
        $this->post('/admin/product-questions/120/confirm-reply', ['site_id' => $site->id, 'images' => ['tampered.jpg']])->assertRedirect();
        Http::assertSent(fn (Request $request): bool => ($request['confirm_token'] ?? null) === 'images-token'
            && $request['images'] === $selection && $request->hasHeader('Idempotency-Key', $saved['idempotency_key']));
        $this->assertNull(session("product_question_uploaded_images.{$site->id}.120"));
    }

    public function test_reply_rejects_cross_question_and_cross_site_image_paths(): void
    {
        $this->actingAs($this->administrator(), 'admin');
        $site = $this->site();
        app(ProductQuestionSyncService::class)->storeQuestion($site, $this->question());
        session()->put("product_question_uploaded_images.{$site->id}.999", [['path' => 'other-question.jpg']]);
        session()->put('product_question_uploaded_images.999.120', [['path' => 'other-site.jpg']]);
        Http::fake();
        foreach ([['other-question.jpg'], ['other-site.jpg'], ['arbitrary.jpg'], array_fill(0, 11, 'too-many.jpg')] as $images) {
            $this->post('/admin/product-questions/120/preview-reply', ['site_id' => $site->id,
                'answer' => 'Reviewed answer', 'visible' => 0, 'images_present' => 1, 'images' => $images])
                ->assertSessionHasErrors('images');
        }
        Http::assertNothingSent();
    }

    public function test_reply_images_omitted_are_preserved_and_explicit_empty_selection_removes_all(): void
    {
        $this->actingAs($this->administrator(), 'admin');
        $site = $this->site();
        app(ProductQuestionSyncService::class)->storeQuestion($site, $this->question(['images' => [
            ['path' => 'questions/keep.jpg', 'url' => 'https://cdn.example.com/keep.jpg'],
        ]]));
        Http::fake(['*' => Http::response(['success' => true, 'data' => ['operation' => ['confirm_token' => 'token']]])]);
        $payload = ['site_id' => $site->id, 'answer' => 'Reviewed answer', 'visible' => 0];
        $this->post('/admin/product-questions/120/preview-reply', $payload)->assertSessionHasNoErrors();
        $this->assertArrayNotHasKey('images', session("product_question_preview.{$site->id}.120")['payload']);
        $this->post('/admin/product-questions/120/preview-reply', $payload + ['images_present' => 1])->assertSessionHasNoErrors();
        $this->assertSame([], session("product_question_preview.{$site->id}.120")['payload']['images']);
    }

    public function test_qa_image_upload_deduplicates_staging_and_rejects_malformed_upstream_response(): void
    {
        $this->actingAs($this->administrator(), 'admin');
        $site = $this->site();
        app(ProductQuestionSyncService::class)->storeQuestion($site, $this->question());
        $key = "product_question_uploaded_images.{$site->id}.120";
        $image = ['path' => 'upload/questions/same.jpg', 'url' => 'https://cdn.example.com/same.jpg', 'deduplicated' => true];
        session()->put($key, [$image]);
        Http::fakeSequence()->push(['success' => true, 'data' => ['image' => $image]])
            ->push(['success' => true, 'data' => ['image' => ['path' => 'bad.jpg', 'url' => 'javascript:alert(1)']]]);
        $this->postJson('/admin/product-questions/120/images', ['site_id' => $site->id,
            'image' => UploadedFile::fake()->image('design.jpeg')])->assertCreated();
        $this->assertCount(1, session($key));
        $this->postJson('/admin/product-questions/120/images', ['site_id' => $site->id,
            'image' => UploadedFile::fake()->image('other.jpg')])->assertStatus(502);
        $this->assertSame([$image], session($key));
    }

    public function test_qa_image_upload_enforces_session_limit_and_disabled_sites(): void
    {
        $this->actingAs($this->administrator(), 'admin');
        $site = $this->site();
        app(ProductQuestionSyncService::class)->storeQuestion($site, $this->question());
        session()->put("product_question_uploaded_images.{$site->id}.120", array_map(fn (int $i): array => [
            'path' => "upload/questions/{$i}.jpg", 'url' => "https://cdn.example.com/{$i}.jpg",
        ], range(1, 10)));
        Http::fake();
        $this->postJson('/admin/product-questions/120/images', ['site_id' => $site->id,
            'image' => UploadedFile::fake()->image('design.jpg')])->assertUnprocessable();
        $site->update(['enabled' => false]);
        $this->postJson('/admin/product-questions/120/images', ['site_id' => $site->id,
            'image' => UploadedFile::fake()->image('design.jpg')])->assertNotFound();
        Http::assertNothingSent();
    }

    private function administrator(): Administrator
    {
        $administrator = Administrator::create([
            'username' => 'qa-admin-test',
            'password' => Hash::make('secret'),
            'name' => 'QA Admin Test',
        ]);
        $administrator->roles()->attach(Role::where('slug', 'administrator')->firstOrFail());

        return $administrator;
    }

    private function site(): CommerceSite
    {
        return CommerceSite::create([
            'name' => 'DressAfford',
            'site_key' => 'dressafford',
            'admin_api_url' => 'https://dressafford.test/api/admin',
            'api_token' => 'adm_site_token',
            'enabled' => true,
        ]);
    }

    /** @return array<string, mixed> */
    private function question(array $overrides = []): array
    {
        return array_replace([
            'id' => 120,
            'sn' => 'QA100',
            'product' => ['name' => 'Blue Dress'],
            'name' => 'Customer',
            'email' => 'customer@example.com',
            'type' => 1,
            'type_text' => 'User question',
            'question' => 'When will this ship?',
            'answer' => null,
            'reply_status' => 'unanswered',
            'needs_reply' => true,
            'visible' => false,
            'notice_status' => 0,
            'notice_status_text' => 'Waiting',
            'images' => [],
            'helpful' => 0,
            'created_at' => '2026-10-14 12:00:00',
            'updated_at' => '2026-10-14 13:00:00',
        ], $overrides);
    }
}
