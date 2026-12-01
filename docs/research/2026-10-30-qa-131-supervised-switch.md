# 问答默认流程切换至1.3.1：人工审核试运行

2026-10-30，用户在已知完整固定回放发布验收尚未完成的背景下明确要求「切换 1.3.1 吧」。按该授权，将当前部署的问答默认生成流程切到1.3.1；生成草稿后继续人工最终审核和发布。

## 实际改动

- 当前部署设置 `N8N_PRODUCT_QUESTION_WORKFLOW_VERSION=1.3.1`，重新生成配置缓存。其他部署未配置时保持1.1.0兼容回退。
- 后台生成入口和现有两站巡检runner均通过 `N8nProductQuestionDraftService::defaultWorkflowVersion()` 选择版本。旧常量保留为兼容值，不再用来选择当前部署的默认版本。
- `ProductQuestionDraftInput` 缺省使用当前配置版本及其注册prompt版本。1.3.1对应 `n8n-qa-requests-v1`；避免新请求在创建和n8n租约时因prompt版本不同被误判stale。
- 注册1.3.1为active，1.1.0为deprecated回滚版本。n8n已运行的 `csiQaRequests131` 独立Webhook继续使用；没有改写其冻结定义。
- 记录 `replay_metrics.supervised_trial`：用户授权、版本、checksum、备份位置、`full_release_gate_passed=false`，不伪造通过报告；正常 `n8n:register-workflow --status=active` 的发布验收约束未修改。
- 所有生成结果继续 `requires_human_review=true`，工作流 `allowed_actions=[]`。没有调用Preview/Confirm、发信或发布客户回答。

## 切换前检查与备份

- Laravel queued/running草稿请求、n8n运行/等待执行均为0。
- n8n运行中1.3.1节点与连线均与仓库冻结文件一致，Webhook已启用。定义checksum：`2e71968f61e44b8e618410fc7674cc21d1fbc96bf00b72f5cbdfc5199072a95b`。
- Laravel及n8n SQLite一致性备份均 `integrity_check=ok`，并保留切换前配置、生成入口及巡检脚本。备份位于私有目录 `storage/app/private/qa-switch-131-20261030/`，内含敏感配置，不对外发布。
- 配置缓存重建、PHP-FPM重载及队列worker重启完成。PHP-FPM、worker和scheduler timer均active。

## 验证方法

新增测试验证切换配置后：默认输入与prompt采用1.3.1、请求契约生效、旧版本显式请求hash不变、Webhook指向v131。测试环境固定默认1.1.0，防止开发/部署环境试运行开关污染已有版本回归；新测试显式切换1.3.1。

实际验证使用隐藏回放，对原问题和现有商品快照运行新默认流程，不更改原问答。分别核对DressAfford #916常规长度调整和DorrisWedding #5660去除内置胸衣边界；结果及执行标识记录在同名运行核验JSON和私有原始文件中。

实际结果：

| 问题 | 执行 / 草稿 | 结果 |
| --- | --- | --- |
| DressAfford #916 | Execution 828 / Draft 504 | generated，安全提示与缺失事实均为空。后端以121v2支持长度请求；保留标准尺码其余数据、区分身体与成品长度、指导无跟鞋及目标前后摆备注。 |
| DorrisWedding #5660 | Execution 829 / Draft 505 | blocked。提高方领由122v2支持；去内置胸衣是独立未确认请求，后端未放行。 |

两条均继续要求人工审核，原问题答复及状态未改变；回放完成后queued/running为0，健康检查通过。切换前后程序验证均为437项测试、3,374个断言通过，Pint和diff检查通过。脱敏结果见 `resources/data/product-question-131-switch-verification-20261030.json`。这两条是已知场景冒烟，不是盲测或人工验收通过率。

## 后续观察与回滚

沿用DressAfford/EllenBridals新增问题范围及最终人工发布。观察初稿可用、实质修改、系统误拦截、真实待核实和执行失败，记录实际流程及知识版本；隐藏回放不计入真实新增问题分母。完整发布验收仍未完成，不宣称达到80%或已经获准自动发布。

如需回滚：先停止新触发并等待已有请求结束；将1.3.1注册改回evaluating、恢复备份中1.1.0的注册状态及指标，再将部署配置版本设为1.1.0、重建配置缓存并重载PHP-FPM/worker。核对一次旧版隐藏回放。不要整库覆盖恢复而丢失切换后新增数据，也不要拿未完成的1.3.1验收记录冒充通过报告。

本次只切换现有生成入口与巡检runner的默认版本，没有更改Mac侧Codex定时任务的启用状态和频率。
