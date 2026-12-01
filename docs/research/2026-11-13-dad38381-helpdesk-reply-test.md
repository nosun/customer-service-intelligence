# dad20261113-38381：HelpDesk 客户确认后的回复测试

日期：2026-11-13。范围仅 Seawave / DressAfford。

## 2026-11-14 收尾：同事已处理，撤下待执行预览

用户确认整体流程可行，并告知同事已处理该沟通单。本轮以用户反馈作为人工接手依据，未再次向生产系统核验最终放行、状态或记录人，也不将同事的操作记为 Agent 执行结果。

- 已发送的 Alex 回复保留为测试结果。
- 此前放行与完成记录两份预览在本地标记为 `superseded_by_colleague`，不再提交 Confirm；未覆写同事备注、状态或记录人。
- 该标记只撤下本地待执行意图，不代表调用了远端撤销接口；原始预览响应仍作为历史证据保存。
- 后续采用[多件确认半自动运行约定](../runbooks/seawave-multi-dress-assisted-operation.md)。本次对流程的认可不视为开启无人值守发送或放行的授权。

以下为 11 月 13 日测试与预览时的历史记录，不是当前待执行清单。

## 用户确认的操作约定

- 后续本流程对外回复使用 **Alex**。本次核对 API 凭据绑定的真实 HelpDesk Agent 也是 Alex；不修改其他客服身份或账号设置。
- Console 内部记录人仍为 **nosun-agent**，与对外署名区分。
- 客户明确确认两件均保留后，回复客户，并办理对应多件事项放行；不继续等待 48 小时。
- Console 写入遵循用户提供的 AGENTS.md：展示实际服务端预览并获得授权后才能 Confirm。
- 本次是用户授权的一单实发验证，未开启常驻自动回复、超时放行或 MyDorris 写入。

## 已完成：真实公开回复

订单 `dad20261113-38381`，HelpDesk 原工单 `9YBQY0`，本地会话 ID `13643`。

客户已回复明确保留两件。发送前重新读取远端工单，核对订单客户、原主题、无抄送、消息水位，以及没有其他客服的新回复。

北京时间 **2026-11-13 21:05:24**，向原工单追加一条公开回复，作者 **Alex**，事件 ID **3**。接口返回 HTTP 200；再次读取远端，确认正文、作者及公开属性匹配，消息级与工单级发送状态均为 **sent**。这证明 HelpDesk 记录为已发送，不等于客户已收到或已阅读。

仅发送一次 PATCH，无自动重试。未请求更改工单分配或状态，回读状态仍为 open，分配未变化。

正文：

```text
Hi Laura,

Thank you for confirming that you would like to keep both dresses in order dad20261113-38381:

- Item 363378 — As picture, Size 8
- Item 370676 — As picture, Size 8

We’ve received your confirmation to keep both items. If you have any questions, please feel free to reply to this email.

Warm regards,
Alex
DressAfford Customer Service
```

官方接口依据：https://api.helpdesk.com/docs

- `GET /v1/tickets/{ticketID}`：读取工单与事件。
- `GET /v1/agents`：核对当前凭据对应的 Agent。
- `PATCH /v1/tickets/{ticketID}`：仅提交 `message.text` 和 `isPrivate=false`。

## 历史记录：Console 实际预览；未提交，现已撤下

重新核对：Seawave 生产端，sid 35，oid 188369，沟通单 27（C01），source=multi_dress，version=1。两件有效礼服、已付款、未取消、未发货，没有其他有效阻断事项。

### 放行预览

`POST /api/admin/customer-contacts/27/release`，`preview=true`。

服务端返回 `allowed=true`，请求 ID `req_52ac0918-e50a-4783-bf79-bdb7fccd6840`。

- `released_at`：空 → 写入放行时间。
- `order.blocked`：true → false。
- `order.status`：仍为 0；该接口不自动分配，不代表已投产。
- `blocks_assignment` 字段本身仍为 true；应结合 `released_at` 与整单 `order.blocked` 判断实际阻断，不能只读该布尔字段。

### 完成记录预览

`PATCH /api/admin/customer-contacts/27`，`preview=true`。

服务端返回 `allowed=true`，请求 ID `req_b46a7835-4248-4aa1-b52f-9d1f90fbb34e`。

- `status`：customer → done。
- `recorder`：系统 → nosun-agent。
- `internal_note`：空 → 以下记录。

```text
[nosun-agent] 客户于2026-11-13确认两件礼服均保留：363378、370676，均为8码，原颜色及数量不变。已于2026-11-13通过HelpDesk工单9YBQY0以Alex公开回复确认（消息3，发送状态sent）。按客户明确确认办理本项多件沟通放行，无商品修改。
```

预览后再次读取确认回滚：状态仍 customer、version=1、released_at 为空、内部备注为空、记录人为系统。因此截至本文记录时间，**邮件已发送，Console 尚未放行或写入完成记录**。

## 原定执行与核验步骤（本单已由同事处理，不再执行）

1. 再读 HelpDesk 最新消息及 Console 整单、全部事项、商品范围，遇到新增客户要求、人工改动或其他阻断时暂停并重新展示变更。
2. 先确认放行，再基于放行后的最新事实生成完成记录预览，核对实际业务字段变更与用户审核内容一致；过期或失效的确认令牌不能复用，不能绕过 Preview/Confirm。
3. 使用各操作独立、稳定的幂等键。结果不明确时先回读及核对 histories，不盲目重试。
4. 验证 released_at、order.blocked、完成状态、内部备注、记录人及审计历史；订单分配和投产只报告源系统已证实的结果。

客户邮箱、原始响应、确认令牌和发送凭据不写入本文；原始证据仅保存到 storage/app/private/research，目录权限 0700、文件权限 0600。
