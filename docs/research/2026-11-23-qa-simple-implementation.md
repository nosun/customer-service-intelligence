# 商品问答简化实施与回放

2026-11-23；版本 `qa-codex-simple-v2`。本次按用户“现在的流程过于臃肿，需要简化”调整商品问答链路。

## 最终行为

- 每题一个 Codex 会话，负责理解原问、按需查资料、拟回复和自行改好。删除独立 reviewer 提示、模型复核调用和跨会话修订循环。
- 已明确的本题工厂/人工确认直接用于成稿；商品、政策、图片按实际缺口读取，不再强制读全政策目录或重复确认同一制作能力。
- 输出保留正文、中文对照、必要分类、实际引用和具体待确认事项；去掉逐诉求答复单元、风险分数和重复政策 ID，实际读取的政策由程序记录。
- 非必要读取失败留在工具日志和提示中，不使有充分依据的答案整体失败。关键技术问题仍单独处理，真正业务缺口仍交人工。
- 站点/题目身份、私密信息、来源引用、新鲜度、并发锁和现有 Preview/Confirm 保留。所有生成仍为人工最终发布，自动发布候选标志固定 false。
- 新 review.json 仅是程序校验记录，明确 independently_reviewed=false，不冒充独立模型复核或人工通过。旧运行与已发布正文保留。

主要实现：`app/Services/ProductQuestions/Codex/Workflow.php`、`Contract.php`、`resources/agents/qa-codex/investigate.md`。真实回放与队列共用 investigate 方法。

## 真实模型回放

使用既有生产只读客户端获取原问题和当前商品，模型以 csi 用户和原 gpt-6.1-sol / high 配置运行。#967/#969/#970 的本题指导来自本会话已经明确的工厂/人工结论，通过回放专用 guidance-file 注入，没有把预期英文正文作为回放参数，也没有改写数据库指导或已发布回复。

| 问题 | 人工指导 | 工具调用 | 模型会话 | 耗时 | 结果 |
|---|---|---:|---:|---:|---|
| dressafford:967 | 本题已确认结论 | 1 | 1 | 51.3 秒 | answerable |
| dressafford:969 | 本题已确认结论 | 1 | 1 | 45.0 秒 | answerable |
| dressafford:970 | 本题已确认结论 | 1 | 1 | 106.9 秒 | answerable |
| dressafford:968 | 无回放覆盖 | 5 | 1 | 73.0 秒 | answerable |

### dressafford:967

Yes! The straps are adjustable, so you can adjust the length for a more comfortable fit.

可以的！这款礼服的肩带可以调节，您可以调整长度，让穿着更舒适。

证据：`storage/app/private/qa-codex/c9a97c879377aa51492d39727ac796d8/`；实际工具：`read_case`。

### dressafford:969

We're sorry, but we're currently unable to make this dress because the required fabric is unavailable. We hope you'll find another style you love on our website!

很抱歉，由于目前缺少所需面料，我们暂时无法制作这款礼服。希望您能在我们的网站上找到其他心仪的款式！

证据：`storage/app/private/qa-codex/720fe3a3f4285ddbaed007316877e627/`；实际工具：`read_case`。

### dressafford:970

Yes! We can accommodate both requests. When placing your order, please add this to the Order Notes: “Please position the skirt waistband above my belly button and tighten the front of the corset for more coverage.”

可以的！这两项需求我们都可以满足。下单时，请在订单备注（Order Notes）中写明：“请将裙子腰头设在肚脐以上，并将束身衣前部收紧，以增加遮盖。”

证据：`storage/app/private/qa-codex/503ea49ac1b89e5fec9a860a1ff7b09e/`；实际工具：`read_case`。

### dressafford:968

This dress has a zipper back, as shown in the photos. The corset-style bodice has structured boning, but no lace-up closure—sorry for the confusion!

这款婚纱采用图片所示的背部拉链设计。上身是带有支撑骨条的束身式设计，但不是绑带闭合，抱歉给您造成困惑！

证据：`storage/app/private/qa-codex/24980b8cb16e0fc0adf8033329867b98/`；实际工具：`read_case`、`read_product`、`read_image`、`read_public_product`、`read_image`。

前三题均仅读取本题确认后直接成稿，没有再次要求工厂审批或泛化转客服。#968 则实际读取商品、公开页与正反图片，明确区分拉链后背与束身式上身。四题均为只读 replay，未生成标准业务 Draft、未重新发布、未再次通知客户。

这是针对已知问题的回归，提示词也使用了已认可回复风格的示例；不能作为未知新增问题的总体通过率或无偏性能评估。耗时仅为本批观察。

## 程序验证

- 相关 PHPUnit：69 tests / 606 assertions 通过；其中 Codex 专项 17 tests / 164 assertions。
- 回归覆盖单会话、无需重复查政策的明确人工确认、非必要读取失败、关键技术失败、错误输入/伪造引用、隐私/工具范围、回放指导不回写业务记录及原有同步/发布入口。
- 调度器 Python：2 tests 通过。
- 相关 PHP Pint、MCP PHP lint、git diff --check 通过。
- 实际应用加载 engine=codex、version=qa-codex-simple-v2；两项既有 timer active，检查时无 queued/running 问答任务。CLI worker 每次启动读取当前代码，无需变更服务参数。

未调整模型、认证、业务发布权限或其他 n8n/Ticket 流程。后续以真实新增问题的人工修改量和实际可用性评估质量。

运行规范见 [Codex 简化试运行手册](../runbooks/product-question-codex-trial.md)；此前问题基线见 [效果核查](2026-11-23-qa-codex-flow-quality-audit.md)。
