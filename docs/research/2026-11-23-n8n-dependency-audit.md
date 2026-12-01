# n8n 依赖核查（2026-11-23）

结论：保留 n8n 实例与其他任务。商品问答改用独立 Codex 调查试运行，不再要求 n8n 可用。

核查来源：运行容器、n8n SQLite 元数据只读查询、Laravel 调度与业务客户端。未读取工作流凭据、未停用实例、未修改工作流。

## 实际工作流

| ID | 名称 | Active |
|---|---|---|
| 97ZWlSbUUKkIcp9f | analysis__qa-analysis-v1 | False |
| HMj4IB3pA7uhmZFW | work__qa-draft-agent-v1 | True |
| csiQaRequests130 | work/qa-draft-agent-v1 request evidence candidate 1.3.0 | False |
| csiQaRequests131 | work/qa-draft-agent-v1 request evidence candidate 1.3.1 | True |
| ticket-draft-v1 | work__ticket-draft-v1 | True |
| ticket-investigation-v2 | work/ticket-draft-v2 | True |

## 其他依赖

- `N8nTicketDraftWorkflowClient`：Ticket Draft 与 Ticket Investigation，后台和重试调度仍引用。运行实例有 `ticket-draft-v1`、`ticket-investigation-v2` 两个 active 工作流。
- `N8nMultiDressWorkflowClient`：多件订单首轮处理有配置/代码依赖，但本次运行库未列出该工作流，不能称为已部署运行。
- 问答分析入口 `analysis__qa-analysis-v1` 仍保留，当前 inactive。
- 原问答 1.3.1 与旧兼容工作流保留，便于审计和回退；切换 Codex 后后台与定时商品问答不再触发它们。

## 可见执行记录

下列计数只代表当前 n8n 数据库保留的执行记录，不能证明未列出的工作流没有历史使用。

| Workflow | Status | 当前保留次数 | 最近执行 |
|---|---|---:|---|
| csiQaRequests131 | success | 34 | 2026-11-22 17:08:18.237 |

保留现有 n8n Token、Ticket 相关调度、容器与数据卷。没有运行容器 down、删除记录或归档其他工作流。
