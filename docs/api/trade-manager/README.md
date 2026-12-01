# Seawave Manager Admin API 核查

采集日期：2026-11-12；用途：DressAfford / EllenBridals「联系客户」首轮邮件实施设计。仅执行文档和模板 GET，未执行 Preview、Confirm 或真实发送。

## 文档来源

| 站点 | 来源 |
| --- | --- |
| DressAfford | `https://dad.seawavetech.com/api/admin/openapi.json` |
| EllenBridals | `https://ebd.seawavetech.com/api/admin/openapi.json` |

两站响应字节一致，共用一份原始[openapi.json](openapi.json)：Swagger 2.0，`tradeManager Admin API 1.20.0`，35 个路径，234,016 字节，SHA-256 `5b202bc78d861b5614edd1174c36ef096943854cafb8073c8ff284bd55bd747d`。424 处本地 `$ref` 均已解析核验，无断引用。快照不是实时能力/权限证明。

本机直接无凭据请求得到 403，使用现有站点连接可 GET 成功；文档自身声明该入口公开。请求环境不同，不据此推断文档必然需要鉴权。快照不含本项目凭据。

## 与首轮沟通有关的现有契约

| 方法 | 路径 | 权限 | 关键语义 |
| --- | --- | --- | --- |
| GET | `/email-templates` | `email.read` | 分页，主内容固定 en，language 参数当前不做过滤 |
| GET | `/email-templates/{template_id}` | `email.read` | 模板详情 |
| POST | `/email-templates` | `email.write` | Preview/Confirm，创建手动模板，异步生成配置语言翻译 |
| PATCH | `/email-templates/{template_id}` | `email.write` | Preview/Confirm，自动模板只读，可译字段变化后重新生成翻译 |
| POST | `/emails/generate` | `email.write` | 只允许启用的手动 template；Preview 不落库，Confirm 创建当前 API 用户草稿 |
| PATCH | `/emails/drafts/{draft_id}` | `email.write` | Preview/Confirm，只能修改本人 draft 状态的草稿 |
| POST | `/emails/drafts/{draft_id}/send` | `email.send` | Preview/Confirm，只能从 draft 发送，Confirm 返回 queued |

Confirm 携带 Preview 返回的确认令牌和 `Idempotency-Key`；同一操作超时重试使用相同键及相同正文。不能通过更换键实现自动重发。模板创建参数使用 `category=template`、`is_auto=0`，不创建系统自动邮件或历史 HTML 视图。

模板正文支持受控 `order.*` / `site.*`，禁止 PHP/任意 Blade；具体变量规范见 Manager 内的 `wiki/后台API/邮件模板公共变量规范.md`，本项目尚未取得该文件。`context` 为对象，不等于保证任意新占位符可以渲染。

## 真实只读验证

完整模板列表一次读取 `per_page=100`，两站 `last_page=1`，没有遗漏后续页：

- DressAfford：44 个模板，16 个满足启用手动 template 条件；请求 ID `aaf6741d-3bca-4c2d-bab5-a1664becdb13`。
- EllenBridals：43 个模板，15 个满足同条件；请求 ID `e18008dc-eeee-4c8c-b871-5cda5895883d`。

完整响应保存在服务器 `storage/app/private/manager-research/`，目录 0700、文件 0600；不提交模板原始导出。这里只记录汇总与契约，不将技术可用状态当作业务已批准。

## 用户确认与需补齐的契约

- 用户确认 review 指发送前 Preview 的核对，可由 AI 完成；API 没有承诺逐封人工审批或独立审批队列。
- 用户确认异步 AWS 日志已落 Manager 数据库，目前没有查询接口，可按需要开发。
- 此版本没有草稿 GET 或最终发送/投递状态 API。模型中的 `sent`、`message_id`、`failure_message` 等字段存在，不代表已有可读这些变化的接口。
- 需要新增草稿详情与发送证据查询，验证按草稿、发送尝试及 AWS message ID 的可靠关联。queued、sent、投递到收件服务器、退信、投诉各自记录，不声称客户已读。
- 需要验证 Confirm 绑定的是已复核内容，草稿被修改时能拒绝过期发送；本次未执行写操作，不能宣称已验证该并发语义。
- 模板翻译完成/语言可用性、动态上下文用法、幂等超时恢复与站点发件/Reply-To 路由需在联调中验证。

补齐这些能力不影响先开发只读聚合、策略与 AI 内容复核。完整设计及交付依赖见[Seawave 一期计划](../../architecture/seawave-customer-contact-phase-one.md)。
