# 多件确认后续：Codex CLI调查运行器

日期：2026-11-15。当前交付为手动调查、独立复核、持久化计划与隔离回放。没有接入小时任务，没有真实发送/改商品/取消/退款/done/release工具，也没有人工批准后的业务执行入口。`awaiting_approval`只表示调查计划可交人审核，`execution_ready=false`；执行前仍需补齐并审核真实API预览。

## 运行结构

Laravel创建有范围的案件和输入快照 → Codex CLI通过私有stdio MCP多轮读取事实 → 本地校验计划 → 另一独立Codex CLI读取原始证据并复核 → 最终事实/运行版本核对 → 私有保存计划与结果。

本地契约或独立复核发现问题时，最多允许一次基于原始证据的修订；修订后仍要重新校验及独立复核。第一份输出、拒绝原因及修订结果分别保留，不通过无限重试筛选一个“成功”结果。

如果独立复核仅因必要证据缺失未通过、其他质量检查均通过，且计划已明确列出缺口，则直接保存`needs_evidence`交人工，不浪费一次无法补证的文案修订。原review.approved仍为false，execution_ready仍为false；不把人工接续当成完整调查获批。存在意图、商品、政策承诺或其他质量问题时仍按review_blocked处理。

仅支持sw的dad/35及ebd/36，明确关联一个多件联系单和HelpDesk原线程。不会使用现有用户配置里的其他MCP、插件、hooks或项目指令。CLI使用`--ignore-user-config --ignore-rules --ephemeral --sandbox read-only`，关闭Shell、图片、网页、apps、hooks和多Agent工具，只注入当前案件的只读MCP。

保留当前运行账号的认证位置，不复制认证文件，不修改HOME或CODEX_HOME。默认只选择性读取当前Codex配置的model、reasoning effort、provider及该provider的连接/认证helper声明，维持已使用的推理通道；不导出Token，不调用或打印认证helper输出，不继承其他业务工具。可以关闭此选择性继承，改用CLI默认通道。原始工具轨迹及诊断日志均为私有，不能粘贴到外部通知。

父进程移除与推理认证无关的继承环境变量；MCP服务自行启动Laravel读取已有业务连接，仅开放限定查询。此设计限制的是模型工具和业务能力；不把CLI的read-only文件沙箱等同于远程系统写权限控制。将来新增写操作必须放在独立执行器，不能给调查MCP加通用HTTP或Shell工具。

环境过滤同时覆盖getenv、$_ENV和$_SERVER，避免Dotenv未写入进程环境却被Symfony再次继承。已有人工接管证据在调查和复核期间保持同一初始值；本轮因复杂度判定产生的人工处理限制单独记录，不伪装成同事新接手。新同事草稿、独立附件事件及当前订单/联系单变化纳入事实失效检查。

## 配置

设置`config/contact_investigation.php`对应的环境项：

| 项目 | 默认 | 含义 |
| --- | --- | --- |
| CONTACT_INVESTIGATION_CODEX_BINARY | codex | 当前运行账号可执行的CLI；开发机已检查0.169.0 |
| CONTACT_INVESTIGATION_CODEX_MODEL | 未设置 | 保留当前配置模型；显式填写时覆盖，模型变更需重新验收 |
| CONTACT_INVESTIGATION_INHERIT_CODEX_RUNTIME | true | 仅选择性继承推理配置，不继承业务MCP/hooks等 |
| CONTACT_INVESTIGATION_TIMEOUT | 600 | 每个调查/复核进程最大秒数 |
| CONTACT_INVESTIGATION_DIRECTORY | storage/app/private/contact-investigations | 单机私有台账与审计目录 |
| CONTACT_INVESTIGATION_LIVE_ENABLED | false | 是否允许手动查询真实SW数据；不包含任何写授权 |

需要PHP、Python3.11+（标准库tomllib）和支持上述选项的Codex CLI。运行账号必须已有可用推理认证；服务账号不能直接假定可使用root的CLI路径和认证。未配置或初始化失败时失败退出，不退回到开放权限模式。

## 隔离回放

下面只使用合成客户、2099年订单和固定工具数据。真实模型可按需要多轮查询，所有期望答案只在验收器中，不在Agent输入或MCP响应中。

```bash
php artisan contacts:investigate ebd20990101-1 \
  --replay=tests/fixtures/customer-contacts/followup/keep-all.json

php artisan contacts:investigation-evaluate --case=keep-all --case=keep-one
php artisan contacts:investigation-evaluate --case=withdrawn-choice
php artisan contacts:investigation-evaluate --repeats=3
```

