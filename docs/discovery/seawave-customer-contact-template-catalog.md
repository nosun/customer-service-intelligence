# Seawave 首轮沟通模板与 Dorris 样本收集清单

日期：2026-11-12。状态：待业务审核的模板规格与收集清单；没有在 Manager 创建或发送。

**2026-11-13 调整：当前只完善多件确认首轮邮件，以[多件专用规格和文案](../architecture/seawave-multi-dress-first-email.md)为准。** 本文日期冲突、测量/长度、设计等模板保留为资料，不进入当前开发、发信或 comment 处理范围。

同日已收到用户提供的两封 DorrisWedding 多件实际邮件，见[样本分析与采用边界](../research/2026-11-13-multi-dress-email-template-reference.md)。主要差异为商品清单，首信完善为政策说明、商品核对及保留选择。用户随后明确要求告知暂停和 48 小时回复期限；内部仅两件无回复可按正常流程进入生产，三件及以上继续暂停，邮件不披露超时处理。保留一件取消其余不作为默认选择。下列早期多件原型由专用规格中的新稿替代。

配套[一期实施计划](../architecture/seawave-customer-contact-phase-one.md)。Dorris 样本只用于提取沟通结构和理解边界，实际模板在 DressAfford / EllenBridals 的 Manager 分别登记，多语言由 Manager 生成。两站品牌、签名、政策、发件人和模板 ID 分别核验。

## 1. 收集依据与优先级

[Dorris 研究](../research/2026-11-12-mydorris-customer-contact-workflows.md)覆盖 470 条事项、278 笔订单：多件 89 笔、日期冲突 33 笔、备注 128 笔（类型可重叠）。35 条人工事项中，材料/无法制作 10、重复或多件 8、测量 7、领口/内衬 4、颜色 2、配件 2、日期 1、发货前照片 1。以下是据此归纳的模板候选，不代表已获得 Dorris 正式模板正文或每类均已批准。

Seawave 2026-11-10 样本只有 20 条事项，不能用 Dorris 类别比例估算 Seawave 自动化率。2026-11-12 进一步只读核对 Seawave 两站 Manager 模板：DressAfford 共 44 个、EllenBridals 共 43 个，已有多件、测量、裙长、颜色等模板，需规范化适用规则及正文。

| 优先级 / 建议业务键 | 常规场景 | 首信必须问清 | 一期安排 |
| --- | --- | --- | --- |
| P0 `cc_multi_confirm_v1` | 一单多件礼服 | 当前清单是否全部需要；只保留部分时明确商品、尺码、颜色和数量 | 第一批启用候选 |
| P0 `cc_event_eta_confirm_v1` | 使用日期早于当前预计送达 | 日期是否填对、最晚可接受哪天、当前预计是否不合适 | 第一批之后启用，ETA 口径先核实 |
| P0 `cc_multi_event_confirm_v1` | 多件与日期同时存在 | 同一封逐项问清保留清单及日期 | 防止拆成两封；可基于批准段落组合，但组合结果也需批准 |
| P0 `cc_measurement_clarify_v1` | 尺寸缺失、数值疑似填反、单位不明 | 哪件商品、哪个测量值、单位及重新测量项目 | 先开放有限的、可验证缺项，不能由 AI 判断身体比例并改值 |
| P0 `cc_length_clarify_v1` | “短一点”、身高与裙长不明、鞋跟问题 | 测量起止、所需长度、单位、是否含穿鞋/鞋跟 | 测量指导必须使用已批准站点说明或示意图 |
| P1 `cc_design_scope_clarify_v1` | 提高领口/后背、去拖尾、内衬覆盖 | 目标商品、部位、期望变化、参考图与数值 | 首批先生成建议；可做性和额外费用由跟单确认 |
| P1 `cc_color_lining_clarify_v1` | 面料、里衬、腰带等颜色不明确 | 各部位分别用什么颜色、是否选择现有选项 | 不把 “As Picture” 或 ivory/nude 自动等同 |
| P1 `cc_duplicate_order_confirm_v1` | 同客户两笔相似订单 | 是否两笔都要，各订单分别保留什么 | 与一单多件区分；须核对两笔订单及已生产情况 |
| P1 `cc_factory_limitation_options_v1` | 面料缺货、无法还原、只能特定颜色 | 对已核实可选方案的选择 | 人工发起；方案/退款依据先核实，不进入新单首批自动发送 |
| P1 `cc_accessory_match_clarify_v1` | 配件款号不明、不兼容、补款用途 | 关联礼服/原单、具体配件或服务用途 | 不将 Service 数量算作礼服，不猜对应型号 |
| 后续 `cc_preship_photo_review_v1` | 制作完成后照片确认 | 对指定照片和具体问题的反馈 | 超出新单首轮，一期仅收集参考 |

