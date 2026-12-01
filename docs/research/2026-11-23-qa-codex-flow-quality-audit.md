# 商品问答 Codex 流程效果核查

核查时间：2026-11-23 12:05（Asia/Shanghai）。用户要求先检查，不改进。本轮未修改业务代码、提示词、配置、调度或客户问答，未启动新的模型回放或业务同步。检查期间既有 worker 继续运行，运行状态可能变化。

## 结论及证据边界

用户关于“加上流程后回复又变得生硬、容易卡住”的观察有具体证据支持。商品问答已切换为 Codex CLI 调查管线，没有发现本轮新草稿仍由 n8n 生成的证据；问题出在新管线的任务上下文、意图理解、审核状态和修订衔接。

已确认三处实现问题：修订证据与校验要求不一致；复核同时发现业务缺口和正文错误时，正文错误没有进入修订；任何 technical_issues 都阻止 answerable，包含与最终结论无关的图片读取失败。

内容层面观察到：以内部核查用语直接面向客户；把客户的穿着和遮盖需求过早解释为结构改造；审核的 pass 对自然、有用的回复缺少区分能力。这些观察来自有限真实案例，尚不能给出总体退化比例，也不能断言所有待业务确认都是误拦截。

## 核查范围

- 原会话 `01a1d8ba-6b23-7590-87fa-e6e4a76c81aa` 的后期对话和最终汇报。
- 当前 Codex Workflow、Runner、Contract、Evidence、Tools，调查和复核提示词。
- 当前本地业务库中 DressAfford 问答及 Agent Run / Draft 的有界只读查询。
- `storage/app/private/qa-codex/` 中已有候选、复核、失败、运行时和证据记录。
- 原 #970 运行事件中保存的官方图片；从已有事件提取后人工查看，没有重新访问站点。
- 当前 systemd 状态和既有运行日志。

原会话最后几次直接交流，以及 worker 的运行记录，均标注 `gpt-6.1-sol / high`。模型名称和推理档位一致，不能用“换成较弱模型”解释这组对照；这不等于证明服务商内部实际路由完全一致。

## 已确认的问题

### 1. 文字修订丢失证据上下文，正常修订变成执行失败

位置：`app/Services/ProductQuestions/Codex/Workflow.php:98`、`:113`、`:116`；`Contract.php:136`。

每轮开始会备份并清空调查/复核证据。第二轮 investigator 是新的临时会话，只收到旧 candidate 和 review issues，却被要求“using the original evidence”。旧 candidate 中的 evidence_refs 并没有作为当前轮证据重新提供；Contract 又要求当前 ledger 含成功的 read_case、read_product 和 list_policies。

真实案例：DressAfford #966，run `2f06c0cfcf819424c3c55158d862fc7d`。

- 第一轮 reviewer 仅要求把生硬语法 `both of the shown Gold version` 改为 `both show the Gold (As Shown) version`。
- 第二轮 investigator 已完成该修改，复用了原 evidence_refs，没有重新查工具。
- 当前轮 ledger 为空，程序以 `Required independent investigation reads are missing.` 失败，没有进入第二轮 reviewer。
- 后续 worker 在恢复轮重新完整调查，最终才生成 Draft 596。

本轮对保留 candidate 执行现有 Contract 的只读校验：空 ledger 复现相同错误；提供归档的原始 ledger 后通过。无需调用模型即可确认是证据生命周期与修订契约不一致。

### 2. “业务待确认”让已发现的正文错误跳过修订

位置：`Workflow.php:113`、`:131`、`:144`。

只有 verdict 为 `revise` 才进入修订。reviewer 一旦返回 `needs_business_evidence`，即使 checks 中已有 factual_accuracy、language_equivalence、source_consistency=false，也立即结束循环，原 candidate 正文直接保存为 blocked Draft。

真实案例：DressAfford #970，run `22e1555c09519d59df46387722e5e280`，Draft 594。

- reviewer 已指出正面图片可见前身系带，而中文写“系带位于后背”过于绝对。
- reviewer 已指出中英文语义不一致，普通增加遮盖不应重复转客服，需求澄清与生产审批应分开。
- verdict 为 needs_business_evidence，程序没有修正上述正文问题。
- 页面最终保存的是原先那段有问题的客户回复，加三条存在语义重叠的业务确认问题。array_unique 只能去除完全相同的字符串。

因此“复核发现问题”和“用户得到已修好的草稿”在当前流程中并不等价。该草稿是 blocked，没有证据显示被自动发送。

### 3. 无关技术失败可以阻止已有依据的答案

位置：`Contract.php:68`，以及 `Workflow.php:129`。

真实案例：DressAfford #969，run `561148bfdc8f99419c08e6ef807e3279` 首轮。

