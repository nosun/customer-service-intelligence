<?php

namespace App\Admin\Controllers;

use App\Http\Controllers\Controller;
use App\Models\CommerceProduct;
use App\Models\CommerceSite;
use App\Models\ProductQuestion;
use App\Models\ProductQuestionAgentRun;
use App\Models\ProductQuestionAnalysis;
use App\Models\ProductQuestionDraftFeedback;
use App\Models\ProductQuestionDraftRequest;
use App\Services\N8n\N8nDraftWorkflowClient;
use App\Services\N8n\WorkflowRegistry;
use App\Services\ProductQuestions\Codex\Workflow;
use App\Services\ProductQuestions\N8nProductQuestionDraftService;
use App\Services\ProductQuestions\ProductQuestionDraftFeedbackRecorder;
use App\Services\ProductQuestions\ProductQuestionDraftInput;
use App\Services\ProductQuestions\ProductQuestionFactContract;
use App\Services\TradeManager\ProductCatalogSyncService;
use App\Services\TradeManager\ProductQuestionClient;
use App\Services\TradeManager\ProductQuestionSyncService;
use App\Services\TradeManager\TradeManagerApiException;
use App\Services\Work\ProductQuestionWorkItemManager;
use Encore\Admin\Facades\Admin;
use Encore\Admin\Layout\Content;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

class ProductQuestionController extends Controller
{
    public function index(Request $request, Content $content): Content
    {
        $sites = CommerceSite::query()->where('enabled', true)->orderBy('name')->get();
        $site = $this->selectedSite($request, $sites);
        $query = ProductQuestion::query()->withoutReplay()->with('analysis')->where('remote_present', true);
        $site ? $query->where('commerce_site_id', $site->id) : $query->whereRaw('1 = 0');
        $this->applyFilters($query, $request);
        $questions = $query->orderByDesc('external_id')->paginate(50)->withQueryString();

        return $content
            ->title('售前问答')
            ->description('本地同步、分析与远程回复')
            ->body(view('admin.product-questions.index', [
                'sites' => $sites,
                'site' => $site,
                'questions' => $questions,
                'filters' => $request->query(),
                'counts' => $site ? $this->counts($site) : [],
            ]));
    }

    public function syncQuestions(Request $request, ProductQuestionSyncService $sync): JsonResponse
    {
        $data = $request->validate(['site_id' => ['required', 'integer']]);
        $site = CommerceSite::query()->where('enabled', true)->findOrFail($data['site_id']);

        try {
            $result = $sync->sync($site);

            return response()->json(['message' => "问题同步完成：保存 {$result['records_saved']} 条。"]);
        } catch (Throwable $exception) {
            return response()->json(['message' => $this->message($exception)], 502);
        }
    }

    public function syncProduct(Request $request, int $questionId, ProductCatalogSyncService $sync): RedirectResponse
    {
        $data = $request->validate(['site_id' => ['required', 'integer']]);
        $site = CommerceSite::query()->where('enabled', true)->findOrFail($data['site_id']);
        $question = ProductQuestion::query()->withoutReplay()
            ->where('commerce_site_id', $site->id)
            ->where('external_id', $questionId)
            ->where('remote_present', true)
            ->firstOrFail();
        $sn = trim((string) $question->sn);
        if ($sn === '') {
            admin_toastr('当前问题没有商品 SN，无法同步。', 'warning');
        } else {
            $result = $sync->sync($site, $sn);
            if ($result['status'] === 'completed') {
                admin_toastr('当前商品信息同步完成。', 'success');
            } else {
                admin_toastr('当前商品同步失败，请检查站点连接后重试。', 'error');
            }
        }

        return redirect(admin_url("product-questions/{$questionId}?site_id={$site->id}"));
    }

