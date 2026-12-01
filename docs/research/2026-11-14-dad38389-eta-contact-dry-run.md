# dad20261113-38389：客户用期早于 ETA 的首轮邮件模拟

日期：2026-11-14。最初范围为真实数据读取与离线模拟；用户随后确认第 4 版标题及正文，并明确授权“本订单可以执行流程了”。已完成 Gmail CLI 真实发送；用户进一步确认 Console 实际预览后，发送记录及等待客户状态也已写回并核验。本单首轮已完成，等待客户回复，继续保持订单阻断。

## 执行更新：Gmail 首信已发送

- 发送前重新核对订单、全部沟通事项、Gmail 账号和最新往来。订单仍已付款、待处理、未发货；用期和 ETA 仍为 12 月 5 日／12 月 8 日；沟通单仍 service、version 1，没有同事的新操作。
- HelpDesk 同时按订单号及客户 requester 邮箱搜索四个目录。订单查询仍只有三条系统自抄送；客户 requester 查询四个目录均为零。Gmail 全文件夹查询也没有相关往来。
- 按用户批准的第 4 版，以 Alex 署名，从 `support@dressafford-service.com` 单次发送，无 CC/BCC、无附件。
- 北京时间 **2026-11-14 09:33:05**，Gmail 接受发送；消息 ID 和线程 ID 均为 **1a1d7afce107063f**。
- 回读验证 SENT 标签、实际发件人与订单收件人、Reply-To、最终主题、正文、自定义标识与正文摘要全部匹配。Gmail 的接受发送及 SENT 回查不等于客户已收件或已读。
- 没有新建 HelpDesk 工单，没有发送第二封邮件，没有放行、取消或退款。客户回复仍交 HelpDesk 接续。

### Console 发送记录预览与确认写回

`PATCH /api/admin/customer-contacts/29`，preview=true。服务端允许执行；请求 ID `req_4d78664a-38f3-4c9e-b8f5-f00efd180162`。

- 状态 service → customer（等待客户）。
- 记录人 系统 → nosun-agent。
- 保留原备注，追加下方已发送记录。
- released_at 仍为空，order.blocked 仍为 true；不修改订单或商品，不解除阻断。

```text
[nosun-agent] 客户用期2026-12-05，当前预计送达2026-12-08；已通过Gmail CLI以Alex发送首轮确认邮件，说明订单暂停，提供接受当前预计时间继续或取消全额退款选项。已回查SENT及正文一致；Gmail消息1a1d7afce107063f，线程1a1d7afce107063f。等待客户回复，保持阻断。
```

预览后先回读确认回滚，并向用户展示实际变更；用户回复“确认”后才提交 Confirm。执行前再次核对最新订单、沟通事项、HelpDesk 和 Gmail 往来，未发现同事改动或客户新回复。使用原有效确认令牌及稳定幂等键，仅提交一次编辑。

北京时间 **2026-11-14 09:40:10** 写回成功，09:40:14 完成回读核验：

- 沟通单 29 状态为 customer（等待客户），记录人 nosun-agent，version=2。
- 内部备注保留原内容，追加文字与用户审核的预览一致。
- released_at 仍为空，order.blocked=true，订单继续暂停。
- 审计历史新增 edit 记录 **127**，after 状态、记录人及邮件编号与本次操作匹配。
- Confirm 请求 ID：`req_3386185a-7df5-4c66-bf90-9f527faf5429`。

未重发邮件，未新建 HelpDesk 工单，未执行放行、取消、退款或生产推进。

以下保留事实分析、已发送正文及初始离线模拟记录。

这是对之前 ETA 暂缓范围的一次明确单例模拟，不代表开放全量 ETA 自动处理。继续采用半自动审核约定，对外署名 Alex，内部记录人 nosun-agent。

2026-11-14 用户补充并确认：待处理／待确认代表未进入生产，可取消并全额退款；spam 中相关记录是系统抄送给自己的自动邮件；本首封邮件正文确认后走 Gmail CLI。随后用户要求参考 DorrisWedding 的友好语气，并统一标题为 `Important Update About Your Order {订单号}`。第 4 版正文沿用第 3 版，只调整标题；经用户授权后已按此版实际发送。

## 模拟与发信前核对的事实

