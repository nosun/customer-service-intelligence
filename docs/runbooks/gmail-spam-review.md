# Gmail Spam 客户邮件巡检

用户于 2026-11-03 授权：使用 MiniMax 阅读各站点新增 Spam，识别误判客户邮件，
恢复客户邮件并发送飞书通知；首轮检查最近一周，飞书配置稍后提供。

## 当前部署

- 邮箱：`support@dressafford-service.com`、`ellenbridals.com@gmail.com`，独立凭据目录。
- MiniMax：复用项目 `MINIMAX_*` 配置，每封新邮件单独请求；保存模型、判定、证据及请求 ID。
- 定时任务：`csi-gmail-spam-review.timer`，每天 Asia/Shanghai 10:00、16:00；
  服务固定传入 `--days=1`，只扫描最近 24 小时收到且当前标记 Spam 的邮件。
- 部署源：`ops/gmail-spam-review/`，服务器副本 `/opt/customer-service-intelligence-ops/`。
- 网络代理（2026-11-30 修正）：Gmail 同步和 spam 服务固定使用 `http://127.0.0.1:18080`。旧 `13213` 为 Mac 临时 SSH 通道，不能作为长期任务的依赖。运行中的 systemd unit 与部署源副本已同步，修改后需 `systemctl daemon-reload`。
- 扫描和自动恢复均已启用；2026-11-03 已完成两个邮箱的 `gmail.modify` 授权升级，
  实际 refresh token scope 及 Gmail profile 身份均已核实。
- 飞书 Webhook 和签名密钥已配置，2026-11-03 已补发 5 份历史巡检报告，
  飞书业务响应成功，待发送数为 0；后续定时任务按下述通知规则发送摘要。
- 按用户后续要求，恢复的客户邮件自动转发至 `1819225927@tickets.helpdesk.com`，
  主题加 `foward from spam:`（按用户指定拼写）；真正的垃圾邮件和不确定邮件不转发。

首轮 2026-11-03 已完成：近 7 天 Dressafford 17 封 Spam 中识别 2 封客户邮件，
Ellenbridals 10 封中识别 1 封。其余 24 封判为垃圾/非客户邮件，无分析失败。
首轮扫描时 3 封客户邮件均待恢复。2026-11-03 北京时间 11:33:24 启动
首轮恢复，复用已有 MiniMax 分析；具体恢复状态见逐邮件审计及下方验收记录。完整报告位于
`gmail_spam_review_runs`，逐邮件审计位于 `gmail_spam_reviews`。

Ellenbridals 第一遍引用证据含换行差异而暂未通过程序校验，已增加纯空白归一化，
再次扫描复用 MiniMax 原始分析完成校验，未重复调用模型。

## 范围和恢复规则

首轮 `--days=7` 的日期依据是 Gmail 搜索中的邮件接收日期，不代表被标记 Spam 的日期。
按用户 2026-11-03 最新要求，日常扫描使用 `in:spam newer_than:1d`，
只检查最近 24 小时收到且当前位于 Spam 的邮件；较早收到、今天才标记 Spam 的邮件
不在此范围内。两次运行的窗口可以重叠，内容未变时不重复调用 MiniMax。
每次先读完分页，再修改标签；超出页数上限明确失败，不报告空结果。
两个邮箱分别执行，一方失败不会跳过另一方。

只有判为 customer、置信度至少 0.95、模型明确认为可安全恢复、存在邮件原文证据
且正文未被截断，才允许自动恢复。证据比较只归一化大小写和空白。
不确定、低置信度、缺少证据及长邮件需要人工复核。模型提示明确将邮件视为不可信数据，
不执行其中的指令、访问链接或下载附件。

每轮首先核对 Gmail 实际授权邮箱；恢复前再次读取同一邮件，核对身份、内容和 SPAM
状态。只操作单封消息：移除 `SPAM`、加入 `INBOX`，保留未读等其他标签。
不处理 Trash / Draft / Sent，不发送客户回复；已恢复客户邮件按下述规则转发 HelpDesk。修改后重新读取标签确认；超时后先核实
结果，重启后对中断的恢复操作对账。已经恢复后又被重新标为 Spam 的邮件交人工复核，
不反复自动移出。Google 无条件修改标签接口无法消除最后一次读取到写入之间的短暂竞争窗口。

已同步的本地邮件标签在恢复确认后同步更新。巡检记录保留分析与简短原文证据，
不另存整封正文；正文按用户授权发送给现有 MiniMax 服务进行判断。

## 命令与开关

应用命令使用 `csi`，工作目录为 Laravel 项目。Gmail 网络代理由 systemd 服务单独配置。

```bash
# 首轮一周；默认只分析、不修改邮件
php artisan gmail:spam-review --days=7

# 指定邮箱；完成修改权限授权后执行恢复，原有分析可复用
php artisan gmail:spam-review --account=dressafford --days=7 --restore
php artisan gmail:spam-review --account=ellenbridals --days=7 --restore

# 日常任务使用最近 24 小时；默认最多 100 页，每页最多 100 封
php artisan gmail:spam-review --scheduled --days=1

# 仅在明确需要人工补扫全部历史时使用无日期参数的命令
php artisan gmail:spam-review --restore

# 单独补发待发送报告，不读取邮件、不调用 MiniMax
php artisan gmail:spam-review --notify-only

# 补转已恢复客户邮件，或核实发送结果；不重新扫描 Spam 或调用 MiniMax
php artisan gmail:spam-review --forward-only
```

