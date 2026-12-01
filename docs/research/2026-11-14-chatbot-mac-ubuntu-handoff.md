# ChatBot Mac / Ubuntu 接续与验收记录

最后核实：2026-11-15 02:24（Asia/Shanghai）。本记录替代先前“浏览器阻塞、草稿未发布”的接续状态。

## 结果与运行边界

- 用户已授权依据 Story review 完善 Bot 并测试，随后授权使用 Mac 的已登录 Chrome 继续。
- `Seawave Bot` / `62e78507264b790007db0012` 的本轮修正已发布。编辑器显示 **Published**；02:24 经 Ubuntu 官方 ChatBotClient 读取为 `published=true, version=2`。API 的 version=2 不能当作发布次数或内容修订号。
- 已在真实 DressAfford 网站 OpenWidget 验证退货、加急费用、人工入口、完整访客无邮件路径。对应 Chat 的 `storyId` 与目标一致、`source=openwidget`，不是仅在编辑器测试。
- 完成两张明确标注 SYNTHETIC TEST 的真实 HelpDesk 测试工单，并核实 Chat 属性、建单事件、HelpDesk ID、标题、请求人及关闭状态。未向真实客户发送消息、未执行订单或支付操作。
- **25 项回归已逐项记录，存在部分通过、失败和未执行项，不能称为 25 项全部通过。** 表单中途取消、问题自动复用、商品连续上下文和 Widget 跨页静默仍未完成；HelpDesk 故障注入未执行。
- Ubuntu `192.168.3.226:/opt/customer-service-intelligence` 继续作为源码、数据、应用运行主实例。Mac 仅操作 ChatBot 编辑器、网站和任务文档，没有启动业务同步、调度或覆盖 Ubuntu 应用代码。

原 Ubuntu 会话：`01a1d8ba-6b23-7590-87fa-e6e4a76c81aa`；Mac 接续会话：`01a1d9ad-67c2-7f40-be03-8ed57d199cc8`。Mac 会话工具此前未能找到原 Ubuntu 会话，未向它投递消息。协调依靠 SSH、共享文档与服务器证据，不能声称原会话已收到消息或开始执行。

原始只读基线保留：[Story review](2026-11-14-chatbot-story-review.md)、[节点清单](2026-11-14-chatbot-story-node-inventory.csv)。原节点清单反映修改前状态。

## 已发布的 Story 修改

### 政策、交期与加急

- 退货固定回复 `99002952-ef01-4f26-93b2-3612480a313f` 改为当前政策：14 天内申请、先批准、10% restocking fee、检验与例外、正确邮箱 `support@dressafford-service.com`；保留原两个按钮。不再承诺无条件全额退款或保证净退 90%。
- 尺码入口 `3e486efb-4f4c-4347-9aeb-6273ad9a1e6d` 将过宽 size / sizes / sizing 关键词缩小为 size chart / available sizes / sizing help，保留明确尺码表达，避免尺码不合是否退款被尺码图截走。
- 新全局加急费用输入 `c19a0a75-0b4e-4af6-bc93-fdb359bb3680` 与回复 `61b72183-1598-43c9-aa78-d628ca23dc2c`，说明费用与可行性需核实商品、尺码颜色、目的地邮编、活动日期及已有订单号，无固定费用承诺。
- 交期输入 `33611fc9-4a24-4cc1-868d-d7c013def26d` 的 rush / when 缩小为 rush delivery time / delivery date。
- 交期回复 `aa7c04a1-bbe4-46c0-a646-a93bc9b7c765`、运输回复 `2f119aad-923f-4909-a83f-ee41016c973f` 区分制作和运输、按具体商品和目的地核实；移除统一天数保证。
- 可撤销删除旧交期重定向子树 `307f2912-b636-40ef-8e5b-aa6b0c419970`、`46b9b480-8977-4656-ab9d-0e62c717bdf1`。
- 运输后续输入 `0073dfe7-8ced-4561-b30f-ddb3a5a58085` 的泛匹配改为 More shipping options，允许改问退货。

### 人工支持、fallback 与结束会话

