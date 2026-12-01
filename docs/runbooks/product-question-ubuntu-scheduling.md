# Ubuntu 问答每 6 小时调度

> 2026-11-23 更新：商品问答已采用 `qa-codex-simple-v2`，每题一个 Codex 会话按需查资料并成稿，取消独立 reviewer 和跨会话文案修订。当前仍只写草稿、人工最终发布。规范以 [Codex 简化试运行手册](product-question-codex-trial.md) 为准；下文 n8n 流程保留为历史与回退说明，其他 n8n 任务保留。

2026-11-14 用户要求将 Mac 上的问答定时巡检迁至本机，每 6 小时运行，无需主动通知。业务范围继续按[问答监督巡检约定](product-question-supervised-automation.md)：DressAfford / EllenBridals、固定起点 `2026-10-27T11:16:56Z` 后的新问题、独立复核、人工最终发布。

## 运行方式

`csi-qa-automation.timer` 按 Asia/Shanghai 每天 01:00、07:00、13:00、19:00 触发 `csi-qa-automation.service`，与原有 00:00、06:00、12:00、18:00 的全站问答同步错开一小时。服务以 `csi:www-data` 运行 `ops/qa-automation/run.py`，由独立 Codex 非交互进程执行 `ops/qa-automation/task.md`。模型沿用部署时当前 Codex 的模型与 OmniRoute Responses 通道；凭据经私有管道读取现有 Laravel `services.omniroute.api_key`，不复制 root 的认证文件，不在命令行、日志或文档打印密钥。

独立 Codex 配置和会话位于 `/var/lib/csi-qa-codex`（0700），可执行文件固定在 `/opt/customer-service-intelligence-ops/qa-automation/codex`，与交互用户的 Codex 配置和会话分开。服务不加载交互用户的业务 MCP 凭据，巡检沿用 Laravel 已有按站点限定的业务客户端和 n8n 入口。交互用户的 Codex 升级不自动替换这个固定副本；维护时应先验证副本的模型、工具及独立复核能力。

Scheduler 启动前检查持久 state 的固定新问题范围。父进程通过原有 `storage/app/qa-automation/run.lock` 目录排他取锁，子进程复用同一 owner token；与旧巡检发生重叠时跳过，不抢锁。父进程在正常退出、失败或超时后释放自己持有的锁。陌生或遗留锁不能自动删除，须先核实原进程状态。最长运行 90 分钟，systemd 的 100 分钟超时为兜底。

`Persistent=true` 会在服务恢复后补触发一次；实际漏过几个时段仍如实记录，不伪造多轮已执行。扫描使用固定新问题起点及持久去重状态，补查中断期间的新问题。

## 查看结果

```bash
systemctl status csi-qa-automation.timer csi-qa-automation.service
systemctl list-timers csi-qa-automation.timer --no-pager
journalctl -u csi-qa-automation.service -n 30 --no-pager
cat storage/app/qa-automation/latest.json
```

`latest.json` 指向最近本机任务的 `review.md`。每轮目录沿用 `storage/app/qa-automation/YYYY-MM-DD/HHmmss/`，包含 `run.json`、`reviews.json`、`review.md`、`state-before.json`、原始证据、Codex 事件/错误日志及最终摘要。目录及新日志为私有权限，不映射到网站公开目录。

退出码 0 表示报告完成验证或有其他巡检持锁而跳过；部分失败、模型失败、超时、缺报告或 state 未更新均返回非零。部分证据不会因失败删除，失败原因写进本轮报告和 systemd 状态。报告区分同步失败、无新问题、生成失败、独立审核不可用、业务缺口、后端阻止和可审核答案。无新问题也保留两站同步及扫描明细。

所有结果和异常只落本机，`notification_decision=DISABLED_BY_USER`，不主动发聊天、飞书、邮件或 webhook。用户在后台查看 Draft 和报告，最终 Preview/Confirm 仍由用户执行。

## 维护与迁移归属

```bash
# 只检查本地依赖，不调用模型或业务接口
runuser -u csi -- env CODEX_HOME=/var/lib/csi-qa-codex /usr/bin/python3 ops/qa-automation/run.py --check

# 手动启动完整一轮；与 timer 共用服务和运行锁
systemctl start --no-block csi-qa-automation.service

# 停止后续自动触发；不停止已在运行的一轮
systemctl disable --now csi-qa-automation.timer
```

版本化服务源位于 `ops/qa-automation/`，部署源备份位于 `/opt/customer-service-intelligence-ops/qa-automation/`，生效副本位于 `/etc/systemd/system/`。修改服务后运行 `systemd-analyze verify`、`systemctl daemon-reload` 并核对下一次触发时间。

`storage/app/qa-automation/scheduler.json` 记录当前调度归属为 `ubuntu-192.168.3.226` 及关闭通知策略。旧 Mac 的定时任务按更新后的巡检手册，在读取本机归属后退出。服务器不能证明 Mac 上的原 timer 已关闭；须在 Mac 定时任务界面核对并停用原任务，服务器保留共享锁及语义去重保护。

本实现使用的 Codex 非交互执行和本地输出方式见 [OpenAI 官方文档](https://developers.openai.com/codex/noninteractive/)。
