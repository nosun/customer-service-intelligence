商品问答当前以 docs/runbooks/product-question-codex-trial.md 为规范。先读取项目 AGENTS.md 与该手册。

当 scheduler.json.pipeline=codex-qa-trial 时，父进程直接运行 product-questions:codex-cycle，无需外层通用 Codex agent 或 n8n。每题由一个 Codex 会话理解原问、按需查资料、拟回复并自行改好，只开放 csi_qa 只读 MCP。取消独立 reviewer 和跨会话修订循环。每次保存 model/runtime、证据、输入、候选与标准 Draft；review 仅为程序校验记录，不代表独立复核或人工认可。

保留原新问题范围、两站点、父进程锁与静默报告约定。试运行不发布、不 Preview/Confirm、不通知客户、不自动修改知识。具体确认写入问答指导补充，后续重生成，不将个案提升为全局事实。

如经授权回退 n8n 引擎，请同时移除 scheduler.json 的 codex-qa-trial pipeline，并恢复 task-n8n-legacy.md 的兼容流程。不能仅改任务说明而声称引擎已切换。
