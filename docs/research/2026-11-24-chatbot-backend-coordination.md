# Nov24 ChatBot 建单优先：Ubuntu 后端协商

状态：2026-11-24，Ubuntu 已完成入口核查、隔离原型及测试。本文供 Mac Codex 接续浏览器实施，末尾列明实际交付和未接通项。用户已授权本 Session 协商与独立实现/测试；未授权公开入口、隧道、扩大权限、部署或向真实客户发消息。

## 先给 Mac 的实施结论

1. **当前没有核实到 ChatBot 云端可调用的 CSI 安全公网 HTTPS webhook。** 已启用的 CSI Nginx 只配置 `csi.test`、`n8n.csi.test`；应用内部 n8n 入口是 `127.0.0.1:8086`，n8n 是 `127.0.0.1:5678`。`csi.test` 在 Ubuntu 系统解析亦未成功，Mac hosts 指向 LAN 不等于云端可达。监听 `0.0.0.0:443` 不证明公网路由、公开 DNS 或可信 TLS 已成立。不能把 n8n 内部接口当作云端 webhook。
2. **既有 `HelpDeskClient` 只实现 GET 列表/分页，没有建单、更新、核查单张或幂等提交实现。** 它的通用请求有自动 retry，不能复用为非幂等 POST。现有 HelpDesk PAT 历史只验证读取，本轮不扩大其权限、不做真实写入。
3. **Mac 可以继续修窄匹配、退款可见组件、导引文案与旧承诺；完整“可取消/更正的统一收集 + 原问题复用 + 防重复 + 同 Ticket 补充”不能宣称由原生 Question 实现。** 原生建单成功路径可以暂保留，但必须逐项列出缺口，不能让“本地保存摘要”显示为已建单。
4. **最小完整方案是运行时 Webhook 驱动的后端会话收集器 + 持久化操作账本 + 受支持的 HelpDesk 写入适配器。** ChatBot 云端认证、原始输入取值/捕获方式、受控公开 HTTPS 入口、HelpDesk 写契约与原权限验证是接通前置条件；独立代码测试不等于已经接通。官方 Webhook 文档确认：配置验证用 GET `challenge` + `token`，运行时 POST 会提供 `chatId`、`messageId`、`userId`、`externalId`、`node`、`userAttributes`、`attributes`，响应可返回 `responses` 和 `attributes`。这能承载状态路由，但不会替代本地持久状态、HelpDesk 幂等或写权限。
5. **当前不要配置指向 LAN 的云端 Webhook，也不要混用原生 Create Ticket 与后端建单。** 同一请求必须选一个建单所有者，否则后端幂等挡不住原生动作再建一张单。

## 已核实依据与边界