清晰完整的备注采用内部中文交接格式，无需为“已收到备注”另外发送模板信。风险核验、付款证明、无回复取消、自动退款、催办模板不纳入一期客户发送。

## 2. 首批邮件原型

以下方括号是**业务规格中的示意变量**，不是已确认可用的 Manager 占位符。正式登记时按 Manager 公共变量规范映射 `order.*` / `site.*`，动态商品清单和具体问题通过验证后的上下文生成，并对实际草稿复核。不得直接执行历史 Blade/PHP。

### A. 多件确认

主题建议：`Please confirm the items in order [order number]`

> Thank you for your order [order number]. Before we proceed, please confirm whether you need all of the dresses listed below.
>
> [Verified dress list: item reference, colour, size, quantity]
>
> If you would like to keep only some of these items, please tell us which items and quantities you would like to keep.

必要信息：当前有效礼服清单、数量、款号/订单行标识、尺码、颜色。衣袋/腰带可另列“不在礼服数量中”的相关商品，不能混算。不要重复问已有明确活动日期；若确有冲突，改用组合模板。不在这一封中承诺取消、退款比例或制作已经暂停。

### B. 活动日期与预计到货冲突

主题建议：`Please confirm the date needed for order [order number]`

> The event date entered for your order is [event date]. The current estimated arrival is [estimated arrival date or range], which is later than that date.
>
> Could you please confirm your event date and the latest date you could accept delivery? If the current estimate would not work for you, please let us know so our team can review the available options.
>
> The arrival date is an estimate, rather than a guaranteed delivery date.

必要信息：客户使用日期、当前预计送达及其来源/读取时间，日期用不歧义的表达。预计发货日不能代替预计到货。当前估算缺失或已失效时先核查，不发送这个模板；不承诺赶上活动、不预设可加急或全额退款。

### C. 多件与日期组合

主题建议：`Two details to confirm for order [order number]`

> Before we proceed, could you please confirm the following details?
>
> 1. Items: [Approved multi-dress question and verified dress list]
> 2. Date needed: [Approved event-date question with verified dates]
>
> Please include your answers to both questions so our team can review the next steps.

只包含实际未解决的问题。备注另有测量缺项时，需使用已审核的扩展结构，或交人工整合；不能漏掉备注，也不能为同单再发独立首信。

### D. 测量缺项或单位确认

主题建议：`A measurement to confirm for [item reference]`

> To help our team understand your request for [item reference], could you please confirm [specific measurement] and whether it is in centimetres or inches?
>
> [Approved measurement instruction or reference link]
>
> We currently have [recorded value and unit, if present]. Please recheck this value using the instruction above and let us know the correct measurement.

必须指明商品及具体项目；不因“看起来不合理”自动调换胸围/腰围。若根本没有数值，不说“请复核已提交数值”。多处疑问应逐项列出，不让客户笼统回复 yes。

### E. 长度和鞋跟确认

主题建议：`Please clarify the requested length for [item reference]`

> We would like to clarify your note about the length of [item reference]: “[short relevant excerpt]”.
>
> Please provide [the approved measurement, including its start and end points] in centimetres or inches, and confirm [the relevant shoes or heel-height detail required by the measurement instruction].

所需测量类型由站点正式说明决定。不能把身高当裙长，把 hollow-to-floor 和 hollow-to-hem 混用，或在客户确认长度已含鞋时重复加鞋跟。文字与示意图不一致时转人工。

