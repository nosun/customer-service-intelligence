# Gmail CLI 首轮发信验证

日期：2026-11-12。用户明确授权向指定个人测试地址发送一封邮件，评估能否简化 Seawave「联系客户」首轮流程。本次未对客户订单执行发送，未修改 Console 业务记录，未启用定时或批量发送。

## 已完成的真实测试

- Gmail 账号：`support@dressafford-service.com`，发送前通过 `users.getProfile` 核实身份。
- 收件人：用户指定测试地址；仅一个收件人，无 CC/BCC。
- 测试编号：`CSI-GMAIL-CLI-20261112-041059`。
- 主题：`Gmail CLI 发信测试｜nosun-agent｜CSI-GMAIL-CLI-20261112-041059`。
- 通道：现有 `GwsClient::sendMimeFile`，底层 `gws gmail users messages send` 上传 RFC822 MIME；未使用 Manager 邮件接口。
- 单次发送，无自动重试；Gmail 返回消息 ID 和线程 ID 均为 `1a1cdf3ad397e3c4`。
- 2026-11-12 12:12:27 Asia/Shanghai 回查通过：消息 ID、SENT 标签、发件人、收件人、主题、规范化换行后的正文及自定义测试标识均一致。
- 初次校验发现 Gmail 替换了提交的 RFC822 `Message-ID`，随后仅执行只读回查，以返回的 Gmail ID、自定义标识及内容核实成功，没有重发。
- 私有 MIME 和动作记录位于 `storage/app/private/gmail-cli-tests/`，目录 0700、文件 0600；不提交原始测试文件。

以上证明 Gmail 已接受发送且邮件在发件箱可核验，不能证明收件箱到达、客户阅读、回复转发至 HelpDesk 或完整生产流程可用。EllenBridals 本轮没有发送测试。

## 对一期方案的影响

**Gmail CLI 适合作为首轮发送的优先实现方向。** CLI 底层仍使用 Gmail API；简化的是不依赖 Manager 的邮件发送接口和待开发的异步状态查询。

建议发送流程：

```text
Console 同单聚合
→ 按策略选择站点及场景模板
→ 填充事实和准备目标语言正文
→ 独立 AI 复核实际待发内容，程序校验收件人和关键事实
→ 固化内容及发送意图
→ Gmail CLI 单次发送
→ 用返回消息 ID 回查 SENT、实际内容和线程
→ Console 追加内部备注，recorder=nosun-agent
→ 首轮结束，回复由同事在 HelpDesk 接续
```

| 能力 | 使用 Gmail CLI 后 |
| --- | --- |
| 邮件传输 | 复用现有已授权邮箱和发送适配器 |
| 发送结果核验 | 直接读 Gmail 已发送消息；不依赖 Manager/AWS 日志接口，但仍不等于投递证明 |
| 内容审核 | 保留 AI 独立复核；Gmail 直接发送没有 Manager Preview/Confirm，必须在 CSI 中绑定审核后的内容摘要和动作授权 |
| 模板与多语言 | Gmail 不提供 Manager 的模板/翻译能力；复用现有素材，首批只维护必要的已批准版本，不因此建设完整模板管理系统。若继续用 Manager 生成正文，则只替换发送通道 |
| 去重与重试 | 保留同单首轮唯一键、动作日志、发送前落库和结果未知处理；Gmail send 无幂等键，超时先核对，不盲目重发 |
| 人工接续 | 仍通过现有 Gmail → HelpDesk 路由；需用此测试线程的真实回复验证，不自动发后续邮件 |

本次发现的 Message-ID 替换说明：不能假设客户端自定 Message-ID 恒定，更不能用它实现服务端幂等。可靠记录返回的 Gmail ID、实际 RFC822 Message-ID、线程 ID和本地首轮动作标识；超时无返回 ID 时按有限范围查询候选，再核对标识与内容，查不清保持 unknown。

## 正式启用前剩余验证

1. 用户实际收件，回复后核对 Gmail 入站及 HelpDesk Ticket 关联；不自动响应该回复。
2. 核实两站各自的发件身份、签名、Reply-To；EllenBridals 独立账号单独验证，不共用 DressAfford 身份。
3. 按一期计划完成同单聚合、历史基线、策略及模板审核、内容冻结、发送去重和 Console 版本保护。
4. 验证发送成功写回失败只补写记录，超时结果不明不重发，人工接管后不发送待执行首信。

测试成功不自动启用客户批量发送。MyDorris 继续仅供只读学习。主实施规格见 [Seawave 一期计划](../architecture/seawave-customer-contact-phase-one.md)。
