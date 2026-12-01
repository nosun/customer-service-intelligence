# Seawave 首封邮件：Agent 按订单拟信与独立复核

2026-11-15 用户确认：首发邮件调用 Agent，根据多件具体组合拟定。小时任务的新首信入口使用 Codex CLI，固定模板不再作为推理失败时的后备发送路径。已发送订单继续只监控，不重发。

## 流程

系统候选与既有资格校验 → 获取 SW 订单、联系单、工单及 Gmail / HelpDesk 往来 → 程序识别商品组合、实际件数和定制量体数据 → Codex CLI 经案件只读 MCP 调查并拟英文信、中文译文、理由和问题 → 本地验证身份、实际商品明细、暂停和48小时、ETA日期及隐藏规则 → 新的独立 Codex CLI 读取原始证据并复核 → 再次获取订单与最新往来、检查同事活动 → 冻结发送意图、Gmail CLI 单次发送并核验 SENT → 既有受限 Preview / Confirm 记录过程、nosun-agent、等待客户。

发送方、收件人、统一标题由程序确定；署名 Alex。两个 Agent 均需实际读取六项证据工具；只有冻结案件只读 MCP，Shell、任意网络和其他 MCP 关闭。Agent 没有发送、拆分、取消、退款、暂停、放行能力。英文商品明细必须保持与程序生成的核实清单一致。

## 分类与重点

| 分类 | 沟通重点 |
| --- | --- |
| 同款同色同定制规格，多数量 | 温和核对是否有意购买全部，或意外多选，不推定误购 |
| 不同款同尺码 | 保留全部还是仍在选款，可提供选款帮助 |
| 同款不同尺码 | 是否多人购买或不确定尺码，提供尺码帮助，核对每个尺码数量 |
| 同款同色同标准尺码，多数量 | 核对数量及多人/团体用途，允许合理多件购买 |
| 不同定制量体数据 | 核对每件与不同人员、定制数据的对应关系 |
| 规格/单位不明或混合组合 | 询问保留数量与对应规格，不声称尺寸相同 |

礼服件数按 quantity 合计，配件不计入。同一商品行 qty=2 共享这一行规格；跨商品行不能仅凭 Custom Size 标签判同。比较必要量体项目、数值及单位；inch/cm 转换比较，单位不明不推定相等。

重复数量型不机械加入试穿退货说明。款式/尺码选择型仅可使用已有获批的温和提醒及对应品牌政策链接，不编造定制不可退、退款金额等政策。ETA 单独或与多件同时出现时，在同一封信中说明真实用期/ETA、不能保证赶上用期，并提供继续或未投产取消全额退款选项。

统一要求：友好、中立，不强制只留一件；保留48小时回复请求和已核实的暂停说明，不披露内部无回复后生产规则。未经核实暂停的人工联系单不能自动发送。此次不修改 Console 拦截规则、不自动覆盖同事的人工单；指定人工单仍通过会话核查、预览及授权处理。

## 故障、去重与恢复

Agent 超时、限流、结构错误、未读完整证据、独立复核拒绝或要求人工时，不发送，不退回固定模板；保留私有证据，由现有通知机制去重提醒。拟信可能耗时数分钟，发送前重新查邮件及事实，不能沿用拟信前的60秒窗口。出现客户回复、同事活动或商品变化时禁止发送旧草稿。

相同实时输入和运行版本可复用已复核草稿；回放不修改实时索引。发送意图在 Gmail 前持久化，发送结果不明先回查，不重发。已发但 Console 记录未完成只补做待办。无新事项不通知；后续回复继续人工审核，不自动取消、改规格、退款或放行。

2026-11-16：单订单执行异常会保存私有 `failure-{订单号}.json`，记录失败阶段、异常类型、可识别的上游主机及路径、首次/最近发生时间和次数。不保存异常正文、请求参数、认证头或凭据；底层库能提供时才记录数值 cURL 错误码。已发订单的回复巡检读取失败会明确标注为读取未完成，后续小时任务重新读取，不重发首信。下一次成功核查自动标记故障及原告警已恢复，包括核查正常完成后按规则转人工的情况；已通知告警不再发恢复通知，未通知的过期告警跳过。转人工待办仍单独保留，不能以网络恢复代替业务确认。该恢复记录仅描述巡检结果，不代表订单暂停、放行或客户已经确认。

2026-11-16 处理 dad38415：HelpDesk 会将部分 PayPal 自动收款通知的 requester 关联为买家，因此不能仅按客户搜索有结果就判定已有客户沟通。所有结果继续逐张读取完整工单；仅对已核实的中文 PayPal 收款通知进行有条件识别：订单已付款且渠道为 PayPal REST、交易号与付款金额一致、买家邮箱一致、配置的商家收款邮箱一致、来源和唯一原始消息来源均为 `service@intl.paypal.com`、系统创建、没有客服分配或其他人工活动，且明确“买家没有输入任何说明”。未知格式、买家留言、交易号或金额不符、后续客户消息、客服活动等仍阻止自动首信。该通知仅证明付款，不代表接受 ETA、确认规格或授权放行；EllenBridals 尚未配置收款邮箱，不扩展到该站点。

## 回放与只拟信

```bash
php artisan contacts:draft-first \
  --replay=tests/fixtures/customer-contacts/first/identical_custom_quantity.json

php artisan contacts:draft-first dad订单号

php artisan contacts:draft-first --show=32位run_id

# 指定单张候选或已发订单执行；省略 --execute 时只检查。
php artisan contacts:first-round-run --order=dad订单号
php artisan contacts:first-round-run --order=dad订单号 --execute
```

三种命令均不发送、不修改沟通单；replay 仅使用合成数据，show 不再调用模型。另提供 different_styles_same_size、same_style_different_sizes、identical_standard_quantity、different_custom_measurements、eta-only、custom-and-eta 七份合成场景。example.invalid 样例邮箱不用于真实发送。

私有运行目录由 CONTACT_INVESTIGATION_DIRECTORY 指定，保存输入、分类、两阶段工具证据、英文信/中文译文、独立复核、实际模型/通道/CLI版本及故障日志。目录0700、文件0600，不把原始数据或推理认证发到通知。

## 服务部署

测试隔离：项目公共 TestCase 默认禁止未显式模拟的 Laravel HTTP 请求；phpunit 强制清空两组飞书 webhook 及签名配置。测试预期故障时也必须替换通知器，不得借真实机器人验证异常提醒。2026-11-16 曾因授权缺失用例遗漏隔离而发出两条 scheduler 测试误报，原因和修复见[记录](../research/2026-11-16-test-scheduler-notification-leak.md)。

实际服务使用 csi/www-data；将 ops/first-contact/codex.conf 安装为 /etc/systemd/system/csi-first-contact.service.d/codex.conf，复用已配置的 csi 推理环境和固定 CLI，设置独立的 first-contact-agent-runs 私有目录。不假定服务可读 root 的 CLI 或认证，不复制 root 凭据。

必须以实际服务账号验证模型回放后恢复计时器。持续授权的 template_version 需与 config/first_contact.php 一致，保留旧授权记录。用户本次明确指令授权将拟信改为 Agent；既有两类首信、受限过程记录及后续人工审核范围保持适用。

Codex 官方文档：[非交互运行、结构化输出和隔离选项](https://developers.openai.com/codex/noninteractive/)。结构化输出不替代业务验证与独立复核。

本轮代码、50项回归、五类同版本真实模型合成回放及恢复后自动巡检的实际结果，见[实现与验证记录](../research/2026-11-15-agent-first-contact-implementation.md)。
