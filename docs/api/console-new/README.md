# console-new Admin API 阅读记录

2026-11-12 新增 [MyDorris 终端文档快照](mydorris/README.md)与[多终端接入说明](../../runbooks/console-multi-terminal.md)。下文保留 2026-11-10 的阅读依据；高优先级订单的最新说明明确排除 48/72 小时发货承诺作为加急或独立入选条件，研究查询接口现已接入。

## 文档快照

- 下载来源：<https://console-new.seawavetech.com/api/admin/openapi.json>，沿用本项目 `CONSOLE_NEW_API_URL` 对应地址，未携带 Token。
- 响应时间：2026-11-10 14:31:19 UTC（北京时间 22:31:19），HTTP 200。
- 原始文件：[openapi.json](openapi.json)，原样保存，165,691 字节。
- SHA-256：`31c399b8c5858006f520d9e55149fbd52462e08460ebee447bda75b392419d7c`。
- `info.version=2026-11-10`，实际格式为 **Swagger 2.0**，解析时使用 `definitions`、`securityDefinitions`、`basePath`。
- 共 34 个路径、41 个操作（GET 21、POST 14、PATCH 5、DELETE 1）、79 个数据模型。完整操作及权限见 [operations.md](operations.md)。
- 文档内 `host=console-new.mydorris.com`，`basePath=/api/admin`，与本次下载域名不同。后续调用沿用经确认的部署地址，不直接用文档 host 覆盖配置。
- 本仓库此前未找到该文档的历史快照，因此下文描述当前能力及本项目接入差距，不将所有未接入接口认定为本次新增。

## 通用约定

公开文档入口无需认证，直接返回 Swagger JSON，不包裹 `success/data`；文档声明不缓存、每 IP 每分钟最多读取 60 次，本次响应头与此一致。该限制不能直接推定为所有业务接口的统一限流值。

业务接口使用 `Authorization: Bearer <token>`，每个操作声明 `x-permission`。常见 JSON 成功/错误结构为 `success`、`request_id`、`data`、`errors`；可传 `X-Request-Id` 关联审计。私有图片读取、文件上传等应按各端点定义处理。

订单/商品修改、取消、退款、投诉、沟通单和修改事项等接口使用 Preview/Confirm：

1. 显式传 `preview=true` 获取 `allowed`、`confirm_token`、`expires_at`、`diff`。
2. 确认时保持预览的业务内容不变，传 `preview=false`、原确认令牌和幂等键（`Idempotency-Key` 或 `idempotency_key`）。
3. 超时重试复用同一幂等键及正文；状态变化、版本冲突或同键不同正文需重新核查。

不能统一依赖 `preview` 默认值：旧订单写请求模型默认 false，沟通单和修改事项默认 true。异步拆分、合并发货和图片上传有各自流程，也不能套用同一请求模型。

## 与客服工作直接相关的能力

### 高优先级订单

`GET /priority-orders` 使用 `order.read`。基础范围固定为正常站点、近 90 天支付、已付款、未发货且未结束，并满足特急、有效速发、逾期或今天至后天交付任一条件；筛选不能扩大范围。

可按订单号、状态、加急类型、交期状态和预定交期区间筛选，分页上限 100。默认先按交期升序，未设置交期最后，再按支付时间和订单 ID 排序。

返回 `urgency_labels`、`delivery_status`、`overdue_days`、`estimated_delivery_date`、`eta_date`、`customer_event_date`、`processing_date`、完整 `internal_note` 等。预定交期、预计送达和客户使用日期是三个独立字段，不能互相替代。`not_overdue` 筛选与 `due_soon` 有交集。

可用于后续客服优先级排序和跟进提醒；它不是完整订单列表，也不能将未出现在列表中的订单判断为无风险。

### 客服沟通单

`/customer-contacts` 提供列表、订单查找、详情、创建、编辑、软删除、历史、发布制作要求、解除分配阻断、分片附件及私有图片读取。

- 查询权限为 `customer-contacts.view`；编辑、删除、发布、解除分别需要对应权限。Token 与绑定内部账号都必须具备权限，还需启用 `contact_customer.enabled`。
- 主要字段：`problem`、`customer_requirement`、`factory_reply`、`internal_note`、客户参考图、内部备注图，以及关联订单、商品和工单。
- 状态枚举：`factory/service/contact/customer/production/done`。记录带 `version`、`customer_revision`、发布/释放时间，以及 `has_publication`、`dirty`、`blocks_assignment`、`blocks_production`。
- 创建需要 `oid`、非空 `item_ids`、`problem` 和 `status`。手动创建不会新增分配或生产阻断。
- 编辑需要 `version`，文档声明沿用字段级并发合并，同字段冲突为 `CONTACT_CONFLICT`。预览后状态变化为 `CONFIRM_TOKEN_STALE`。
- `publish` 刷新制作要求，仅一张有效工单时可发布，生产中受跟单岗位限制，内部内容不发布。这里的“发布”指制作要求发布。
- `release` 解除分配阻断，仅跟单/主管/管理员可操作；不改订单状态、不自动分配。软删除也不会解除阻断。
- 查找使用完整订单号 `number`，跨站同号时需提供 `sid`。`archive=true` 包含软删除记录，详情也可返回软删除记录。
- 历史包含真实操作人、前后快照和结果；可填写的 `recorder` 不改变真实审计 actor。

适合补充客服、跟单与工厂之间的沟通事实和制作要求。读取内容、保存沟通、发布要求、解除阻断应作为独立动作建模。