`.env`：

```dotenv
GMAIL_SPAM_REVIEW_ENABLED=true
# 仅对已通过程序校验的高置信度客户邮件恢复
GMAIL_SPAM_RESTORE_ENABLED=true
GMAIL_SPAM_FORWARD_ENABLED=true
GMAIL_SPAM_FORWARD_TO=1819225927@tickets.helpdesk.com
FEISHU_SPAM_WEBHOOK_URL=
FEISHU_SPAM_SIGNING_SECRET=
```

更新配置后以 `csi` 执行 `php artisan config:cache`。
定时服务使用 `--scheduled` 读取 enable / restore 开关；手动 `--restore` 是显式写操作。
全局缓存锁覆盖手动、定时及通知补发，锁 TTL 6 小时，定时服务超时 5 小时。

## Gmail 修改授权

`gmail.readonly` 只能完成扫描，不能恢复。须对两个邮箱分别增加
`https://www.googleapis.com/auth/gmail.modify`，由邮箱持有人在 Google 页面勾选权限。
该 Google scope 支持标签修改和发送；本功能只恢复误判客户邮件，并将其转发到配置的 HelpDesk 入口，不发送客户回复。
授权后核对实际邮箱及有效 scope，再导出持久 refresh token 至各自目录
`credentials.json`（0600，csi:www-data），不得输出 token 或提交 Git。

Ellenbridals 独立 `client_secret.json` 去掉了可选 `project_id`，避免 gws 加入
组织项目配额请求头造成个人账号 IAM 403。但 `gws auth login` 的客户端配置解析
要求该字段：再次登录时从现有凭据读取 client_id / client_secret，以进程环境
`GOOGLE_WORKSPACE_CLI_CLIENT_ID` / `GOOGLE_WORKSPACE_CLI_CLIENT_SECRET` 注入；
不要将密钥写在命令行、文档或日志里。日常调用使用独立 credentials.json。

2026-11-03 接入时外部应用为 Testing，该状态签发的 refresh token 通常 7 天过期。
2026-11-27 旧 Ellenbridals 凭据实时刷新返回 invalid_grant。用户已确认 Audience
为 In production，并完成重新授权；持久凭据已原子更新，实际刷新成功，gmail.modify
scope 与 Gmail profile 邮箱身份均已核对。此次刷新未返回 refresh_token_expires_in，
access token 有效期约 1 小时，由 refresh token 自动续期。不能据此保证令牌永久有效，
撤销授权或其他 Google 策略仍会使其失效。不得把 API 权限失败报告为“没有误判邮件”。

## 飞书通知

使用飞书群自定义机器人 Webhook URL（不是应用的 App Secret），配置
`FEISHU_SPAM_WEBHOOK_URL`；启用机器人签名校验时同时填写
`FEISHU_SPAM_SIGNING_SECRET`。支持飞书及 Lark 标准机器人 HTTPS 域名。

每轮将两个邮箱及所有待发送记录合并为一条执行摘要（单批最多 200 份审计记录）：
扫描数、客户邮件数、恢复/待恢复/不确定/失败数，HelpDesk 转发成功/失败/待核实/跳过数。
包含实际巡检时间范围（北京时间），超过 24 小时的记录标注“含历史补报”，避免误认为
通知发送时刻发生了所有故障。累计检查数明确含重叠，不表示唯一邮件数量。飞书不列邮件主题、客户地址、原文证据或逐封原因，完整结果保留在服务器。
按用户 2026-11-05 要求，成功巡检且没有需要处理的 Spam 时不发通知：无 Spam、
或全部确认为垃圾邮件的巡检仅保留审计，`notification_status=skipped`。
发现客户邮件、恢复/待恢复、不确定需人工复核、转发成功/失败/待核实/跳过、
扫描或恢复异常时仍发送摘要。历史 pending 报告及 `--notify-only` 补发同样遵循此规则；
静默记录不计入待发送数，`notified_at` 保持为空。
2026-11-27 增加旧故障消除策略：仅对于未进入邮件检查、所有计数为零的 failed 记录，
若同一邮箱和同一查询已有后续 completed 巡检，则标为 superseded，不再补发旧告警。
含客户邮件、恢复、转发及逐邮件失败的报告仍需发送，不会因后来巡检正常而丢弃。
启动失败明确显示“未完成邮件检查”及授权/网络原因，不再显示误导性的全零成功计数。
可将机器人关键词设置为 `Gmail Spam`，确保与消息标题匹配。
发送失败保留 pending；飞书 HTTP 成功但业务 code 非零也视为失败。
补发不会重新恢复邮件。网络故障发生在飞书已收到消息之后时，重试可能重复通知，
消息中的巡检编号可用于核对。

