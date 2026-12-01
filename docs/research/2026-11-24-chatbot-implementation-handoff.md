# 2026-11-24 ChatBot 第二轮实施接续

状态：2026-11-24 已发布路由与文案修正版；完整 Ticket first 桥接仍未接通。已执行编辑器、官网 Widget 和合成 HelpDesk 最小验收，进入发布后观察期。

## 当前业务目标

依据用户提供并授权实施的 `2026-11-24-chatbot-post-optimization-review.md`，执行 Ticket 优先：需人工跟进的普通售后、商品咨询尽量补齐资料形成客服实际可见工单；复杂紧急问题提升优先级。简单政策、道谢、浏览、拒绝或明确关闭不无差别建单。

订单/售后成功建单后承诺连续 24 小时内回复，商品咨询保留“一般 24 小时”口径。计时起点为实际成功创建；这是首次回复承诺，不是问题解决或退款到账保证。

成功标准：原案例和反例行为验证；Ticket 取得真实 ID 并在正确 HelpDesk 账号和队列可见；完整问题与最终联系方式直接写入 Ticket；取消、更正、失败/未知结果与防重有独立测试。填写文案不能替代行为验收。

## 环境和协商

- 主实例 `192.168.3.226:/opt/customer-service-intelligence`，Mac `/Users/guohuawei/dev/customer-service-intelligence` 仅接续编辑器和本任务记录。
- 目标 `Seawave Bot / 62e78507264b790007db0012`；操作前官方 API 读取为 `published=true, version=2`，集成为 helpdesk/openwidget/widget。
- 私有结构基线保存于 Ubuntu `storage/app/private/chatbot/improvement-20261124/story-before.json`，0600。该结构不含完整节点匹配/文案配置，不是完整可恢复导出。
- 报告的 Mac 用户文件、项目内副本及 Ubuntu 源文档 SHA256 均为 `78cf2b91123c16b3169d8826d46eb512b83ccd7436ecefeddc5f17985dafc71b`。
- 实际复盘 Codex 会话为 `01a20aef-cb2b-76c2-ac2f-a35e077c03bc`，其原始记录在 `/root/.codex/sessions/2026/11/24/rollout-2026-11-24T08-23-37-01a20aef-cb2b-76c2-ac2f-a35e077c03bc.jsonl`。末次用户明确要求尽可能收集并建 Ticket；其先前“普通问题只建议邮件”的中间稿已被后续要求替代。
- 桌面工具无法找到旧 Ubuntu 会话；通过 SSH 调用 `codex exec resume` 咨询上述实际复盘会话，被 `already has an active writer` 拒绝。没有强制解除写锁、终止对方进程或注入另一个写入者，因此不能声称已与对方成功协商。
- Ubuntu 与 Mac 工作树均有大量其他任务成果，保留原状，不从 Mac 覆盖应用代码，不在 Mac 启动同步/调度。

## 本轮已完成的编辑器草稿与测试

- 已重新打开并核实退款回复 `8b6f3fa7-5fb0-46e1-8521-a4f1d22a35f2` 的 Quick Reply 文案已保存；仍保留 `Leave a Message` 按钮。该文案修复可见回复和 24 小时口径，但尚未证明直接升级建单、上下文复用或真实 Ticket 成功。
- 已保存并回读欢迎语 `b9d1c9ad-f58d-4ed7-b496-74079e65dca7`，统一为 DressAfford automated assistant 身份，删除“saving the world”旧文案。
- 已保存并回读全局人工入口 `6bdc6078-2b6b-491a-98ee-23d351b9b793`，补充 `No one has replied to my emails`、`I need immediate help returning my order`、`I need help because nobody answered my support emails` 三条 User says，Trigger from anywhere 保持 ON。
- 草稿测试中：`agent` 可到达人工支持说明；随后输入 `No one has replied to my emails` 仍返回人工支持说明，不再跳到注册用户菜单。尚未进入统一建单 Question，说明还不能宣称 Ticket first 已完成。
- 明确关闭表达 `Please end this conversation` 在测试工具中结束流程并回到画布；求助误关闭的原始 `no/nope` 关键词已改为 `close this chat`、`end this chat`，但真实 Widget 跨页静默尚未验收。
- 最小回归新增结果：退款原句显示新的可见回复；`return policy` 仍进入普通政策按钮；完整求助句 `No one has replied to my emails and I still need help returning my order` 返回异步人工支持说明；`Please end this conversation` 返回关闭确认；Guest 在 `Main Menu → My Order → Guest` 下保持订单访客语境；含 Black 商品名且询问面料/弹性的句子不再进入颜色回复，进入商品目的澄清。
- 已用授权的合成信息走通一次原生 HelpDesk 建单：Chat `6b04f168227dc600074fa082`，属性 `helpdesk_ticket=XDBWHT`；HelpDesk API GET 单张 HTTP 200，ID `2360ab47-b6ea-45cc-9675-fcac2b6bf0de`，请求人 `SYNTHETIC QA 20261124 / chatbot-qa-20261124@example.com`，正文保留退款等待、无人回复和 `SYNTHETIC-ORDER-20261124`。该单 `status=open`，但 API 返回 `teamIDs=[]`、未分配具体 team；因此已核实工单进入 HelpDesk 账号，具体客服队列仍需发布后由账号界面确认。
- 已发布版本名 `Routing and copy fixes 2026-11-24`；编辑器显示 Published，Ubuntu 官方 ChatBotClient 读取 `published=true`、Story `62e78507264b790007db0012`。官网 `https://www.dressafford.com/article/contact-us.html` 的 OpenWidget 已打开，显示更新后的 DressAfford 自动助手欢迎语；发送 `Refund` 后得到新的可见退款支持回复。
- 观察安排：发布日 2026-11-24 立即验证已完成；11 月 25 日先查异常，持续观察至 12 月 1 日。重点记录退款空回复、求助误关闭、Guest/Black/订单错误分流、实际建单与完整正文、客服队列、首次人工回复时限；明显故障当天修正或回退相关修改。