### 订单修改事项

`/order-modifications` 提供列表、查找、详情、创建、编辑、保存历史、分片附件及私有图片读取。

- 查询权限为 `order-modifications.view`，写入为 `order-modifications.edit`；Token 与绑定内部账号都需授权，并需启用 `order_modification.enabled`。主要查询/保存端点明确禁止供应商调用。
- 每订单唯一一条修改事项；重复创建返回 `MODIFICATION_CONFLICT`。应先 lookup，再决定创建还是编辑。
- 类型支持 `color/size/defer/cutting/ship_date/ready/pause/cancel/partial_cancel/resume/tracking/overdue/special/new_size/question`。
- 状态支持 `factory/service/customer/production/overdue/done`；范围为 `all/items`，并保存关联商品、问题、回复、备注、说明图、内部备注图及记录人。
- 创建必填 `oid/type/status/scope/item_ids/problem`。编辑必填 `version`，过期版本不自动合并；PATCH 仅替换明确传入的字段，省略字段及记录人保留原值。
- 列表按保存时间及 ID 排序，默认升序，订单号完整匹配。lookup 跨站同号需 `sid`，否则 422；`existing` 可以为 null。
- 详情返回 `data.record` 和全部订单商品 `data.items`，可见商品尺码、颜色、测量值及关联工单链接。历史按 ID 倒序，包含真实 actor 和完整快照。
- 首次创建的预览 `diff.before` 和首次历史 `before` 是空数组 `[]`，不能假定总是对象。该模块预览 diff 为 `before/after` 快照，与旧订单预览的逐字段 `old/new` 结构不同。

**登记 pause、cancel、size 或将事项标为 done，不会执行订单、工单或生产变更。** 接入时必须区分“请求/跟进状态”与“业务动作已经完成”。

### 附件

沟通单与修改事项各有独立的附件接口。JPEG/PNG 原文件上限 8 MiB，按 500,000 字节分片，携带订单 ID、用途、UUID、分片索引、大小、总片数和偏移。未完成返回 `done=false`，完成返回图片 ID；图片最大宽 800px、输出不超过 2 MiB。

图片数组各最多 6 张；未认领图片仅上传账号可读。相同账号、订单、用途、UUID 的最后一片允许重试。修改事项上传处理中返回 `409 UPLOAD_CONFLICT` 时可保持原分片稍后重试。附件上传不走 Preview/Confirm。

## 其他业务接口要点

| 模块 | 当前文档能力与边界 |
| --- | --- |
| 订单读取 | 列表固定仅含已付款且 `status != -2` 的订单，支持邮箱/订单号/原始交易单号等筛选；详情含支付方式、渠道、`transaction_id`、物流、商品和退款记录 |
| 订单及商品修改 | 修改订单字段；商品支持颜色、尺码和备注；商品 Preview/Confirm 都必须显式传相同 `send_email`，调用方校验商品配置 |
| 部分取消与拆分 | 取消商品及关联工单并同步商城，不能取消最后一件有效商品；多数量商品可按工单异步拆分，查询拆分进度后再针对 `split_item_id` 取消；拆分本身不取消 |
| 退款 | 创建 pending 内部记录、查询选项/列表、修改内部状态及订单退款汇总；这些接口不执行支付渠道退款，不能据此确认客户到账 |
| 投诉 | 保存独立投诉历史，并同步订单当前投诉字段 |
| 合并发货 | 单独 preview → 幂等创建 Console 包裹关系 → 全部成员生产完成后 ship；创建关系不调用 Express，ship 才创建一条 Express 普通运单 |
| 工单及图片 | 查询工单/图片；新客户端优先使用 `product_sn` 或 `work_order_no`，兼容参数 `sn` 会同时匹配两者；下载图片地址会产生审计 |
| 产品图片 | 上传/覆盖需原文件 SHA-256 和幂等键，JPG/PNG 最大 10 MiB；与上述两类客服附件的限制和协议不同 |

## 本项目现有接入与后续判断

本次阅读对照了 `ConsoleNewClient`、`TicketOrderWorkbench`、`TicketOrderActionService` 和相关事实解析代码：

- 客户端已有按邮箱查订单、订单详情、工单分页，以及受白名单限制的整单取消/标准改码 PATCH。实际提交还受 `ticket_actions_enabled` 及源接口能力契约检查约束。
- 当前尚未接入高优先级订单、沟通单、修改事项、其附件与历史，以及其余独立写接口。
- 可先考虑读取高优先级订单、沟通单和修改事项，用于排序、核查和回复上下文；后续保存跟进事项需要独立权限和动作流程。
- 当前快照的 `PreviewResult` 未声明 `guard_contract=ticket-order-state-v1`，订单/商品请求模型也未声明 `expected_state`，且模型设置 `additionalProperties=false`。**仅凭此次文档更新，仍不能确认本项目取消/改码执行所依赖的原子状态校验契约已具备。** 这属于文档证据的缺口，不是对服务端实现的最终断言。
- 当前工单模型仍未定义可靠的历史开工时间或完整制作历史；不能仅用创建/更新时间推定历史制作节点。

本次只下载公开文档、检查 JSON 与全部本地 `$ref` 可解析、阅读契约并对照本地代码。没有执行带 Token 的业务查询、Preview 或真实写入，没有修改运行配置或业务实现；接口实际权限、功能开关、部署行为仍需后续联调验证。