| 字段 | 结果 |
| --- | --- |
| 环境 | Seawave Console 生产端，DressAfford，sid 35 |
| 订单 | dad20261113-38389，oid 188380 |
| 客户称呼 | Dana；没有婚礼用途证据，使用 event，不称 wedding |
| 商品 | 377507，White，14 码，数量 1 |
| 客户用期 | 2026-12-05 |
| 当前预计到货 | 2026-12-08，晚于用期 3 天 |
| 付款、发货 | 已付款，未发货；订单状态待处理 |
| 沟通事项 | 29 / C01，customer_date_before_eta，service，version 1 |
| 分配阻断 | 未放行，order.blocked=true；blocks_production=false |
| 历史 | 一条首次付款自动创建记录，未看到人工修改 |
| 生产阶段 | 按用户确认的订单状态口径，待处理＝未进入生产；工单的泛化“生产中”文字不作为本单已投产的证据 |

订单 `time.estimated_delivery_date` 为空；本次 ETA 取自 `time.arrival_time` 的日期，并由沟通事项原始备注及付款通知正文交叉验证为 12 月 8 日。不能把空字段解释成“没有 ETA”，也不能将到货日期改写成发货日期。

Trade 已先核对 list_sites，业务读取明确 site=sw。订单读取请求 ID：`req_f7679926-be4e-417d-be10-c5795cb5ddc2`。沟通事项和工单通过项目的 Seawave 只读适配器读取，未访问 MyDorris。

## 沟通来源核查与发送目标

HelpDesk 按订单号实时搜索 tickets、archive、spam、trash 四个目录，结果分别为 0、0、3、0，各查询均完整返回。三条均在 spam，是下单、订单摘要、付款通知等自动邮件。其 requester 均与订单客户邮箱不同；其中两条本地也有缓存，第三条付款通知通过实时搜索补齐。

用户已确认这些通知是系统抄送给自己的自动邮件。虽然事件中标为 author_type=client，也不能视为客户主动来信或客服已经完成 ETA 沟通。付款通知早期文案、待付款通知与当前实时付款状态可能不同，当前订单接口确认已付款。

Gmail 按当前品牌账号在全部文件夹搜索订单号及客户近十天往来，结果为 0，查询完整。零结果不能替代 HelpDesk 的正向通知证据，也不能证明其他渠道没有任何邮件。

本次没有发现可直接沿用、requester 与订单客户一致的 HelpDesk 客户工单。因此：

- 不向上述自动通知工单追加公开回复，避免发给错误收件人。
- 预览收件人绑定订单客户邮箱；无 CC、无附件。
- 按用户指定，本首封邮件正文确认后使用 Gmail CLI，不新建 HelpDesk 工单。发件账号为 `support@dressafford-service.com`，对外署名 Alex；收件人固定为订单客户邮箱。
- 发送前使用 getProfile 核对实际 Gmail 品牌账号，并重新核查订单状态、日期及最新沟通；冻结获批正文后仅单次发送，回读 SENT、实际收发件地址、主题、正文和邮件／线程 ID。结果未知时只读对账，不盲目重发。
- 后续客户回复仍通过 HelpDesk 接续，遵循与同事协作及人工审核流程。

## 模板选择

参考的两封 DorrisWedding 邮件体现不同业务事实：

1. **客户用期早于当前 ETA。** 告知两个日期、无法保证赶上用期，询问继续或取消。
2. **已经确认的制作延期。** 只有存在原计划、已核实延期事实、新发货日期及运输依据，才说明计划变化及可提供的处理选项。

本单选择第一种，不虚构“订单量大”“手工复杂”“优先制作”“发货后五天到达”等原因或承诺。没有更早到货已获确认的证据，因此写无法保证 12 月 5 日到货，不断言所有加急方案都不可行。

用户已明确补齐生产状态解释：订单待处理／待确认就是未进入生产，可取消并全额退款。因此本单邮件提供明确的“取消并全额退款”选项，替换第 1 版保守的退款细节待核实措辞。发送前确认仍处于适用状态；实际取消与退款仍需客户选择及操作授权，不因提供该选项而直接执行。邮件不报价金额，避免把商品金额与实付金额混淆。

## 客户邮件正文（第 4 版，已按批准内容发送）

Subject: **Important Update About Your Order dad20261113-38389**

```text
Hi Dana,

Thank you for choosing DressAfford for your dress! We really appreciate your order.

We’re reaching out about the delivery timing for your order dad20261113-38389. We understand you need your dress by December 5, 2026, while the current estimated arrival date is December 8, 2026. We’re sorry that this timing may not fit your plans. At the moment, we’re unable to guarantee arrival by December 5.

Your order is temporarily on hold while we check what works best for you.

If you’re happy to continue based on the current estimated arrival date, we’d be pleased to proceed with your order. If the timing doesn’t suit your needs, we completely understand. You’re also welcome to cancel and receive a full refund, as your order has not entered production.

Whatever you decide, we’re here to help. Please reply to let us know your preference, and feel free to ask if there’s anything you’d like us to clarify.

Warm regards,
Alex
Customer Service
DressAfford
```

