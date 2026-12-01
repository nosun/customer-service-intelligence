# Seawave 每小时自动首信与半自动接续

2026-11-15 更新：新首信改为 Codex CLI 按具体订单调查拟信，再由独立 Agent 读取原始证据复核；固定模板不再用于模型失败时降级发送。具体组合、服务账号配置、失败处理及只拟信命令见[Agent 首信运行约定](seawave-agent-first-contact.md)。下文模板段落保留历史业务要求，内容生成以该更新为准。

生效授权：2026-11-14，用户要求“每1个小时检查一次，自动处理这两种情况。无需半自动模式”，随后选择“飞书提醒＋Shell（可复用现有巡检机器人）”。这项后续明确授权覆盖下面的首信及受限内部记录，取代旧约定的逐封审批要求；后续客户回复及订单处置仍逐次审核。

## 执行范围

- 仅 `console-new.seawavetech.com` 生产端的 DressAfford（35）和 EllenBridals（36）；MyDorris 不读写。
- 仅 `multi_dress`、`customer_date_before_eta` 的首次联系。两种原因并存时合成一封信，分别写入两个事项，保持整单阻断。
- 固定友好模板，主题 `Important Update About Your Order {订单号}`、署名 Alex，按品牌核验 Gmail CLI 实际账号；不依赖生成式 Agent 临场编写政策或承诺。
- 多件邮件列实际有效商品，说明暂停，请48小时内回复保留计划，不强制只留一件，不披露内部无回复规则。ETA邮件列客户用期和当前预计到货，说明暂停、无法保证赶上用期，并提供继续或未投产取消全额退款选项。它不承诺加急或退款到账时间。
- 原始系统创建、version 1、无人工沟通及接管、已付款、未发货，订单明确待处理/待确认，才可发信。查全同单事项、全部历史、订单备注；comment、风险或其他事项、商品资料缺失、已有联系、日期冲突等转人工。
- HelpDesk 按订单和客户邮箱实时查四个目录，并取当前完整工单；仅严格识别品牌自己发出的原始下单/摘要/付款通知为系统抄送。Gmail 按客户及订单查询所有文件夹和全部历史。缺失、超限或失败不视为没有回复。
- 发送前再次核对事实。持久化单次意图后才调用 Gmail，一次发送后回查SENT、身份、正文及摘要。未知结果只读对账，绝不自动重发。
- 邮件核验后，真实 Console Preview 仅允许追加原备注、记录人 nosun-agent、状态 customer；校验其余业务字段不变和回滚，然后按本次持续授权提交 Confirm 并回读。保持 released_at 空、order.blocked=true。结果未知先对账，不覆盖同事改动。
- 不自动发送后续回复，不自动放行、取消、退款或推进生产。原始两件的48小时规则只生成复核提醒；三件及以上和ETA不因超时解除暂停。

## 部署与状态

独立 systemd oneshot + timer，每个北京时间整点运行；同一服务不重叠，额外用本机文件锁保护手工/定时并发。Persistent 补一次停机错过的检查，不逐小时补发。

该执行器复用项目 Console/Gmail 适配器，使用独立私有文件台账，不启用旧 n8n 多件原型、不迁移其表。旧 `CUSTOMER_CONTACT_SCAN_ENABLED/SEND_ENABLED` 保持关闭，避免两个执行器抢单。

`APP_CONFIG_CACHE` 使用专用不存在的缓存路径，让任务读取现行环境配置，避免受主站旧配置缓存影响；不清空或重建主站缓存。开启须同时有服务环境开关及私有 `authorization.json` 中匹配的授权ID/模板版本。更改模板版本会停止执行，须复核版本及授权范围。

```bash
systemctl status csi-first-contact.timer csi-first-contact.service
systemctl list-timers csi-first-contact.timer
journalctl -u csi-first-contact.service -n 30 --no-pager
cd /opt/customer-service-intelligence
runuser -u csi -- env APP_CONFIG_CACHE=bootstrap/cache/first-contact-runtime.php php artisan contacts:first-round-run
runuser -u csi -- php artisan contacts:first-round-status
runuser -u csi -- php artisan contacts:first-round-status --order=dad20261114-38397
```

默认 `contacts:first-round-run` 是只读 dry run，不发送邮件、通知或写远程Console。它只更新本地检查报告。真实检查由 `systemctl start csi-first-contact.service` 触发。

停用：`systemctl disable --now csi-first-contact.timer`。要阻止任何新的手动执行，同时将私有 authorization.enabled 设 false。已提交 Gmail 的在途请求不会撤回；先回查，不删除意图或手工改为未发送。

私有台账：`storage/app/private/first-contact-automation/`，目录0700、文件0600；订单文件保留事实、冻结邮件、实际预览、授权依据、回执及状态。只在有锁的运行器内修改。已发送的 dad38389/38397 从两次真实执行证据导入，不能当成新候选重发。

## 飞书＋Shell 的后续交互

后续分类及执行演进方案见[多件确认后续工作流设计](../architecture/2026-11-15-multi-dress-follow-up-workflow.md)。它提出简单白名单及复杂情况转人工，尚未替代本节现行的半自动审核范围。