- 本轮 input 已带有当前个案指导，候选能够明确答复 Blush 所需面料不可用。
- investigator 同时记录“第二张图片读取失败，第一张成功”。
- disposition=answerable，但 technical_issues 非空，Contract 立即以 `Answerable candidate has unresolved requirements.` 拒绝，未进入 reviewer。
- 既有 worker 后续恢复轮重查后通过，11:59 左右保存 Draft 597；后续通过不能抹去首轮误阻止的证据。

本轮用归档首轮 candidate 和原 ledger 执行 Contract，再次复现上述拒绝。没有证据表明首轮缺失图片是判断人工指导中面料供应结论所必需。

## 回复质量与调查方式的差异

### #970：先套入修改分类，未充分理解客户想遮盖哪里

客户原问：

> Can the skirt sit above the belly button and can the front of the corset be pulled tighter for modesty?

已有官方正面图可见两件式设计、中间露肤区域和前身交叉系带。客户至少可能在问提高裙子穿着位置、缩小前身系带间隙以增加遮盖。候选却直接把前者判为改变腰线，把后者引向提高领口或改变结构。

这没有先解决“现有穿法/现有调节”与“需要生产修改”的区别，也没有先解释图片上客户正在指的前身开口。把客户诉求转写成制造术语后，后续审核也沿着同一个分类讨论。

另外，属性写“后背系带”与图片显示“前身也有系带”本身不必然矛盾；Back Style 描述后背，并不排除前身设计。reviewer 将两者称为 discrepancy，扩大了需要业务确认的范围。

图片能支持可见设计观察，不能证明实际可调范围、身体适配或某种改法一定能做。本核查不为 #970 下新的制作结论；确认需求是否存在，应建立在正确理解所问部位和目标之后。

### #966：小问题被扩展成内部证据说明和无关选项

客户只问其他颜色照片。早期 candidate 加入样卡面料、US$0.01 和运费等说明；最终 Draft 596 仍有“verified photos”、两张图的颜色、可选颜色枚举和效果差异。

reviewer 给自然度等项目全 true。实际人工发布正文缩短为两句：当前 listing 没有其他颜色照片，请在商品页选择颜色。

这说明自然度审核的 pass 不代表正文已达到用户需要的简洁程度。人工发布可观察到文字改动，但不能据此自动推断全部改动动机或普遍接受率。

### #967：内部不确定性被直接写进客户回复

Draft 595 开头为 `The current listing does not confirm ... as sold`，随后出现 `ordinary shoulder/strap adjustment` 等内部分类措辞，再展开无肩带、缩短和调整位置等方案。

原款可调/可拆是否已有依据，确实应谨慎区分；问题是当前回复把核查过程直接交给客户，没把“已知什么、未知什么、客户下一步是什么”写成清楚自然的售前回答。reviewer 仍给全部检查 true。

### #968：存在新流程成功的对照

早期 replay `2105f2bf078a23684c4c270041e8b98b` 因公开页与图片读取失败，产生无法解决冲突的回复，reviewer 还把技术访问问题转为业务确认。

后续 replay `d160a5f13d088dd51866bbb373e4e8e9` 成功读取同款当前公开资料与图片后，明确答复拉链后背与 corset-style bodice 的区别，复核通过。

所以不能概括为 Codex 进入流程后一定写不好；工具可靠性和提供给每阶段的上下文会直接改变结果。

## 为什么与直接在原会话交流不同

Runner 明确使用 ephemeral、新临时目录、忽略用户配置和规则、关闭项目文档读取，仅开放八个按题限定的只读工具。Tools.read_case 返回原问题、站点、input_hash 和本题 operator_guidance，不含原会话里此前的解释、用户修订和示例。

按题隔离和限制写权限有其作用；当前问题在于原会话中帮助理解业务的上下文没有被等价表达在每题任务中。调查与复核主要围绕大段政策和边界重新判断，同时直接输出严格 schema；用户觉得自然、有帮助的样例并未作为当前工具的独立输入提供。

这是代码层面的输入差异，尚未用控制变量实验量化其独立影响。不能据此建议简单开放全部权限，也不能把所有内容问题都归于 JSON 输出。

## 验证及下一步边界

- 执行相关现有测试：25 tests / 244 assertions 通过。
- Codex 专项测试将 binary 替换为 `tests/fixtures/agents/qa-codex.py`。它验证协议、状态和权限等程序行为，不能证明真实模型回复自然或语义正确。
- 直接复现了 #966 修订 ledger 问题和 #969 无关图片失败的 Contract 拒绝。
- #970 无修订的行为由实际 candidate、review、数据库 Draft 和 Workflow 分支共同确认。
- 未运行新的真实模型对照，未变更后台草稿、政策、发布流程或调度。

后续若开展改进，应先用这些保留样本验证修订、正文质量与业务确认能各自完成，再比较客户意图理解和成稿质量。本轮只留下诊断，不实施修改。