没有把该礼服或白色推断为婚纱，没有声称客户曾主动询问，也没有引用前例的名字、日期、金额或签名。

第 4 版正文摘要记录在私有 `mail-preview.json` 的 content_sha256 中，与本文正文逐字核对；正文与第 3 版相同。旧版预览保留为历史证据，不代表对新版的发送授权。

## 模拟处理流程与十个分支

以下为真实发送前的离线模拟记录；当时实单停在 **draft_ready / awaiting_human_review**。表内发送结果与客户回复全部为合成事件，用于走查规则；没有把合成发送或回复写入 Console。当前真实执行结果以本文开头的执行更新为准。

| 合成场景 | 模拟结果 |
| --- | --- |
| 人工批准邮件，模拟发送并核验成功 | 等待客户；计划追加内部记录并将事项 service 转 customer，不放行 |
| 发送结果未知 | 只读对账，不重发，不虚记成功 |
| 客户明确接受 12 月 8 日预计到货，知悉晚于 12 月 5 日用期 | 复核最新事实，准备对应事项放行及完成记录实际预览，等待人工批准 |
| 仅回复 Yes，无法区分继续与取消 | 澄清选项，不放行 |
| 客户仍要求 12 月 5 日前收到 | 人工核查制作与运输可行性，不承诺提前、不放行 |
| 客户要求取消 | 复核仍处于待处理／待确认等适用状态，走全额取消退款预览与人工授权，不执行放行，不直接退款 |
| 48 小时无回复 | 保持阻断，提醒人工跟进；不套用多件原始两件无回复规则 |
| 同事已处理或新增有效操作 | 撤下旧待执行意图，不重复发送、放行或覆盖备注 |
| 客户接受后 ETA 又变化 | 就新日期再次确认，不使用旧日期的接受意见放行 |
| 仍有其他未解决阻断 | 核查其他事项，不声称整单已解除；不借本项解锁其他原因 |

离线执行十个合成场景断言全部通过；这只验证本次规则走查，不是生产分类器、AI 意图识别或真实 Preview/Confirm 链路测试。

## 实际发送后的记录与放行约束

发送核验成功后，保留沟通单原有内部备注，追加日期、ETA、Gmail 实际邮件／线程 ID 和发送核验结果，记录人 nosun-agent，状态转 customer。已取得实际 Console 编辑预览，经用户明确确认后提交并完成回读核验；执行结果见本文开头。

客户明确接受当前日期后，重新核对客户消息、最新 ETA、所有事项及同事操作，展示服务端放行与完成记录预览。实际授权后才 Confirm，再核对 released_at、order.blocked、沟通状态及审计历史。放行不等于已分配或投产。

客户选择取消时另走取消与退款核验，不能把客户选择理解为 Agent 已取消或退款。无人回复不自动放行。

## 初始模拟输出与实际执行证据

- 私有目录：`storage/app/private/research/eta-dad38389-20261114/`。
- 冻结文件：`order.json`、`snapshot.json`、`helpdesk-live.json`、`gmail.json`、`mail-preview.json`、`dry-run-report.json`，权限 0600，目录 0700；不提交真实客户邮箱或原始通知邮件。
- 初始模拟报告中的副作用均为 0，保留为历史结果；后续真实执行为邮件发送 1、HelpDesk 工单创建 0、Console 编辑预览 1、Confirm 1。
- 实际执行另保存 `mail-approved.json`、`gmail-first-contact-send.json`、`gmail-send-response.json`、`gmail-send-readback.json`、`console-sent-note-preview.json`、`console-note-user-approval.json`、`console-note-confirm.json`、确认响应、回读及审计历史等证据；原始 MIME 也位于同一私有目录。没有向文档复制客户邮箱或确认令牌。
- 未开启扫描、自动发送、超时执行或 n8n 工作流，未取消、退款或放行订单。

来源：Seawave 当前订单及沟通历史、HelpDesk 当前列表与工单详情、Gmail 只读查询、[DressAfford 取消政策](https://www.dressafford.com/article/cancellation-policy.html)、[HelpDesk 官方接口文档](https://api.helpdesk.com/docs)。