    public function show(
        Request $request,
        int $questionId,
        Content $content,
    ): Content {
        $site = CommerceSite::query()->where('enabled', true)->findOrFail($request->integer('site_id'));
        $question = ProductQuestion::query()->with('analysis')
            ->where('commerce_site_id', $site->id)
            ->where('external_id', $questionId)
            ->firstOrFail();
        $question->draftRequests()
            ->when(config('qa_codex.engine') === 'codex', fn ($query) => $query->whereRaw('1 = 0'))
            ->whereIn('status', ['queued', 'running'])
            ->where('updated_at', '<', now()->subMinutes(10))
            ->each(fn (ProductQuestionDraftRequest $draftRequest) => $draftRequest->update([
                'status' => 'failed',
                'error_message' => 'n8n Draft 工作流超过 10 分钟未完成，请检查 Execution 后重试。',
                'finished_at' => now(),
            ]));
        $draft = $question->drafts()->latest('id')->first();
        $draftRequest = $question->draftRequests()->latest('id')->first();
        $agentRun = config('qa_codex.engine') === 'codex' ? $question->agentRuns()->latest('created_at')->first() : null;
        if (config('qa_codex.engine') === 'codex') {
            $draftRequest = null;
        }
        $uploadedImages = session($this->imageUploadKey($site, $questionId), []);
        $preview = session($this->previewKey($site, $questionId));
        $closePreview = session($this->closePreviewKey($site, $questionId));
        $productSnapshot = CommerceProduct::query()
            ->where('commerce_site_id', $site->id)
            ->where('sn', $question->sn)
            ->first();

        return $content
            ->title('问答 #'.$questionId)
            ->description($site->name)
            ->body(view('admin.product-questions.show', compact('site', 'question', 'preview', 'closePreview', 'productSnapshot', 'draft', 'draftRequest', 'agentRun', 'uploadedImages')));
    }

    public function saveGuidance(Request $request, int $questionId): RedirectResponse
    {
        $validated = $request->validate([
            'site_id' => ['required', 'integer'],
            'draft_guidance' => ['present', 'nullable', 'string', 'max:10000'],
        ]);
        $site = CommerceSite::query()->where('enabled', true)->findOrFail($validated['site_id']);
        $question = ProductQuestion::query()
            ->where('commerce_site_id', $site->id)
            ->where('external_id', $questionId)
            ->firstOrFail();
        $this->updateGuidance($question, $validated['draft_guidance']);
        admin_toastr('指导补充已保存，下次生成时使用。', 'success');

        return redirect(admin_url("product-questions/{$questionId}?site_id={$site->id}"));
    }

    private function updateGuidance(ProductQuestion $question, ?string $text): void
    {
        $text = trim((string) $text);
        $text = $text === '' ? null : $text;
        if ($question->draft_guidance === $text) {
            return;
        }
        $question->update([
            'draft_guidance' => $text,
            'draft_guidance_updated_by' => Admin::user()->id,
            'draft_guidance_updated_at' => now(),
        ]);
    }

