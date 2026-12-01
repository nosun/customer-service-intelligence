<?php

use App\Models\KnowledgeArticle;
use App\Services\Knowledge\KnowledgeResolver;
use App\Services\ProductQuestions\KnowledgeArticleVersionPublisher;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            $article = KnowledgeArticle::firstOrCreate(['key' => 'qa_dressafford_raise_neckline'], [
                'title' => 'DressAfford 领口改高与订单备注',
                'knowledge_type' => 'policy', 'status' => 'verified', 'site_key' => 'dressafford',
                'automation_tier' => 'draft_sensitive', 'version' => 1,
                'applicability' => '适用于 DressAfford 礼服售前咨询中的领口适当改高；不涵盖领口降低、改变领型或其他结构改造。',
                'required_facts' => ['当前商品类型和结构', '客户要求的具体修改内容'],
                'policy_rules' => [
                    '领口适当改高一般可以，回复应直接说明支持，不需要每次另行转客服确认常规可行性。',
                    '客户须在下单时将领口改高的具体要求写入订单 comment（Order Notes）。',
                    '客户指定改高幅度时，备注应写清数值和计量单位；未指定时不猜测幅度，也不要求在公开问答中提交身体测量数据。',
                    '若当前商品结构或客户提出的大幅改动与常规领口改高存在明确冲突，应就该特殊要求另行核实，不能无条件承诺。',
                    '本规则不确认附加费、制作周期或退换资格，相关结论只能来自独立的当前事实和已验证政策。',
                ],
                'decision_tree' => [],
                'reply_strategy' => ['直接回答常规领口改高可以，并提示下单填写 Order Notes；不重复转邮件核实已获支持的常规要求。'],
                'reply_templates' => [],
                'action_steps' => ['核对是否为领口适当改高', '直接说明支持并要求在 Order Notes 记录具体修改'],
                'prohibited_claims' => ['不得将领口改高规则扩展为任意领口或其他结构修改均可', '不得自行承诺免费或不影响制作周期'],
                'escalation_rules' => ['存在明确结构冲突、大幅改造或独立未确认要求时，仅核实相应特殊要求'],
                'source_notes' => '用户于 2026-10-27 根据 DressAfford #906 确认领口改高一般可以，并明确授权固化为后续规则。',
                'reviewed_at' => now(),
            ]);
            app(KnowledgeResolver::class)->bind($article, 'product_question', 'request_change_neckline', 'draft', 150);
            $article->versions()->firstOrCreate(['version' => $article->version], [
                'status' => 'published',
                'snapshot' => app(KnowledgeArticleVersionPublisher::class)->snapshot($article),
                'change_summary' => '按用户确认固化 DressAfford 常规领口改高及下单备注规则。',
                'reviewed_at' => $article->reviewed_at,
                'published_at' => now(),
            ]);
        });
    }

    public function down(): void
    {
        // Published business rules retain their version history; use a new reviewed version to revert.
    }
};