- 旧人工输入 `a68b5370-cb60-4480-a482-74fc5703e8af` 保持 Trigger anywhere OFF，其历史例句混有商品问题。
- 新全局人工输入 `6bdc6078-2b6b-491a-98ee-23d351b9b793` → GOTO `86420f4e-8fbf-43f8-91b4-bf6cd50eaea9` → 人工回复 `6997aabb-a692-4f5a-8fcf-7526bca68bc9`。说明是异步支持，输入 Leave a message 才进入表单，可 Main Menu 切换，不声称已转接真人。
- 人工后 opt-in 输入 `536be61e-8847-44f9-8489-e2424e7d1d2c` 的 sys.any 泛匹配改为 Leave a message，message 关键词改为 send a message；保留明确 ticket 表达。
- fallback 输入 `bc01ff55-27a4-4075-896b-28f0697f784a` 的 sys.any 改为明确 Leave a message；回复 `6af03903-4ded-4ca2-9c44-a9ad0d68fcd0` 两个随机变体提供重述、菜单和明确留言选择，避免道谢或重复问题自动进入表单。
- 全局结束输入 `33c10cc8-2ae0-4b4f-9847-0e584fb8f307` 支持 stop popping up / leave me alone → CLOSE_CHAT `f02a31b5-2bfd-48ec-a4b6-504f5ab5369f`。
- 尝试的 cancel / cancel this form 在 Question 中仍被当作姓名，实验表达已移除；不能声称表单取消已实现。
- 线上补测发现旧 No questions 输入 `227f079d-7e17-409a-9d04-48800b36d535` → 回复 `040a057f-08c2-47f9-8c49-5c44e115d594` 只说关闭、未执行。补上 CLOSE_CHAT `2452c834-b933-42f3-a9ed-26b923a0f282`，发布后 Widget 显示 Start the chat again、API `finished=true`。

### 国家配送、商品与访客出口

- 国家输入 `c9f2e257-35c1-4377-92fe-c0160770bd61` 将过宽单个国家关键词缩小为 ship to / deliver to / shipping availability，保留 shipping countries；位置输入 `b3dc7db2-1b32-41ea-b1c6-76f25c21c48b` 中误放的 Israel / AU Sydney 配送例句改为设施与发货地表达。
- 国家回复 `1196ad9e-b7a4-4fb2-951f-9556c0c5a508`、缺国家回复 `6fad8063-9491-4499-a6d5-8c54886f1735` 改为结账核验、缺选项联系支持，不保证所有国家可配送或固定运费。
- 国家后续输入 `965419c5-d570-4b5a-96ca-c83e83d9bf56` 去除泛匹配。可撤销删除旧 Anything else? 的 ASK `b72fb177-9cb5-4394-9e5a-5d5e506df4d4` 及其 Success / Failure 子树，避免新业务问题被 yes/no 校验截走。
- 商品输入 `46e17939-2ad4-43db-b148-54e7ee1a5c76` 将 changes 改为 fabric，增加 dress color。回复 `a75ab64f-af2a-44cb-9d2d-bcd4b8bf57d4` 询问具体商品链接/编号并给支持邮箱，不假定用户一定要求定制、不凭空确认面料、颜色或改款可行性。商品上下文连续记忆未接入。
- 访客缺邮件 Question `ee9732cb-753f-4c60-84c5-5299179eb1f8` 的 Success `ba0aacda-54af-49f3-b7fb-5f3e2ee40063` 后添加回复 `cbdec912-ae14-438f-9c89-40af53af2134`：垃圾邮件、下单邮箱、订单号和支持入口，并说明尚未提交工单、不能实时查单。
- 修复访客邮件确认回复 `e450b1a5-2614-4b8e-8538-52d62d0dce87` 的 Nope 实际跳到注册用户同名输入的问题。访客输入 `5ccf6404-743c-4c99-ab18-5f04d5a93b0d` 改名 Guest - no shipment emails，添加本地 Nope，按钮重绑到该唯一目标。真实 Widget 完整路径验证通过。

### 支付重复姓名

- 真实 Widget 复现 Payment Issues → Credit card → Won’t go through → Nope → 未解决 → 同意留言，会先问自定义 name，再问全局 default_name。
- 前置 Question `0df1019f-06b9-4072-97cf-82198662663b` 的保存属性改为全局 Name；支付专用表单 `827c0239-a20e-4e4b-a1f6-e293c7f34e71` 移除重复 Name 字段，保留 Email / Description / Subject。
- 从原 opt-in Question `88b3af80-b78f-4b5d-a44b-4b16601d3f22` 回归到真实建单：姓名只问一次，随后邮箱，工单请求人保持正确。未实现描述自动复用或自动标题。
- 未使用隐藏写入 API。尝试移动节点被编辑器结构规则拒绝，取消后没有移动，最终仅做上述两处字段调整。

## AI Knowledge（独立保存生效）

这些操作独立于 Story Publish，不能视为仅修改草稿：