每小时继续只读监控已发送订单。新增相关来信、同事操作、发送/写回不确定或48小时到期形成待审核事件，通过现有巡检飞书机器人提醒；通知不复制客户邮箱或邮件全文。相同事件不重复提醒，新消息会产生新事件；通知失败保留pending并重试，不重发客户邮件。

2026-11-14 按用户补充要求，定时任务仅在有待处理事项时通知：新回复需审核、等待到期、资料或执行异常需核查。无新待办、正常等待、自动首信及内部记录成功、已核实解除的误报均只保留本地记录，不发送例行摘要或成功通知。同一待办首次通知成功后不每小时重复提醒。上线时的一次性启用和更正通知是历史联调记录，不纳入后续定时通知。

1. 飞书提醒包含订单号、触发原因。用户在连接服务器项目的Shell Agent中说：“检查订单 xxx 的客户回复，拟定HelpDesk回复和放行预览。”
2. Agent实时核对HelpDesk原会话、实际客户身份、同事接管、订单和全部阻断，展示客户原话、建议、Alex回复正文及Console实际操作预览。自动转发不能冒充客户本人确认。
3. 用户明确回复：“确认发送订单 xxx 的这版回复并执行所展示的放行。”授权绑定该订单、版本和实际diff；若客户选择不清、ETA变化、取消退款或同事已处理，先澄清或转交。
4. 执行后回查HelpDesk实际sent、Console状态及审计记录，更新待审核事件。无需重复确认已授权且未变化的动作。飞书机器人本身不接收审批或执行命令，通知送达不等于批准。

2026-11-15字段约定：客户明确决定后的半自动接续，须将最终保留/制作的商品、颜色、尺码/明确规格、数量及取消款不制作的结论写入`customer_requirement`（顾客确认后的制作要求），并回读核验，再完成沟通单/放行。`internal_note`仅记录沟通过程、实际执行和待办，不能代替最终制作要求。首轮等待回复阶段不预填客户决定，小时首信执行器仍只写受限内部记录；本约定不扩大无人值守权限。详细规则见[半自动处理手册](seawave-multi-dress-assisted-operation.md#制作要求与内部备注)。

已获人工批准的后续回复经公开消息、实际Alex作者、正文和sent状态核验后，可在私有订单台账记录 `review_acknowledgement`，绑定稳定通信fingerprint及真实回复回执。定时检查遇到相同的已处理消息时保持等待客户，不重复通知，也不重走首信无回复超时分支。Console变更或备注异常仍独立提醒，不能由邮件审核记录解除。

2026-11-15 去重修正：fingerprint版本为`messages.v2`，按Gmail消息ID、HelpDesk工单/消息ID、作者、公开属性、正文、附件及明确发送失败生成，并排序去重。忽略sent/delivered/opened等正常回执、已读及更新时间等元数据和列表顺序；同一消息只提醒一次。新消息（即使文字相同但消息ID不同）、正文编辑或明确发送失败仍提醒。旧已通知记录按原始消息证据迁移并保留通知回执，不因升级再发一遍。已处理或被新版本替代的排队提醒会在发送前跳过。

目前不新增审批操作界面；现有后台待办页可辅助查看，但本任务的权威发送台账和审核入口为私有记录及上述Shell流程。后续可让同一待审核事件支持界面审批，并沿用同样的版本、事实变化及实际预览校验。

## 验证与运行记录

- 已新增并通过19项相关测试、103个断言，覆盖两类与组合模板、系统摘要抄送、人工介入、发送前事实变化、发送未知只读对账、防重、真实预览约束及写回未知不重试。测试使用临时storage及模拟通信，不读取生产凭据或发送真实客户邮件。Pint及systemd unit校验通过。
- 两张真实案例的原始系统创建事实分别回放为 multi_dress / customer_date_before_eta，均正确得到首信资格；不使用当前已处理快照冒充新候选。
- 北京时间2026-11-14 11:03:44—11:04:41，修正摘要抄送识别后的实际自动模式检查成功：完整扫描，无新首信候选，之前两单均识别为已发，状态waiting_customer；执行异常0，待发送通知0。本轮无新增客户邮件、Console写入或放行。
- 初次联调曾将两条订单摘要抄送标为待核查，原因是该系统正文没有订单号。现已按同品牌支持邮箱＋精确订单主题＋唯一原始消息验证，保留原告警审计，明确记录解除原因并通过飞书发送两条更正；没有据此发送后续客户邮件。
- 两品牌Gmail CLI实际profile均匹配配置账号，并通过内存中的OAuth refresh响应核实均已授予Gmail发送权限；凭据和令牌未打印或复制。现有飞书机器人已成功接受更正及启用通知；这证明通知接口接受成功，不证明用户已读。
- `csi-first-contact.timer` 已enable，状态active/waiting，下一次 **2026-11-14 12:00:00 Asia/Shanghai**，之后每个整点执行。任务由Ubuntu systemd运行，无需保持Mac或当前Shell Agent在线。
- 现有每日备份包括项目storage私有台账及整个ops目录；unit源文件同时保存在项目ops和服务器ops。恢复时重新安装service/timer并enable，先保留发送意图执行对账，不能重置为新订单。