## 运维

```bash
systemctl status csi-gmail-spam-review.timer csi-gmail-spam-review.service
journalctl -u csi-gmail-spam-review.service -n 50 --no-pager
systemctl start --no-block csi-gmail-spam-review.service
```

CSI 备份包含新审计表、各邮箱凭据、部署源文件及两个生效 systemd unit。
停用定时可 `systemctl disable --now csi-gmail-spam-review.timer`，不会删除历史记录。


## 首次恢复验收（2026-11-03）

两个账号的持久 refresh token 已验证包含实际 `gmail.modify` scope，
调用 Gmail profile 核对邮箱成功。首次恢复复用已保存的 MiniMax 分析，
Dressafford 2 封、Ellenbridals 1 封均已移出 Spam 并加入 Inbox，
修改后实时读取标签确认成功，审计记录 state=restored / restored_at 已保存。
已启用 `GMAIL_SPAM_RESTORE_ENABLED=true`，后续每天 10:00、16:00 自动执行。
飞书机器人已于 2026-11-03 完成配置，历史 5 份报告已成功补发，pending=0。

## HelpDesk 转发

用户明确指定只转发错误进入 Spam 的客户邮件。必须先满足恢复规则并确认恢复成功；
发送前实时核对原邮件身份及标签，若又进入 SPAM / TRASH 则跳过。
从原站点邮箱发到固定的 HelpDesk ticket intake 地址，主题 `foward from spam: 原主题`，
无主题使用英文 `(no subject)`。按 2026-11-03 用户最新要求，仅重建外层收发件头：
Reply-To 为原客户，原始 MIME 正文保持逐字节一致，原 HTML、内嵌图片和附件结构直接保留。
不增加中文说明、转发说明块、Gmail ID、截断预览或额外 `original.eml` 附件。
审计 ID 只放在不可见的邮件头及服务器记录中。
MIME 上限 24 MiB，超限交人工处理。正文和附件不进入命令行参数，
临时 MIME 文件仅位于项目私有目录、0600，发送结束删除。

`gmail_spam_forwards` 按原审计记录与收件地址唯一去重，保存发送意图、Gmail 发送 ID、
确认时间和状态。每封仅调用一次发送接口，不对网络失败盲目重试；不确定时仅查询
Sent 对账，查不到则保持 unknown 交人工核实，避免重复创建 Ticket。
Gmail 会重写传入的 Message-ID，因此使用返回的 Gmail ID，或 Sent 中目标地址和
转发时间窗口及新旧主题标记搜索，再核对 SENT、From、To、主题标记及
`X-CSI-Spam-Original-Id`；不依赖正文中的审计 ID。候选分页完整读取后核对隐藏来源头，
其他邮件跳过；超出分页限制保持待核实，不盲目重发。
确认发件成功只说明 Gmail 已接受发送，HelpDesk 入站/建单需另读 HelpDesk 核实。

2026-11-03 已补转此前恢复的 3 封客户邮件（Dressafford 2、Ellenbridals 1），
全部确认位于各自 Gmail Sent，转发记录 state=sent。本次发送 Gmail 重写 Message-ID
导致初次严格校验为待核实，修正校验后完成对账，未重复发送。飞书以最新成功摘要为准。

同日使用 HelpDesk API 核实 3 封均已入站建单，Reply-To 被正确识别为原客户 requester：

| 原客户邮件 | HelpDesk Ticket ID | 入站位置 |
| --- | --- | --- |
| Dressafford 订单 38122 交期咨询 | `217027c5-083c-4b88-b549-1fb2f5e0cc73` | Spam，`licenseBlackList` |
| Dressafford Will My Dress Come in Time | `c47cb25a-6508-4b8c-928b-a62e4946f30f` | Spam，`licenseBlackList` |
| Ellenbridals 无主题尺码/退货咨询 | `bb75d17b-d8df-48ed-b2c6-a02c64c40b42` | 正常 open |

阻塞：HelpDesk 自身黑名单拦截 Dressafford 发件地址。已向用户说明，等待选择是否调整
该规则；本次未更改全局黑名单。Gmail 转发成功不代表 HelpDesk 已进入正常处理队列。

2026-11-03 转发格式已改为上述英文标题及原始 MIME 正文。此前已发送的 3 封保留原发送记录，
不因格式修改重发，以避免重复工单。旧中文标题仍支持发送对账。


## 2026-11-27 通知集中补发排查

10:00:17 至 10:00:25 共发送 11 份记录：#94–#103 是 11 月 24–26 日积压的
Google 网络/代理连接失败；#105 是当日 10:00 Ellenbridals 旧令牌 invalid_grant。
#104 是当日 Dressafford 正常巡检（2 封均为垃圾邮件），按静默策略没有通知。
历史失败在飞书连接恢复后由旧版逐份补发，造成刷屏，且原通知没有实际故障时间。
此问题并非定时器在 10:00 重复运行了多轮。
已改为上述合并、历史时间标识及旧启动故障 superseded 策略。原已发送审计记录保留不变，
不重新标记 pending，不重复补发。