    public function generateDraft(
        Request $request,
        int $questionId,
        N8nDraftWorkflowClient $n8n,
        ProductQuestionDraftInput $draftInput,
        WorkflowRegistry $workflows,
        ProductQuestionWorkItemManager $workItems,
    ): RedirectResponse {
        $validated = $request->validate([
            'site_id' => ['required', 'integer'],
            'force' => ['sometimes', 'boolean'],
            'draft_guidance' => ['sometimes', 'nullable', 'string', 'max:10000'],
        ]);
        $site = CommerceSite::query()->where('enabled', true)->findOrFail($request->integer('site_id'));
        $question = ProductQuestion::query()
            ->where('commerce_site_id', $site->id)
            ->where('external_id', $questionId)
            ->firstOrFail();
        if (! $question->remote_present || (int) $question->status !== 1 || $question->reply_status !== 'unanswered') {
            admin_toastr('只有仍在线、开放且尚未回复的问题可以生成 Draft。', 'warning');

            return back();
        }
        if (array_key_exists('draft_guidance', $validated)) {
            $this->updateGuidance($question, $validated['draft_guidance']);
        }
        if (config('qa_codex.engine') === 'codex') {
            try {
                $run = app(Workflow::class)->enqueue($question->fresh(), (bool) ($validated['force'] ?? false));
                admin_toastr('Codex 调查任务：'.$run->status.'。试运行仅保存草稿，仍由人工最终发布。', 'success');
            } catch (Throwable $exception) {
                admin_toastr($this->message($exception), 'error');
            }

            return redirect(admin_url("product-questions/{$questionId}?site_id={$site->id}"));
        }
        try {
            $workflows->active(N8nProductQuestionDraftService::WORKFLOW_KEY, N8nProductQuestionDraftService::defaultWorkflowVersion());
        } catch (Throwable $exception) {
            admin_toastr($this->message($exception), 'error');

            return back();
        }
        $input = $draftInput->capture($question);
        $force = (bool) ($validated['force'] ?? false);
        $reusable = $question->draftRequests()
            ->where('status', 'completed')
            ->where('workflow_key', N8nProductQuestionDraftService::WORKFLOW_KEY)
            ->where('workflow_version', N8nProductQuestionDraftService::defaultWorkflowVersion())
            ->where('input_hash', $input['hash'])
            ->whereNotNull('product_question_draft_id')
            ->latest('id')
            ->first();
        if (! $force && $reusable !== null) {
            $reusedRequest = ProductQuestionDraftRequest::create([
                'request_id' => (string) Str::uuid(),
                'product_question_id' => $question->id,
                'product_question_draft_id' => $reusable->product_question_draft_id,
                'workflow_key' => N8nProductQuestionDraftService::WORKFLOW_KEY,
                'workflow_version' => N8nProductQuestionDraftService::defaultWorkflowVersion(),
                'input_hash' => $input['hash'],
                'input_snapshot' => $input['snapshot'],
                'reused_from_request_id' => $reusable->id,
                'status' => 'completed',
                'finished_at' => now(),
            ]);
            $workItems->attach($reusedRequest);
            admin_toastr('问题、指导补充、商品、Policy 和工作流输入均未变化，已复用现有 Draft。', 'info');

            return redirect(admin_url("product-questions/{$questionId}?site_id={$site->id}"));
        }
        $active = $question->draftRequests()
            ->whereIn('status', ['queued', 'running'])
            ->where('created_at', '>=', now()->subMinutes(15))
            ->latest('id')
            ->first();
        if ($active !== null) {
            admin_toastr('该问题已有正在运行的 n8n Draft 请求，请等待完成。', 'warning');

            return back();
        }
        $draftRequest = ProductQuestionDraftRequest::create([
            'request_id' => (string) Str::uuid(),
            'product_question_id' => $question->id,
            'workflow_key' => N8nProductQuestionDraftService::WORKFLOW_KEY,
            'workflow_version' => N8nProductQuestionDraftService::defaultWorkflowVersion(),
            'input_hash' => $input['hash'],
            'input_snapshot' => $input['snapshot'],
            'force_regeneration' => $force,
            'status' => 'queued',
        ]);
        $workItems->attach($draftRequest);
        try {
            $n8n->trigger($draftRequest);
            admin_toastr('n8n Draft 工作流已进入队列；页面会自动刷新状态。', 'success');
        } catch (Throwable $exception) {
            $draftRequest->update([
                'status' => 'failed',
                'error_message' => mb_substr($exception->getMessage(), 0, 5000),
                'finished_at' => now(),
            ]);
            admin_toastr('无法启动 n8n Draft 工作流：'.$this->message($exception), 'error');
        }

        return redirect(admin_url("product-questions/{$questionId}?site_id={$site->id}"));
    }