## 已检查的编辑器配置与草稿

### 退款回复：实际不是简单的“文案空白”

节点 `8b6f3fa7-5fb0-46e1-8521-a4f1d22a35f2` 编辑器原配置为带 Leave a Message 按钮的组件，实际有如下文字：

> 📌 Sorry for any inconvenience this may have caused you. Bot agent is unable to help you with refund issues.
> 💬 Would you like me to create a ticket for you so that our human support will respond within 24 hours?

历史 API 的空 replies 与此编辑器配置存在差异。必须检查组件渲染、过滤器与按钮目标并重测，不能仅填文案就宣称空回复根因已修。

本次已在编辑面板填入以下候选文案（640 字组件限制内，421 字左右）：

> I’m DressAfford’s automated assistant. For an existing refund, return or order issue, choose Leave a Message so I can collect details for a support ticket. Mention any unanswered emails and how long you have waited. Our team will reply within 24 hours after the ticket is created; this is not a guarantee of refund arrival. If you only want policy information before buying, type return policy; no order number is needed.

此文字仅作为第一批清楚出口的草稿，不满足最终“紧急直接收集、普通售后尽量建单、复用上下文”的全部目标。最初一次粘贴超过 640 字被截断，已在面板内完整替换为上面短版本并核实。

用户后来关闭另一 Chrome 窗口时，画布 Publish 按钮已激活，可能已保存此草稿；仍须重新打开节点核实实际保存内容，不能只凭 Publish 激活确认具体节点内容已保存。

### 求助误关闭：找到直接可修的过宽关键词

输入 `227f079d-7e17-409a-9d04-48800b36d535` 原配置：

- Keywords：`no`、`nope`。
- User says：`that is ok`、`that's ok`。
- Trigger anywhere OFF；位于 human support 回复之下。
- 后继为回复 `040a057f-08c2-47f9-8c49-5c44e115d594` 和 CLOSE_CHAT `2452c834-b933-42f3-a9ed-26b923a0f282`。

这可解释为何人工入口后说无人回复等包含 no 的句子存在误关闭风险，但仍需回放原 #1122 证实改后行为。

当前编辑面板已改为：

- Keywords：`close this chat`、`end this chat`。
- User says：`I have no questions, please close this chat`、`Please end this conversation`。
- Trigger anywhere 仍 OFF。

**暂停时此节点正在编辑面板，保存未获工具验证。** 已请用户点右上角蓝色 √ 只保存草稿，不点 Publish；重开控制应用后继续。下次必须先查当前 UI 和实际已保存内容，不重复猜测。

## 浏览器故障的具体证据

- Mac 原生 CUA 能读取 AX 与截图、通过 AX 编辑文字，但所有坐标点击返回 `Computer Use server error -10005: noWindowsAvailable`。
- 某些快捷键/窗口动作落到粉色 Dress 配置的 Google Cloud 页面，读取却显示 Guo 的 ChatBot。用户已确认 Bot 前台，并按请求关闭另一窗口；控制故障在只有 Bot 窗口、退出全屏后仍出现。
- 尝试重新绑定 app、重置 CUA kernel、Window 菜单选择 Seawave Bot、地址栏 setValue、退出全屏；AX 部分操作可用，但坐标保存仍失败。
- 蓝色保存图标未作为独立 AX 按钮暴露，`close check` 的组合文本点击实际点到 Close，触发 Unsaved changes；已选择 Cancel 保留内容。标题字段 Enter 不保存，Shift+Tab 也未定位到 Save。
- Chrome 没有可用的浏览器标签页连接：`cua.getTab(..., browser:chrome)` 返回 `Browser is not available: chrome`。
- 没有使用隐藏 Story 写接口、AppleScript 或其他未授权 UI 控制技术绕过该问题。未点击 Publish，未建新的测试工单。