- 官网 Return Policy `c439224e-3bdd-409d-b34a-7e65f353c646` 重新抓取，核实为当前 14 天、10% 与例外；Used by AI 开启。
- 旧文章 v 2.0 `39a1f5f2-1f64-4114-8415-5c4b1b08fa69`（30 天、错误邮箱及矛盾交期）关闭 Used by AI，文章保留。
- 文章 Turnaround Time `fa453f4b-f68a-4007-9154-72f27be33984`（固定 $29.99 / 15 个工作日）、Customized Orders `26a984bd-23da-42cc-ab33-a5712b83fc51`（无条件肯定改款），关闭 Used by AI。
- 网站 Turnaround Time `277994ee-49ed-499b-9cae-d6f9b138bad3` 和 FAQ `95f017a6-3e7e-423d-8d7e-a6326fa4d16a` 有旧交期/退款保证，关闭 Used by AI，保留来源。
- Our Guarantee `ab7301f2-588d-4e8c-86be-1b8db6079415` 经检查没有上述冲突，保留使用。
- 新增并开启文章 **Delivery, rush quotes and support — verified guidance 2026-11-15**，包括可变制作/运输、逐单核价、国家结账核验、商品事实需具体型号、无实时查单、异步人工和正确邮箱。新文章 ID 未记录。
- 列表最后核实为 4 篇文章：旧 3 篇 Not used、新文章 Used by AI；总使用来源 101。自由问交期重测不再给旧统一天数。

## 回归结果

“通过”仅指所列行为；“部分”明确标出未达成的原验收要求。既有失败证据保留，不因后续修复而抹除。

| ID | 场景 | 最终结果 |
| --- | --- | --- |
| R01 | 英语自由问退货 | 通过；草稿及真实 Widget 均为 14 天、10%、批准/检验及例外 |
| R02 | Company Policies → Return Policy 按钮 | 通过；固定回复与现政策一致 |
| R03 | size 26 不合是否退款 | 通过；缩小尺码关键词后回答退款条件，不再跳尺码图、不保证个案必退 |
| R04 | 法语退货政策 | 通过；法语解释 14 天、10%、批准/检验等条件 |
| H01 | 尺码线路输入 agent | 通过；一次进入异步支持说明 |
| H02 | 订单线路请求 associate | 部分；人工路由通过，原问题自动带入工单未实现 |
| H03 | 交期后请求 live help | 通过；转异步支持，不再重复交期 |
| H04 | 表单中途 cancel | 失败；被 Any 实体作为姓名接收；未发现编辑器支持的中断设置，实验全局 cancel 已移除 |
| T01 | 两轮追问 rush fee | 通过费用分流；不再回答交期，仍重复核价说明，未自动第二次升级 |
| T02 | Shipping Time → Turnaround → 改问退款 | 通过；移除运输泛匹配后切换到退货回答 |
| F01 | fallback 后道谢 / No questions | 通过无自动建单；ok thank u 回复道谢；另在线上核实 No questions 真正关闭 |
| F02 | fallback 后重复业务问题 | 通过；澄清和菜单，不自动收集姓名 |
| F03 | 明确 Leave a message | 部分；进入表单通过，原问题自动复用未实现 |
| C01 | 支付失败后留言 | 部分；重复姓名已修并建单核实，姓名只问一次；描述仍手动填写；修改后从支付 opt-in 节点回归，未再次重跑线上支付全链 |
| C02 | 非法邮箱后改正 / 退出 | 部分；not-an-email 重问，改为合成合法邮箱后进入 Description；中途退出未实现 |
| C03 | 工单成功路径 | 通过；两张真实合成工单均由 HelpDesk API 核实，Chat 短 ID、姓名与内容对应 |
| C04 | HelpDesk 失败路径 | 未执行；无隔离故障注入环境，未破坏生产凭据制造失败；不能保证失败提示已处理 |
| O01 | 访客查物流未收到邮件 | 通过；修复 Nope 错绑后，真实 Widget 完整导航、三个字段与明确出口均验证 |
| P01 | 非定制面料问题 | 通过引导；要求具体商品并给核实入口，不承诺未经核实事实；不能直接查商品 |
| P02 | 商品 #738411 连续问颜色面料 | 失败上下文目标；两轮 fallback，未编造商品事实，未接具体商品查询 |
| S01 | Kenya / Israel / Uruguay | 通过核验引导；三国均识别为配送问题，不再把 Israel 当设施所在地，不保证配送或价格 |
| S02 | 原 Anything else 后改问 / no | 部分；新退货问题已切换成功；plain no 未复测，现提示 No questions，其关闭动作另已核实 |
| L01 | 西语问候后订单迟到请求人工 | 部分；西语说明支持邮箱/订单号及异步入口；固定表单仍英文，未完成贯穿语言 |
| W01 | 静默、关闭后继续浏览 | 部分；stop popping up 和 No questions 的 CLOSE_CHAT / finished=true 已核实；最小化后跨页曾重新展开，未修改 Widget 主动弹出设置，不能承诺永久不弹 |
| W02 | 网站真实 Widget | 通过本批四路径：英语退货、rush fee、agent、完整访客无邮件；API 确认目标 Story 与 openwidget 来源 |