### F. 设计/遮盖范围澄清

主题建议：`Please clarify your request for [item reference]`

> We would like to clarify your request for [item reference]. For [neckline, back, lining or other specific area], please describe [the exact missing detail], and provide [an annotated reference image or measurement, if required].
>
> Once these details are clear, our team can check the request and confirm what is possible.

这是理解请求的模板，不宣称“已同意定制”或“不可退换”。客户要的是部位/遮盖范围时不能仅回复通用“加内衬”。首批默认只形成建议；待有限适用场景核实后再启用。

## 3. 内部中文交接原型

清晰备注可直接形成以下结构，完整内容保存在 CSI 并在受控范围内合并到 `customer_requirement`；`internal_note` 只简述本次动作和下一岗位：

```text
目标商品：明确的订单行/款号；不猜测未注明的商品。
客户原意：中文逐项转述。
关键参数：数值、单位、测量起止、是否包含鞋跟；不做未经核实的补值。
不变项：客户明确要求保持的颜色、款式或其他细节。
待核实：制作能力、费用、图片含义或缺项；无则写无。
下一步：跟单核实/接收；本记录不代表已发布、已分配或已确认可制作。
证据：contact_id、原文片段引用、版本及关联图片。
```

不要在每张按服务数量展开的事项重复创建同一跟单任务。新旧指令有替代关系时保留来源与版本；最新人工确认优先于旧的 AI 摘要。

## 4. 现有模板的可复用部分和问题

2026-11-12 两站实时 Manager 查询中的以下 ID 分别在各站独立有效；未来调用仍必须带站点，不能把此表作为永久跨站 ID 映射。

| 当前模板 | 两站当前 ID | 可提取内容 | 需要改造 |
| --- | ---: | --- | --- |
| `Multiple Dresses` | 27 | 多件确认的基本目的 | 固定 Josh 署名、默认再问活动日期、退货口径；应聚焦当前商品和未解决问题 |
| `measurements confirmatio` | 22 | 复核测量值 | 需明确具体疑点/单位，不能每封都说工厂已判断有问题 |
| `hollow to hem` | 20 | 索取具体裙长信息 | 必须绑定站点测量说明及起止、穿鞋口径 |
| `Special Request with Standard size` | 26 | 备注确认的入口 | 正文直接承诺可做并声明不能退换，不可用于通用设计澄清 |
| `Color Confirmation` | 19 | 分部位颜色询问 | 不应对所有 As Picture 订单默认追问，不推定全裙/里衬/腰带同色 |
| `Some Item is Not Available` | 31 | 有问题商品的选项询问 | `xxx` 必须替换，替代品和取消/退款选项均先核实 |

历史导入 CSV 的模板 ID 属于其来源上下文，**与当前站点 API ID 不通用**。例如历史索引中的 `orderEventDateConfirmation` 为 41，而本次两站同名模板为 40，且是自动 HTML 模板，不可通过智能邮件接口直接使用。名字相似也不代表内容适用。

## 5. 希望业务方优先补充的材料

第一批优先收集六组：**多件、日期冲突、尺寸/单位、裙长/鞋跟、领口/内衬等设计澄清、重复订单**。每组先给 1–2 份当前仍在使用的模板或脱敏邮件，再选一个有歧义/处理不顺的例子；不必一次整理全量历史。

每份尽量附上：

1. 模板名称、来源站点、当前是否使用；若有 Manager 模板 ID 一并注明。
2. 适用和不能使用的情况，发信前需要查什么事实。
3. 实际正文、常见改动、必须让客户回答的问题。
4. 客户典型回复、同事如何转中文/交跟单；这些回复只用于学习和离线验收，一期不接续执行。
5. 若含退货、退款、定制限制或到货承诺，说明是否为当前该站正式政策。

使用[邮件模板登记表](templates/email-template-record.md)即可。资料可脱敏，保留问题、数值/单位、往返逻辑和最终动作；去掉客户姓名、邮箱、地址、支付信息。Dorris 文案经审核后改为 Seawave 两站模板，不能顺带在 Dorris 创建、修改或发送。