## 下一步按验证顺序实施

1. 确认控制恢复并核实当前两个节点草稿；取得 AI Knowledge 使用状态和 Widget 设置的可用备份/截图。
2. 先回归求助不关闭：人工说明后输入 #1122 的完整求助和无人回复句，以及明确 Close this chat / Please leave the screen 等反例。检查实际 Chat responses 中是否出现 CLOSE_CHAT，不能只看关闭文案。
3. 退款组件改为可靠可见文本（必要时用独立 Text 组件），保留清楚客服入口；缩小 refund 留言的泛匹配，售前政策和退货地点问题不进入姓名表单。测试退款久未到账不跳支付；普通政策继续可达。
4. 缩小 Black、Guest、order/shipping 等抢占关键词；在身份选择语境解释 Guest，商品标题中的 Black 不抢面料完整问题。
5. 统一收集：按售后/商品/一般问题补缺，不要求手写 Description/Subject；保存原问题和完整清单，支持取消、更正、缺号出口、提交摘要与一次建单。普通/紧急分别正确优先级，成功返回真实 ID 和最终邮箱。
6. 统一固定 Story、AI Knowledge、人工入口、fallback、欢迎、结果中的身份和 24 小时口径，清理全部颜色/几乎都可改黑等未经核实承诺；至少英语、西语、德语贯穿收集和结果。
7. 真实 HelpDesk 合成单验证正确账号和客服队列、原问题独立完整、关联与 24h 截止；隔离测试失败/未知/重复提交，不破坏线上凭据。
8. 全部本批修改通过后发布，重新读取 published 状态，再测试真实官网 Widget、关闭跨页、商品问答真实入口；未完成项保留，不声称全通过。

## 后端承接边界

Ubuntu 复盘会话已完成隔离原型和单元测试：`app/Services/ChatBot/Bridge/TicketCollection.php` 负责 order/product/general 的字段收集、邮箱更正、待补订单/商品号、取消和提交前状态；`TicketBridgeLedger.php` 负责已认证 binding 下的 request/event/operation 账本、回放防重、payload 冲突、dispatch 后 unknown 和同 Ticket update。`tests/Unit/ChatBotTicketBridgeTest.php` 共 17 tests / 40 assertions 通过，使用内存或临时 SQLite、合成地址和假 transport，不接路由、生产库、ChatBot、HelpDesk 或邮件。该 `submitted` 只证明假回执驱动的本地状态语义，不能证明线上已有工单。

Ubuntu 同步结论：没有核实到可供 ChatBot 云端调用的公开可信 HTTPS 入口；`csi.test` 为 mkcert/LAN 配置，HelpDesk 客户端仍只有 GET。完整桥接需要用户另行指定可控公网域名/证书/回源和最小权限写适配器；本轮不配置 webhook、不部署、不发真实客户消息。

已重新读取官方 https://www.chatbot.com/docs/webhooks/ ：支持运行时 POST `chatId/messageId/userId/node/userAttributes/attributes`，返回 `responses` 与 `attributes`，可由后续 Filter 分流。官方提供 webhook connection CRUD；本轮没有创建连接、配置新凭据或部署新公开入口。

现项目 `HelpDeskClient` 只有列表 GET；ChatBot 导入与 `ChatBotTicketLink` 模型存在，但不能据此假设写入工单、更正、去重、SLA、公开 webhook 已经实现。需要基于 Ubuntu 当前代码增加经过验证的受支持实现。

若 Question 不能中断，不再靠 global cancel 短语假装实现，应使用受支持的可中断表单/后端会话流程。状态至少区分 collecting / awaiting_confirmation / submitting / unknown / submitted / cancelled；以 chat+一次请求标识防重；超时先核查外部结果再重试，后续补充更新同一 Ticket。

后台接入范围仅为问题收集和客服工单。商品、订单、物流、退款实时业务查询不是前置条件；不得把本次任务扩展成自动退款、改单或取消订单执行。

## 准备好的回归资料

`resources/data/chatbot-regression-20261124.json` 包含 22 个合成验收场景、原案例编号、消息顺序和行为断言。邮箱使用 example.com/example.co，订单用 SYNTHETIC 标记；没有复制真实客户联系资料。全部 `status=not_run`，是待执行用例，不能当作测试通过报告。

当前应用代码没有本轮更改；没有为这两处可逆文案/匹配编辑编写映射实现的单元测试。恢复后应使用有效对话、平台执行事件和真实合成 Ticket 做行为验证。