- 项目：`/opt/customer-service-intelligence`，hostname `ubuntu02`。Git 工作树包含大量其他任务修改；本任务只新增独立文件，不修改现有脏 `routes/api.php`、`config/services.php`、`.env.example`、测试基类或已有客户端。
- Nginx：只读检查 `/etc/nginx/sites-enabled/csi`、`csi-weknora`；未修改 Nginx/DNS/TLS/防火墙/服务。CSI 配置指向项目 `public` 和 `/run/php/csi.sock`；`/admin` 与内部 n8n 路由共用应用，不应整体对外开放。
- 当前证书 issuer 为 mkcert development CA，SAN 仅 `csi.test`、`n8n.csi.test`，不是 ChatBot 云端可依赖的公开可信证书。本轮未做互联网端口扫描，也未发现/验证其他站点可代 CSI 接收请求；不能因为本机有其他项目就假定存在已授权公网落点。
- 应用路由：`routes/api.php` 当前只有 `/api/internal/n8n/*`，受 `AuthenticateN8nInternalApi` 保护。该中间件使用现有内部 bearer token，不能拿它给外部 ChatBot 或复用其高权限。
- `app/Services/ChatBot/ChatBotClient.php` 为官方只读 GET 客户端；`ChatBotImportService`、`ChatBotTicketLink` 为本地归档/关联，不执行远端建单。
- [Mac handoff](2026-11-24-chatbot-implementation-handoff.md) 已记录原生 Question 限制，以及官方 [ChatBot Webhooks](https://www.chatbot.com/docs/webhooks/) 的运行时 POST/响应能力。Ubuntu 本次重新 GET 官方文档 HTTP 200。不是 Story 隐藏写接口。
- [原 HelpDesk 能力研究](../discovery/12-ticket-management-workbench-plan.md) 记录公开 API 有创建和 PATCH 能力，但当前代码没有落实，写权限与精确 JSON 契约需要另行受控验证。

## 当前原生路线与后续完整桥接

### A. 本轮浏览器可落地的受限原生流程

保留原生 HelpDesk Create Ticket，经真实成功事件及实际工单核对确认；缩短现有字段、统一输出与明确的提交入口。表单不支持的取消、邮箱更正、原问题复用、摘要、防重、后续更新必须标为未完成。不能用全局 cancel 关键词冒充 Question 可中断；不能把创建之前的“感谢/已转交”当成功。24 小时承诺只能从真实建单成功开始。

可以只读同步原生生成的 `helpdesk_ticket` 并与同账号 HelpDesk 归档关联，辅助客服核查；这只是事后归档，不解决云端表单交互，也不自动把 Chat 中后续内容补进远端工单。未实现/未授权远端更新前不要承诺客服已看到完整聊天。

### B. 获批配置后接通完整桥接

使用下述收集与操作协议。当前先开发隔离组件和假传输测试，不挂生产路由、不迁移现有数据库、不启用 worker/scheduler、不发真实写请求。上线条件满足前 Mac 不接入半成品 endpoint。

## 完整桥接所需最小协议

### ChatBot ↔ 后端

- 单独的 webhook 连接服务端凭据；只允许目标 Story 与服务端固定站点/HelpDesk 账号映射。请求不允许任意指定 account、远端 URL、ticket ID 或收件人列表。
- 运行时保留官方 `chatId/messageId/userId/node`，明确区分 `attributes` 与 `userAttributes`；不要假设 POST 顶层包含原始用户文本。Mac 必须用官方支持的 User Input 捕获并保存当前消息，或由后端通过官方 ChatBot GET 按 chat/message 取回，以真实 payload 证明输入来源与身份。输入捕获节点不能是吞指令的原生 Question。
- 所有收集轮次都走受支持的普通输入 → webhook → 动态回复/属性分流；每轮先处理 cancel、close、更正，再处理当前字段。Story 返回路由标记可使用 `bridge_state/next_field` 等专用属性；客户端属性只作提示，后端持久状态才是事实来源。
- 会话主键至少含服务端映射的 account/site/story + chatId + userId；一次新诉求由后端生成不可猜测的 request UUID，不能按订单号合并不同用户。
- 每个输入带官方 messageId 及后端 revision；重复消息返回已保存的响应，旧 revision/同 messageId 不同内容拒绝，避免把重放内容写入下一个字段。并发同会话变更通过事务串行化。
- 身份初次建立时核对 ChatBot 官方 GET 所得 Story/user/chat 关系，不能只凭外部提交的 chatId 读取或更改已有单。重试与后续更新继续受原会话绑定和服务端保存的 Ticket ID 限制。

### 收集状态

`collecting → awaiting_confirmation → submitting → submitted`，并有 `cancelled`、`unknown`、可确认未执行的失败状态。状态存在持久库中；回显摘要不是 submitted。

- 订单类询问订单号、邮箱、姓名，商品类询问商品/问题、邮箱、姓名；原问题和多问题清单由首次输入及后续补充保留。只补缺失项，缺号明确标待补；不要让用户手写 Subject/Description。
- 邮箱更正应更新 contact.email，不落入 Description；只有语法有效不代表已确认，摘要可更正。取消是状态动作，不是字段值。明确关闭应返回实际 CLOSE_CHAT 支持的路由动作。
- 待提交摘要覆盖原问题、类别、订单/商品、联系方式、紧迫原因及语言。可更正/取消，确认或约定的明确提交事件后只调度一次动作；不能对任意下一句话当作同意，也不要连续索要两次提交同意。
- 操作已经 dispatch 后，取消只能停止后续收集，不能宣称撤销远端 Ticket。提交期间的新邮箱/补充资料先保留为待追加；未知结果仍需核对，不能开启第二个 create。
- submitted 后同一诉求的补充/更正走 update，保留原 Ticket ID；新诉求需明确发起新 request。禁止把新邮箱用在任意跨会话已知 Ticket 上。

### 幂等操作账本与未知结果

最小表建议为 `chatbot_bridge_requests`、`chatbot_bridge_events`、`chatbot_bridge_operations`；本次不得直接迁移生产库。requests 保存受保护的绑定/状态/字段/revision；events 唯一 `(request_id,message_id)` 并保存请求 hash 和响应；operations 唯一 `(request_id,operation_key)` 并保存固定 payload hash、创建或更新种类、目标远端 ID、状态与凭据无关的结果。

1. 持久化并原子 claim 操作，提交事务，再执行网络 I/O；不能在远端调用期间一直持有 DB 写锁。
2. 相同 key、相同 payload：返回已有状态，不能再次发送；相同 key、不同 payload：409 冲突。
3. 超时、连接中断、5xx、不完整/无 ID 的创建响应，或进程在 dispatch 后退出，均保留 unknown/submitting 等待核对，不自动重复 POST。
4. 本地幂等不能提供跨进程/跨系统 exactly-once。HelpDesk 若无官方外部幂等键/可唯一查询的关联字段，unknown 只能经官方精确核查或人工核实再处理。搜索不到不是安全重建依据；列表同步延迟不代表没有创建。
5. 远端返回真实 ID 后记录 submitted；确认以 HelpDesk 同账号单张 GET 核实归属、客服队列、内容为准。返回丢失但能由唯一关联号精确核实的可进行 audited reconcile，不按短标题/邮箱近似匹配。
6. 后续 update 同样有独立 key 和固定 payload；PATCH/追加私密备注也可能重复或触发通知，不能盲重试。请求并发时同一 request 只允许一个未决远端操作。

### HelpDesk 写入适配器（接入前必须验证）

- 必须与只读 `HelpDeskClient` 分开，默认 disabled；站点/账号固定，不新增权限。
- Ubuntu 已 GET [HelpDesk 官方文档](https://api.helpdesk.com/docs) HTTP 200，并解析其中 OpenAPI 3.0.3、API 1.0.0。确认 `POST /v1/tickets`、`GET/PATCH /v1/tickets/{ticketID}`；创建必需 `requester.email` 与 `message.text`（或正式定义的 richTextObj），姓名在 `requester.name`。返回 TicketResult，真实标识字段为 `ID`、展示短号 `shortID`，官方创建成功响应为 **HTTP 200**，不能硬编码只认 201。未调用这些业务写接口。
- `priority` 是整数：普通 `0`（medium）、high `10`、urgent `20`、low `-10`，不能直接发送字符串 normal/high。PATCH 联系方式使用 `requester`，追加内容使用 `message`，**`isPrivate: true` 是顶层字段，默认 false**；默认值可能变成公开消息，适配器必须显式设置。
- 创建时写入原问题与上下文、最终邮箱/姓名、普通/紧急分类及服务端关联 UUID。内部 due_at = remote.createdAt + 24h，商品文案保持“一般 24 小时”；本地提交时间不能覆盖远端创建时间。
- 更新应使用官方支持的 requester 字段更正联系方式，追加**私密**记录补充诉求，并按远端 updatedAt 检查冲突；不得把公开回复字段用于内部补充，避免给客户意外发信。
- 当前用户明确禁止真实客户消息。本轮只用假传输，不创建真实 Ticket。未来合成单也需先核对创建是否自动发确认/通知，以及接收者、自动规则与实际客服队列；不能凭 API 叫 create 就认为不会发邮件。
- 只有成功创建/核实后向 ChatBot 返回成功文案、真实 Ticket ID 和邮箱；收集中、local saved、queued、unknown 都不能显示已建单或已开始 Ticket SLA。

官方 schema 支持 `customFields`（键为既有字段 apiKey），列表支持按 customFields 过滤。它可以用于唯一关联 UUID 的精确核查，但需已有合适字段及权限验证；本轮不新建字段、不扩权限。当前抓取的完整 OpenAPI 未见 Idempotency-Key/幂等协议定义，也未确认条件 PATCH/If-Match 协议；不能自行添加 header 就声称远端支持幂等或 CAS。GET updatedAt 后再 PATCH 仍有竞争窗口，生产适配器必须将其列为边界。

用于后续假传输/合成环境核对的请求形状（非执行指令，真实 teamIDs/assignment/customFields 只能使用已核实值）：

```json
{
  "subject": "[SYNTHETIC TEST][Refund follow-up] SYNTHETIC-ORDER",
  "requester": {"email": "synthetic@example.com", "name": "SYNTHETIC TEST"},
  "message": {"text": "Original question, complete issue list, order/product references and context; bridge request UUID."},
  "isPrivate": true,
  "author": {"type": "agent"},
  "priority": 10
}
```

`isPrivate`/author 参数形状符合文档，但仍须核实账号实际通知规则与工单来源行为，不能据此保证绝不发出自动邮件。客服队列可见性依赖真实 teamIDs/assignment 规则，不能把 schema 接受当作正确路由已验证。

## 如果必须新增公网入口：只需配置说明，本轮不执行

1. 用户指定已有可控公网主机/域名与部署归属；公网 DNS、公开可信 TLS、443 可达。不能把 `.test` 私有证书发给 ChatBot 当公网证书。
2. 仅暴露专用 webhook 的精确 path，允许官方配置验证所需的受认证 GET 与运行时 POST，拒绝其他路径/方法，尤其 `/admin`、`/api/internal/n8n` 和 n8n UI。优先让独立公网边缘服务处理/验证，不整体代理 CSI。GET 只校验配置 token 并按官方要求回传 challenge，不执行建单或返回会话资料。
3. 公网服务需要可靠访问收集状态库及 HelpDesk；若计划回源 LAN，则必须已有受控路由，当前没有可假设存在的连接。不得自动开端口、做隧道或把开发机变公网服务器。
4. 官方连接 API 定义了 `token`、自定义 `headers`、`auth.username/password`；运行时可选择独立 Authorization/custom header，但编辑器可配置性和实际请求头需实测。官方 GET verification 本身使用 query `challenge`、`token`，因此该 path 日志必须去掉 query，不能照抄默认含完整 `$request` 的 access log。运行时密钥不放 URL，恒时校验、限流、body 限制；如平台支持签名/时间戳再按正式协议校验，不能假设它会签名。
5. 只记录必要事件 ID/状态/时延，不输出认证头或完整客户 payload。持久客户资料有访问控制、静态保护、保留期限及清理策略；公网代理日志不能保存输入正文。
6. 新入口、DNS、TLS、回源连接和写适配器上线必须另行明确配置与验收；本次授权仅允许实现/测试独立代码。

## Ubuntu 本轮实现与验证

本轮实现保持为 **2 个已相互调用的核心类 + 1 份测试**，不继续拆分 controller/job/provider/transport 框架。`TicketBridgeLedger` 直接调用 `TicketCollection`，把持久收集结果冻结为操作 payload 后调用假 transport；这条本地链路有完整行为测试。没有为绕开脏文件而复制现有路由、配置或应用启动流程。

- `app/Services/ChatBot/Bridge/TicketCollection.php`：纯状态收集器，区分 order/product/general 字段，保留原问题与详情；支持邮箱更正、订单/商品号待补、取消、revision 和提交前 `awaiting_confirmation`。它不创建 Ticket。
- `app/Services/ChatBot/Bridge/TicketBridgeLedger.php`：调用方提供已认证 binding 和外部 transport；使用调用方显式传入的 SQLite 账本，记录 request/event/operation，按 `(request_id,event_id)` 和 `(request_id,operation_key)` 防重。**dispatch 只接 request/binding/key/callback，payload 从持久收集状态生成并保存为 payload_json；create/update 和目标 Ticket ID 均从账本推导，调用方不能另传旧邮箱或任意 Ticket ID。** 内容变化复用同 key 会冲突；dispatch 后未知状态不重试；远端回执必须有 verified ID + created_at，支持同一远端 ID 的 update。它不包含 HTTP、HelpDesk 凭据、Laravel 路由或自动迁移。
- `tests/Unit/ChatBotTicketBridgeTest.php`：21 项、63 个断言。使用内存 SQLite、临时 SQLite 文件、独立连接、实际 fork 子进程退出、SQLite 故障 trigger、`example.com` 合成邮箱和假 transport；不读取 `.env`，不调用 HTTP、ChatBot、HelpDesk、邮件或浏览器。

验证命令及结果：

```text
php vendor/bin/phpunit tests/Unit/ChatBotTicketBridgeTest.php --do-not-cache-result
21 tests, 63 assertions, passed
```

这组测试验证了：原问题保留、商品不强制订单号、订单号/姓名待补、邮箱更正不落 Description、取消不发请求、提交前不能 dispatch、message replay、stale revision、binding 隔离、幂等 create、payload 冲突、超时 unknown、不可信回执不成功、后续 update 保持原 Ticket、dispatch claim 防并发重复、update 不得换绑 Ticket。补强的故障用例包括：

| 场景 | 实际断言 |
| --- | --- |
| 正在等邮箱时取消，随后来迟的邮箱消息 | 取消状态保留；没有把取消写入字段/描述；迟到字段被拒绝 |
| 商品信息、原问题、多项补充及邮箱更正后提交 | 假 transport 实际收到最终邮箱、商品编号、原问题和全部详情；持久 payload_json 与发送快照一致；不强制订单号 |
| 假远端已接受，保存本地成功结果时数据库故障 | SQLite trigger 强制失败，整个本地 finish 回滚；已提交 claim 保留 dispatching，重试不再调用 transport，也不返回成功或 SLA |
| 假远端已接受，执行进程在 finish 前退出 | 子进程写入合成接受记录后以 42 退出；新 PDO 连接重启读取仍是 dispatching；同 key 重放不重发，换新 key 也不能绕过；合成接受记录始终只有一次 |

测试中的 fork 仅为故障注入子进程，不是另一个业务 agent 或服务。全部临时文件在测试结束清理；未写 CSI 业务数据库。`pcntl` 不可用时退出场景会明确 skipped，本次 Ubuntu 实际执行通过，没有跳过。

未接通边界保持明确：**adapter、语言解析、公网均未接通**。没有 ChatBot Webhook 路由和 GET verification、HelpDesk POST/PATCH、队列/worker、生产数据库迁移、真实 Ticket 或原生 Story 配置。核心只接受服务端已校验的 canonical command（provide/correct_email/add_detail/skip/cancel/submit），尚不能直接把客户自由文本/多语言的“取消”“更正邮箱”识别为命令；这些单元测试不能冒充原生 Question 的中断回归。认证/限流、完整历史自动抽取、提交摘要渲染、实际 close-chat 动作、待决写入期间的补充 inbox、unknown 人工核对工具、失效清理、静态数据保护及实际客服队列验证留待接入层完成，不继续拆成空类。

`dispatch` 的 `verified` 是假 transport 的契约，原型本身没有远端 GET 验证能力；因此单元测试里的 submitted 只证明**假回执驱动的本地状态语义**，不是现实已建单。幂等只约束同一 request 的本地操作，不覆盖不同 request、不受控原生 Create Ticket 或调用方重复 start。dispatching 进程中断后保持待核，不会自动释放重发。以上缺口接通前必须补齐，不能将原型直接挂公网。本文不代表新的服务已部署、云端已可达、原生 Question 缺口已解决或客服已收到任何新 Ticket。

## 当前可执行的接续顺序

1. Mac 先完成已授权的 Story 窄匹配、文案和原生可验证回归；不要把原生 Question 的取消/更正/摘要能力标为通过。
2. 若要启用桥接，先形成可控公网域名、可信证书、专用回源和最小权限密钥的具体配置方案，按用户要求另行确定实施；公开的仅是允许验证 GET/运行时 POST 的 webhook path。若无法提供这些条件，保持原生方案并明确后端缺口。本轮只说明配置，不执行。
3. 在入口与后端经过授权接通并完成隔离验证后，才在 ChatBot 控制台创建独立 webhook connection：使用独立随机 verification token；按官方 GET `challenge`/`token` 验证，再 POST 合成消息。不要把 `csi.test`、LAN IP、自签/mkcert 证书或 `/admin` 作为 URL。
4. 由受支持后端 adapter 把每个已验证 webhook 事件映射到 `TicketBridgeLedger`，再通过单独的 disabled-by-default HelpDesk writer 实现 create、单张 GET 核实、私密补充 PATCH；先用合成 HelpDesk 账号/队列验证权限、通知行为、字段和远端是否支持外部幂等关联。
5. 只有确认 `submitted` 且客服队列实际可见，ChatBot 才回复 Ticket ID 和 24 小时口径；`ready_to_submit`、dispatching、unknown、local saved 都不能对客户说已建单。
6. 发布后回放 #1086、#1122、#1160、#1171、#1175、#1193、#1194 及取消/超时/重复事件，分别检查客服队列、原文完整性、最终联系方式、Ticket 去重和更新归属。失败/未知结果保留人工核查，不自动重复写入。

本次未修改 `routes/api.php`、`config/services.php`、`.env.example`、Nginx、数据库迁移或任何现有脏文件；未部署、未公开入口、未发送真实客户消息。

Mac 当前继续 Black/Wedding Guest 窄匹配、旧颜色承诺替换和真实行为回归；完整 Ticket first 保持“未上线”。合成 HelpDesk 单使用 `example.com` 地址属于 Mac 已授权的测试范围，本次 Ubuntu 未执行该远端测试。公网入口在用户选定和明确配置前不部署；本轮无需为此先新增路由或触碰既有脏配置。

## 首批小修版发布与一周观察

用户询问能否先发布一版、下周观察。建议可以先发 **Nov24 路由与文案修正版**，无需等待公网或后端桥接。当前交接仍记录未 Publish、官网 Widget 与真实合成单验收未完成，因此本节是发布建议和验收标准，不代表已经发布或所有修改已通过。

**首批范围：** 已保存并核实的欢迎语/智能助手身份、退款可见回复和客服入口、求助不误关闭、明确结束表达、Black/Wedding Guest 窄匹配、旧颜色与改款承诺清理，以及可核实的 24 小时回复文案。Black/Wedding Guest 和颜色文案必须以 Mac 最终实际修改及测试记录为准；未完成的可从本批剔除，发布记录精确说明。保留既有原生 HelpDesk 建单入口。Ubuntu 收集器、操作账本、Webhook、语言解析及 HelpDesk 写适配器不纳入本次部署。

**发布前最小验收，供 Mac 直接执行：**

1. 退款四周未到、邮件无人回复原句及 `Refund` 有可见回应、可到原生留言入口，求助不关闭、不跳信用卡支付；不能只测单词 agent。
2. 如本批修改 Black/Wedding Guest，验证商品名含 Black 的面料问题不跳黑裙分类、订单身份 Guest 不跳婚礼宾客裙；普通分类按钮仍可用。
3. 简单退货政策仍为 14 天、10% 和批准/例外；道谢、仅问政策、拒绝提交不误进表单；明确关闭实际执行结束动作。
4. 最终文案不声称当前可实时查单/商品，不声称原生 Question 已支持取消、更正、摘要或防重；成功建单之前没有“已提交成功”文案或已开始回复时限的暗示。保留原生表单时明确已知限制。
5. 使用已授权的 `example.com` 合成信息走通至少一条最终原生建单线路；核对真实 HelpDesk ID、账号/客服队列、请求人、正文和成功提示。没有真实成功证据时，不能把本批发布记为“建单路径已验收”。

保存发布前可用基线、实际变更清单及可行回退方式；完成以上相关检查后，由 Mac 经受支持编辑器 Publish，并记录确切发布时间。发布后立即从真实官网 Widget 复测退款/无人回复、人工留言与关闭，核对实际流量对应目标 Story。官网回归出现新空回复、求助误关闭或建单失败时立即修正/回退相关改动，不留到下周。

**观察安排：** 发布后第 1 天先看异常，此后观察一个完整周；若在 11 月 24 日发布，于 12 月 1 日复盘，否则按实际发布时间顺延。记录有效互动、退款空回复、求助误关闭、错误命中、进入原生表单/实际建单、客服队列可见性、最终联系方式及 24 小时人工首次回复。记录取消/更正和上下文缺失等原生限制的实际发生情况，作为后端接入优先级依据；不把未建单当作已解决。观察期内不为采集指标新增公网入口或另行部署桥接。

## Mac 发布与即时验收结果（2026-11-24）

- Mac 已完成最小回归并通过 ChatBot 编辑器 Publish，版本名 Routing and copy fixes 2026-11-24；官方 ChatBotClient 读取目标 Story 62e78507264b790007db0012 为 published=true，仍返回平台版本 2。
- 退款原句有可见回复；return policy 仍进入普通政策；完整无人回复求助不再误关闭或跳订单身份；明确结束表达返回关闭确认；Guest 在 Main Menu -> My Order -> Guest 下保持订单访客语境；带 Black 商品名的面料/弹性问题不再进入颜色回复；官网 OpenWidget 已打开并显示更新后的 DressAfford 自动助手，发送 Refund 得到可见退款回复。
- 已用 example.com 合成信息走通原生 HelpDesk：Chat 6b04f168227dc600074fa082、短 ID XDBWHT、远端 ID 2360ab47-b6ea-45cc-9675-fcac2b6bf0de、请求人 SYNTHETIC QA 20261124 / chatbot-qa-20261124@example.com。单张 GET HTTP 200，正文事件保留退款等待、无人回复和 SYNTHETIC-ORDER-20261124，status=open。API 的 teamIDs=[]，未分配具体 team；已确认进入 HelpDesk 账号，具体客服队列需账号界面继续确认。
- 观察期从 2026-11-24 开始，11 月 25 日先查异常，12 月 1 日复盘。完整可取消、更正、上下文复用、防重桥接仍未接入。