原政策依据为 Ubuntu `docs/policies/return-policy-current-20261111.md` 及 review 官网证据。费用计费基数、生效日和旧订单适用范围没有本次新增事实，个案继续人工核实。

## 发布与真实证据

编辑器按修复阶段发布了三个有名版本：

1. Verified policy and routing fixes 2026-11-15。
2. Complete no-questions close action 2026-11-15。
3. Payment support name collected once 2026-11-15（最后一次）。

最终官方 API 核实 `published=true`。结构快照不是完整节点配置备份，也不是可直接导入恢复的完整导出。

真实 Widget 位于 `https://www.dressafford.com/article/contact-us.html`（首页也观察到 OpenWidget）。界面 organization_id 为 `73ca8749-5629-4099-986a-512f40cfb7bd`；更有力的绑定证据为测试 Chat `6af8a1a11eea19000700bc46`：`storyId=62e78507264b790007db0012, source=openwidget`。

第一张真实测试工单：

- Chat `6af89b73495a170007d5c282`，`helpdesk_ticket=59ED3E`，`finished=true`。
- HelpDesk `ID=9d569b22-df64-450c-9b04-e81a87076eda`，`shortID=59ED3E`。
- 标题 `[SYNTHETIC TEST] CSI-CHATBOT-20261115 - bot support regression -Chatbot Message from SYNTHETIC QA 20261115`。
- createdAt `2026-11-14T17:36:59.691Z`；GET 单张工单 HTTP 200，核实请求人、描述与 Chat 建单事件一致。

支付修复验证工单：

- Chat `6af8a64a227dc60007486a08`，`helpdesk_ticket=ZBEKOJ`，`finished=true`。
- HelpDesk `ID=094af6c6-5612-4c34-92e1-3fc45daf98b1`，`shortID=ZBEKOJ`。
- 标题 `[SYNTHETIC TEST] CSI-PAYMENT-FIX-20261115 - name asked once -Chatbot Message from SYNTHETIC QA PAYMENT FIX 20261115`。
- createdAt `2026-11-14T18:21:46.680Z`；姓名只问一次并写入 `default_name`，HelpDesk requester 姓名匹配。
- 两张均保留为 open 的合成测试工单，无真实客户资料；没有另发客服消息或改订单。

## Ubuntu 私有证据目录

`storage/app/private/chatbot/mac-improvement-20261114/`，本次保存的 JSON 权限为 0600；只保存本任务结构和明确测试 Chat，不把真实客户会话当测试。

| 文件 | 内容 |
| --- | --- |
| story-before.json | 修改前结构基线，非完整可恢复导出 |
| story-after-publish-20261115.json | 首次发布后结构 |
| story-after-final-publish-20261115.json | 最后支付修复发布后结构，02:24 重新读取 |
| regression-chats-20261115.json | 10 个编辑器测试 Chat，包含失败与修复后样本 |
| widget-live-chat-20261115.json | 真实 Widget 四路径及修复后 No questions 关闭证据 |
| close-action-regression-20261115.json | 补齐关闭动作的局部回归，finished=true |
| synthetic-helpdesk-ticket-20261115.json | 第一张合成工单 GET 结果 |
| payment-duplicate-before-20261115.json | 线上支付重复姓名复现 |
| payment-name-fix-chat-20261115.json | 修复后支付 opt-in → 姓名一次 → 建单 → 关闭 |
| payment-name-fix-ticket-20261115.json | 第二张合成工单 API 结果 |

`/tmp/chatbot-current-20261114.json` 是较早草稿快照，已经过时；后续应读上述 final 文件或重新 GET。原始 review 与 node inventory 不回写成新的基线。

## 仍需后续实施的能力

- Question 进行中的取消/切换；11 套工单表单统一、描述/订单/语言复用、自动标题；不能用新增全局短语冒充表单中断。
- 商品编号与页面上下文、可核实商品事实；目前只给具体商品核实入口。
- Widget 最小化状态和主动弹出频率；Story Close Chat 已验证，但前端不再打扰尚未达成。
- 可控 HelpDesk 失败路径及错误提示；现有成功回归不能替代故障回归。
- 实时订单/物流/退款只读查询、Chat 与后台 Ticket 稳定关联及统计口径，仍属于后续后端工作，本轮未部署应用代码。

这些能力没有在本轮被悄悄当作“完整通过”。无故障隔离环境及编辑器未暴露的设置是当前限制，不代表平台永远无法支持。