最后一条会对七个场景各执行三次真实调查及独立复核，可能耗时较长并消耗模型额度。七个场景：原样保留、保留一件、政策问题、改码、撤回旧决定、附条件继续、纯感谢。`tests/fixtures/agents/contact-codex.py`仅为进程协议测试替身，不用于证明真实模型质量。

历史首个真实模型回放发现：合成输入缺少关联工单，Agent正确报告了缺口；本地校验错误地将“客户明确保留”与“执行证据完整”混为一项而拒绝计划。已将意图分类与执行准备情况分开，并补全合成工单字段，历史失败记录保留。不能将这一修复后的验收写成首次全部通过。

另一轮发现模型将内部退款核对项放入“客户未答问题”，并把证据编号混入最终制作要求。已分别明确字段语义及增加禁止内部引用进入制作要求/客户正文的契约检查，支持一次受约束修订。最终意图可以是保留一件，但过去的改码、政策问题或撤回决定必须保留人工接管；验收同时检查决定和接管状态，不仅比较分支名称。

## 真实订单的只读调查

先为实际运行账号配置`CONTACT_INVESTIGATION_LIVE_ENABLED=true`，然后手动执行：

```bash
php artisan contacts:investigate dad20261114-38397 --contact=30 \
  --thread=6f9a8fe4-2387-42e7-9268-7b5b1998acec
```

此示例为已处理历史订单，只用于核查与拟案，不会重发、重复取消或放行。联系单或线程不唯一时必须明确选择，选择也须满足订单和客户匹配，不能跨案件。

同一真实案件的输入指纹和运行版本未变时返回`reused`及`reused_run`，不重复调用模型；`--refresh`才会重新调查。原始模型输出、人工审核仍保留在原run，不能把复用理解为新的审批。回放始终独立运行，不覆盖真实案件台账。

## 查看与状态

```bash
php artisan contacts:investigate --show=这里填写32位run_id
```

`--show`仅读取已存计划、复核和运行状态，不启动模型，也不发送通知。

| 状态 | 含义及处理 |
| --- | --- |
| awaiting_approval | 调查和复核通过，交人审核计划；尚无实际API预览和执行授权 |
| needs_evidence | 可以保留草稿，但有当前事实缺口；先调查/人工核实 |
| review_blocked | 独立复核未通过，不能执行 |
| stale | 调查期间事实或执行框架版本改变，重新调查 |
| failed | 进程、协议、范围或契约校验失败，查看私有证据，不当作成功 |
| interrupted | 原进程中断；下一次拿到订单锁时撤销旧运行的有效状态，重新调查 |
| reused | 复用同事实同版本的旧调查，查看reused_run |

目录保存input、run、candidate、review、分阶段原始证据、CLI事件、私有诊断与实际运行模型/通道/版本元数据。目录0700、文件0600；订单级flock防并发，原子写入并flush/fsync。中断后重新调查会保留旧证据，不自动恢复任何生产写动作。

## 当前能力边界与后续验收

已接入订单/商品/工单/联系单、完整HelpDesk原线程及相关线程、案件内Gmail读取、多件流程政策。当前站点退货政策实时读取、附件内容识别尚未接入本工具集，需要时明确报告缺口、转人工；不能凭其他站点政策或未读取附件拟定实质承诺。

未实现：业务API实际预览、Shell批准后分步业务执行、独立退款任务注册、飞书提醒自动衔接及客户事件驱动唤醒。它们仍按[开发与质量契约](../architecture/2026-11-15-multi-dress-agent-quality-contract.md)分阶段开发。现有首信自动化和半自动操作流程保持当前运行方式。

回放报告区分：协议替身验证、真实模型合成回放、真实订单只读影子运行及生产受控执行。当前阶段不得宣称已达到所有场景与Codex会话同等质量，或后续自动执行已上线。

本轮实现与38项回归、七类分批真实模型回放的实际结果及历史失败见[实现与验证记录](../research/2026-11-15-codex-contact-investigation-implementation.md)。缺证转人工不等于获得执行批准，独立复核结论另行保留；尚未完成同版本各3次回放和真实订单影子验收。

官方用法参考：[非交互执行、JSON Schema与隔离配置](https://developers.openai.com/codex/noninteractive/)、[配置字段](https://developers.openai.com/codex/config-reference/)。这些选项保证运行方式可控制，不替代业务验收。