    public function uploadImage(Request $request, int $questionId, ProductQuestionClient $client): JsonResponse
    {
        $data = $request->validate([
            'site_id' => ['required', 'integer'],
            'image' => ['bail', 'required', 'file', 'image', 'mimes:jpg,jpeg', 'max:2048', 'dimensions:min_width=1,min_height=1'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);
        $site = CommerceSite::query()->where('enabled', true)->findOrFail($data['site_id']);
        ProductQuestion::query()->withoutReplay()->where('commerce_site_id', $site->id)
            ->where('external_id', $questionId)->where('remote_present', true)->where('status', 1)->firstOrFail();
        $key = $this->imageUploadKey($site, $questionId);
        $images = session($key, []);
        if (count($images) >= 10) {
            return response()->json(['message' => '当前会话中本题最多上传 10 张图片。'], 422);
        }

        try {
            $image = $client->uploadImage($site, $request->file('image'),
                trim((string) ($data['reason'] ?? '')) ?: "CSI product question #{$questionId} reply illustration");
        } catch (Throwable $exception) {
            return response()->json(['message' => $this->message($exception)], 502);
        }
        $images = collect($images)->push($image)->unique('path')->values()->all();
        session()->put($key, $images);
        session()->forget($this->previewKey($site, $questionId));

        return response()->json(['image' => $image, 'message' => '图片已上传，尚未绑定或发布；请重新生成 Preview。'], 201);
    }

    public function previewReply(
        Request $request,
        int $questionId,
        ProductQuestionClient $client,
        ProductQuestionDraftFeedbackRecorder $feedback,
    ): RedirectResponse {
        $site = CommerceSite::query()->where('enabled', true)->findOrFail($request->integer('site_id'));
        $question = ProductQuestion::query()->with('analysis')
            ->where('commerce_site_id', $site->id)
            ->where('external_id', $questionId)
            ->firstOrFail();
        $payload = $request->validate([
            'answer' => ['required', 'string', 'max:100000'],
            'images_present' => ['sometimes', Rule::in(['1', 1])],
            'images' => ['sometimes', 'array', 'max:10'],
            'images.*' => ['required', 'string', 'max:2048', 'distinct'],
            'visible' => ['required', Rule::in(['0', '1', 0, 1])],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);
        if (isset($payload['images_present']) || array_key_exists('images', $payload)) {
            $paths = $payload['images'] ?? [];
            $allowed = collect($question->images ?? [])->merge(session($this->imageUploadKey($site, $questionId), []))
                ->pluck('path')->filter()->all();
            if (array_diff($paths, $allowed) !== []) {
                return back()->withErrors(['images' => '图片必须来自本题已有附件或当前会话中本题的上传记录，请重新上传。'])->withInput();
            }
            $payload['images'] = array_values($paths);
        }
        unset($payload['images_present']);
        $payload['visible'] = (int) $payload['visible'];
        $payload['reason'] = trim((string) ($payload['reason'] ?? ''))
            ?: "CSI reviewed product question reply #{$questionId}";
        // Editors decide visibility; AI draft flags remain available for review.
        $latestDraft = $question->drafts()->latest('id')->first();
        $contract = app(ProductQuestionFactContract::class);
        $intents = array_merge((array) ($latestDraft?->intents ?? []), array_filter([$question->analysis?->intent_key]));
        if ($payload['visible'] === 1 && (
            $contract->requiresPrivateReply($intents)
            || in_array('private_order_lookup', $latestDraft?->missing_facts ?? [], true)
            || $contract->containsPrivateIdentifier($payload['answer'], $question->email)
        )) {
            return back()->withErrors(['visible' => '该问题涉及私密订单事实，或回复包含客户邮箱、订单标识，必须使用隐藏回复。'])->withInput();
        }

        try {
            $result = $client->previewReply($site, $questionId, $payload);
        } catch (Throwable $exception) {
            admin_toastr($this->message($exception), 'error');

            return back()->withInput();
        }

        session()->put($this->previewKey($site, $questionId), [
            'payload' => $payload,
            'confirm_token' => data_get($result, 'operation.confirm_token'),
            'confirm_expires_at' => data_get($result, 'operation.confirm_expires_at'),
            'changes' => data_get($result, 'operation.changes', []),
            'notification' => data_get($result, 'notification', []),
            'idempotency_key' => (string) Str::uuid(),
            'draft_feedback_id' => $feedback->recordPreview(
                $question,
                $latestDraft,
                $payload['answer'],
                $payload['visible'] === 1,
                $payload['reason'],
                Admin::user()->id,
            )->id,
        ]);
        admin_toastr('Preview 已生成；请核对差异后确认。', 'success');

        return redirect(admin_url("product-questions/{$questionId}?site_id={$site->id}"));
    }

    public function confirmReply(
        Request $request,
        int $questionId,
        ProductQuestionClient $client,
        ProductQuestionSyncService $sync,
    ): RedirectResponse {
        $site = CommerceSite::query()->where('enabled', true)->findOrFail($request->integer('site_id'));
        $key = $this->previewKey($site, $questionId);
        $preview = session($key);
        abort_unless(
            is_array($preview)
                && is_array($preview['payload'] ?? null)
                && is_string($preview['confirm_token'] ?? null)
                && is_string($preview['idempotency_key'] ?? null),
            422,
            '请先执行 Preview。',
        );

        try {
            $result = $client->confirmReply(
                $site,
                $questionId,
                $preview['payload'],
                $preview['confirm_token'],
                $preview['idempotency_key'],
            );
        } catch (Throwable $exception) {
            admin_toastr($this->message($exception).'；如需重试，将继续复用原幂等键。', 'error');

            return back();
        }

        if (is_array($result['question'] ?? null)) {
            $sync->storeQuestion($site, $result['question']);
        }
        if (is_numeric($preview['draft_feedback_id'] ?? null)) {
            ProductQuestionDraftFeedback::query()
                ->whereKey((int) $preview['draft_feedback_id'])
                ->update(['status' => 'confirmed', 'confirmed_at' => now()]);
            $confirmed = ProductQuestionDraftFeedback::find((int) $preview['draft_feedback_id']);
            if ($confirmed?->product_question_draft_id !== null) {
                ProductQuestionAgentRun::where('product_question_id', $confirmed->product_question_id)
                    ->where('product_question_draft_id', $confirmed->product_question_draft_id)
                    ->update(['status' => 'published_by_human']);
            }
        }
        session()->forget([$key, $this->imageUploadKey($site, $questionId)]);
        $notification = data_get($result, 'notification.status');
        admin_toastr('回复已提交'.($notification ? "，通知状态：{$notification}" : '').'。', 'success');

        return redirect(admin_url("product-questions/{$questionId}?site_id={$site->id}"));
    }

    public function previewClose(Request $request, int $questionId, ProductQuestionClient $client): RedirectResponse
    {
        $data = $request->validate(['site_id' => ['required', 'integer'], 'reason' => ['required', 'string', 'max:1000']]);
        $site = CommerceSite::query()->where('enabled', true)->findOrFail($data['site_id']);
        ProductQuestion::query()->withoutReplay()->where('commerce_site_id', $site->id)
            ->where('external_id', $questionId)->where('remote_present', true)->where('status', 1)->firstOrFail();
        $reason = trim($data['reason']);
        try {
            $result = $client->previewClose($site, $questionId, $reason);
        } catch (Throwable $exception) {
            admin_toastr($this->message($exception), 'error');

            return back()->withInput();
        }
        session()->put($this->closePreviewKey($site, $questionId), [
            'payload' => ['reason' => $reason],
            'confirm_token' => data_get($result, 'operation.confirm_token'),
            'confirm_expires_at' => data_get($result, 'operation.confirm_expires_at'),
            'changes' => data_get($result, 'operation.changes', []),
            'idempotency_key' => (string) Str::uuid(),
        ]);
        admin_toastr('关闭 Preview 已生成；请核对原因和状态后确认。', 'success');

        return redirect(admin_url("product-questions/{$questionId}?site_id={$site->id}"));
    }

    public function confirmClose(Request $request, int $questionId, ProductQuestionClient $client, ProductQuestionSyncService $sync): RedirectResponse
    {
        $data = $request->validate(['site_id' => ['required', 'integer']]);
        $site = CommerceSite::query()->where('enabled', true)->findOrFail($data['site_id']);
        ProductQuestion::query()->withoutReplay()->where('commerce_site_id', $site->id)
            ->where('external_id', $questionId)->where('remote_present', true)->where('status', 1)->firstOrFail();
        $key = $this->closePreviewKey($site, $questionId);
        $preview = session($key);
        abort_unless(is_array($preview)
            && is_string(data_get($preview, 'payload.reason')) && trim($preview['payload']['reason']) !== ''
            && is_string($preview['confirm_token'] ?? null) && is_string($preview['idempotency_key'] ?? null),
            422, '请先生成关闭 Preview。');
        try {
            $result = $client->confirmClose($site, $questionId, $preview['payload']['reason'], $preview['confirm_token'], $preview['idempotency_key']);
        } catch (Throwable $exception) {
            admin_toastr($this->message($exception).'；重试将复用原幂等键，如状态已变化请重新生成关闭 Preview。', 'error');

            return back();
        }
        if (is_array($result['question'] ?? null)) {
            $sync->storeQuestion($site, $result['question']);
        }
        session()->forget([$key, $this->previewKey($site, $questionId)]);
        admin_toastr('问题已关闭。', 'success');

        return redirect(admin_url("product-questions/{$questionId}?site_id={$site->id}"));
    }

    public function review(Request $request, int $questionId): RedirectResponse
    {
        $site = CommerceSite::query()->where('enabled', true)->findOrFail($request->integer('site_id'));
        $question = ProductQuestion::query()
            ->where('commerce_site_id', $site->id)
            ->where('external_id', $questionId)
            ->firstOrFail();
        $data = $request->validate([
            'review_status' => ['required', Rule::in(['unreviewed', 'reviewing', 'reviewed', 'ignored'])],
            'analysis_notes' => ['nullable', 'string', 'max:10000'],
            'tags' => ['nullable', 'string', 'max:2000'],
        ]);
        $tags = collect(preg_split('/[,，\n]+/u', (string) ($data['tags'] ?? '')))
            ->map(fn (string $tag) => trim($tag))
            ->filter()
            ->unique()
            ->values()
            ->all();
        $question->update([
            'review_status' => $data['review_status'],
            'analysis_notes' => trim((string) ($data['analysis_notes'] ?? '')) ?: null,
            'tags' => $tags,
            'reviewed_by' => Admin::user()->id,
            'reviewed_at' => now(),
        ]);
        admin_toastr('问答分析记录已保存。', 'success');

        return back();
    }

    public function reviewAnalysis(Request $request, int $questionId): RedirectResponse
    {
        $site = CommerceSite::query()->where('enabled', true)->findOrFail($request->integer('site_id'));
        $question = ProductQuestion::query()
            ->where('commerce_site_id', $site->id)
            ->where('external_id', $questionId)
            ->firstOrFail();
        $analysis = $question->analysis()->firstOrFail();
        $validator = Validator::make($request->all(), [
            'primary_category' => ['required', Rule::in(array_keys(ProductQuestionAnalysis::CATEGORIES))],
            'secondary_categories' => ['nullable', 'array'],
            'secondary_categories.*' => [Rule::in(array_keys(ProductQuestionAnalysis::CATEGORIES))],
            'customer_intent' => ['required', 'string', 'max:2000'],
            'question_scope' => ['required', Rule::in(array_keys(ProductQuestionAnalysis::SCOPES))],
            'answerability' => ['required', Rule::in(array_keys(ProductQuestionAnalysis::ANSWERABILITY))],
            'risk_level' => ['required', Rule::in(array_keys(ProductQuestionAnalysis::RISKS))],
            'required_facts' => ['nullable', 'string', 'max:10000'],
            'missing_facts' => ['nullable', 'string', 'max:10000'],
            'response_moves' => ['nullable', 'array'],
            'response_moves.*' => [Rule::in(array_keys(ProductQuestionAnalysis::RESPONSE_MOVES))],
            'reply_pattern' => ['required', Rule::in(array_keys(ProductQuestionAnalysis::REPLY_PATTERNS))],
            'answer_summary' => ['nullable', 'string', 'max:10000'],
            'analysis_summary' => ['required', 'string', 'max:10000'],
            'assessment_relevance' => ['required', Rule::in(['good', 'partial', 'poor', 'not_applicable'])],
            'assessment_completeness' => ['required', Rule::in(['good', 'partial', 'poor', 'not_applicable'])],
            'assessment_clarity' => ['required', Rule::in(['good', 'partial', 'poor', 'not_applicable'])],
            'assessment_consistency' => ['required', Rule::in(['good', 'partial', 'poor', 'not_applicable'])],
            'assessment_policy_safety' => ['required', Rule::in(['good', 'partial', 'poor', 'not_applicable'])],
            'assessment_strengths' => ['nullable', 'string', 'max:10000'],
            'assessment_gaps' => ['nullable', 'string', 'max:10000'],
            'assessment_risky_claims' => ['nullable', 'string', 'max:10000'],
            'automation_recommendation' => ['required', Rule::in(array_keys(ProductQuestionAnalysis::AUTOMATION))],
            'review_status' => ['required', Rule::in(['confirmed', 'corrected', 'rejected'])],
            'review_notes' => ['nullable', 'string', 'max:10000'],
        ]);
        $validator->after(function ($validator) use ($request): void {
            if ($request->input('automation_recommendation') !== 'auto_candidate') {
                return;
            }
            if (
                $request->input('risk_level') !== 'low'
                || $request->input('answerability') !== 'direct'
                || $this->lines($request->input('missing_facts')) !== []
                || $request->input('assessment_policy_safety') === 'poor'
                || $this->lines($request->input('assessment_risky_claims')) !== []
            ) {
                $validator->errors()->add('automation_recommendation', '自动化候选仅允许低风险、可直接回答、事实完整且无风险表述的记录。');
            }
        });
        $data = $validator->validate();
        $secondary = array_values(array_diff(array_unique($data['secondary_categories'] ?? []), [$data['primary_category']]));
        $assessment = [
            'relevance' => $data['assessment_relevance'],
            'completeness' => $data['assessment_completeness'],
            'clarity' => $data['assessment_clarity'],
            'consistency' => $data['assessment_consistency'],
            'policy_safety' => $data['assessment_policy_safety'],
            'strengths' => $this->lines($data['assessment_strengths'] ?? null),
            'gaps' => $this->lines($data['assessment_gaps'] ?? null),
            'prohibited_or_risky_claims' => $this->lines($data['assessment_risky_claims'] ?? null),
        ];
        $analysis->update([
            'primary_category' => $data['primary_category'],
            'secondary_categories' => $secondary,
            'customer_intent' => trim($data['customer_intent']),
            'question_scope' => $data['question_scope'],
            'answerability' => $data['answerability'],
            'risk_level' => $data['risk_level'],
            'required_facts' => $this->lines($data['required_facts'] ?? null),
            'missing_facts' => $this->lines($data['missing_facts'] ?? null),
            'response_moves' => array_values(array_unique($data['response_moves'] ?? [])),
            'reply_pattern' => $data['reply_pattern'],
            'answer_summary' => trim((string) ($data['answer_summary'] ?? '')) ?: null,
            'answer_assessment' => $assessment,
            'automation_recommendation' => $data['automation_recommendation'],
            'analysis_summary' => trim($data['analysis_summary']),
            'review_status' => $data['review_status'],
            'review_notes' => trim((string) ($data['review_notes'] ?? '')) ?: null,
            'reviewed_by' => Admin::user()->id,
            'reviewed_at' => now(),
        ]);
        admin_toastr('AI 分析审核结果已保存。', 'success');

        return back();
    }

    private function applyFilters(Builder $query, Request $request): void
    {
        if ($request->query('reply_status') === 'closed') {
            $query->where('status', 0);
        } elseif ($request->query('reply_status') === 'unanswered') {
            $query->where('status', 1);
        }
        foreach (['reply_status', 'review_status', 'reply_source'] as $field) {
            if ($request->filled($field) && ! ($field === 'reply_status' && $request->query($field) === 'closed')) {
                $query->where($field, $request->query($field));
            }
        }
        if ($request->filled('analysis_review_status') && $request->query('analysis_review_status') !== 'missing') {
            $query->whereHas('analysis', fn (Builder $analysis) => $analysis->where('review_status', $request->query('analysis_review_status')));
        }
        foreach (['primary_category', 'risk_level', 'automation_recommendation', 'answer_source', 'work_queue'] as $field) {
            if ($request->filled($field)) {
                $query->whereHas('analysis', fn (Builder $analysis) => $analysis->where($field, $request->query($field)));
            }
        }
        if ($request->filled('intent_key')) {
            $query->whereHas('analysis', fn (Builder $analysis) => $analysis->where('intent_key', trim((string) $request->query('intent_key'))));
        }
        if ($request->query('analysis_review_status') === 'missing') {
            $query->whereDoesntHave('analysis');
        }
        foreach (['visible', 'type'] as $field) {
            if ($request->filled($field)) {
                $query->where($field, $request->integer($field));
            }
        }
        if ($request->filled('status')) {
            $query->where('status', $request->integer('status'));
        }
        if ($request->filled('sn')) {
            $query->where('sn', trim((string) $request->query('sn')));
        }
        if ($request->filled('email')) {
            $query->where('email', 'like', '%'.trim((string) $request->query('email')).'%');
        }
        if ($request->filled('keyword')) {
            $keyword = trim((string) $request->query('keyword'));
            $query->where(function (Builder $query) use ($keyword): void {
                $query->where('question', 'like', "%{$keyword}%")
                    ->orWhere('answer', 'like', "%{$keyword}%")
                    ->orWhere('sn', 'like', "%{$keyword}%")
                    ->orWhere('product->name', 'like', "%{$keyword}%")
                    ->orWhere('name', 'like', "%{$keyword}%")
                    ->orWhere('email', 'like', "%{$keyword}%");
            });
        }
    }

    /** @return array<string, int> */
    private function counts(CommerceSite $site): array
    {
        $query = ProductQuestion::query()->withoutReplay()
            ->where('commerce_site_id', $site->id)
            ->where('remote_present', true);

        return [
            'all' => (clone $query)->count(),
            'unanswered' => (clone $query)->where('status', 1)->where('reply_status', 'unanswered')->count(),
            'unreviewed' => (clone $query)->where('review_status', 'unreviewed')->count(),
            'reviewed' => (clone $query)->where('review_status', 'reviewed')->count(),
            'ai_analyzed' => (clone $query)->whereHas('analysis')->count(),
            'ai_pending' => (clone $query)->whereHas('analysis', fn (Builder $analysis) => $analysis->where('review_status', 'candidate'))->count(),
        ];
    }

    private function selectedSite(Request $request, $sites): ?CommerceSite
    {
        if ($sites->isEmpty()) {
            return null;
        }

        return $request->filled('site_id')
            ? ($sites->firstWhere('id', $request->integer('site_id')) ?? $sites->first())
            : $sites->first();
    }

    private function imageUploadKey(CommerceSite $site, int $questionId): string
    {
        return "product_question_uploaded_images.{$site->id}.{$questionId}";
    }

    private function previewKey(CommerceSite $site, int $questionId): string
    {
        return "product_question_preview.{$site->id}.{$questionId}";
    }

    private function closePreviewKey(CommerceSite $site, int $questionId): string
    {
        return "product_question_close_preview.{$site->id}.{$questionId}";
    }

    private function message(Throwable $exception): string
    {
        if ($exception instanceof TradeManagerApiException) {
            $suffix = $exception->requestId ? "（request_id: {$exception->requestId}）" : '';

            return "{$exception->errorCode}: {$exception->getMessage()}{$suffix}";
        }

        report($exception);

        return '无法连接站点 Admin API，请检查站点地址、Token 和网络。';
    }

    /** @return list<string> */
    private function lines(mixed $value): array
    {
        return collect(preg_split('/[\r\n]+/u', (string) $value))
            ->map(fn (string $item): string => trim($item))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }
}
