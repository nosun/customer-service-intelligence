# DressAfford 取消与退货政策依据

## 文档状态

- 站点：`dressafford.com`
- 政策类型：取消、退货与退款
- 官网读取时间：取消政策2026-10-12；退货政策2026-11-11重新读取（Asia/Shanghai）
- 用途：客服判断、案例标注和 AI 回复草稿的候选政策依据
- 审核状态：10% restocking fee已于2026-11-11由用户确认并授权更新；2026-11-14用户确认 Seawave 订单“待处理／待确认”代表未进入生产、可以取消并全额退款；其余未决项仍按原清单核实。

本文件保存官网公开政策的结构化快照，但不等同于已经批准的内部操作流程。客服或 AI 在引用前仍需核实订单、生产、发货、签收、商品类型和历史沟通；涉及下文标出的冲突、例外或政策未覆盖情形时必须转人工。

## 来源与完整性

| 政策 | 官网来源 | 抓取页面 SHA-256 |
|---|---|---|
| 取消政策 | <https://www.dressafford.com/article/cancellation-policy.html> | `4490e23bc85ed61b23463177997c8e23298af2559622e325586aaf42f2f3b994` |
| 退货政策 | <https://www.dressafford.com/article/return-policy.html> | `5f17bc25ea501b7e0c820bdec4660ac15d28e3ed12a71af07aed66e767311973` |

官网页面没有提供政策版本号或生效日期。以上哈希只用于识别本次读取的完整 HTML 版本；执行具体决定前应重新检查官网是否变化。

## 取消政策

### 2026-11-14 用户确认的内部状态口径

用户明确确认：“目前待处理、待确认的状态就是未进入生产环节，可以取消，全额退款。”

在当前 Seawave 客服流程中，源系统订单状态明确为待处理或待确认时，可据此认定未进入生产，邮件可提供“取消并全额退款”的选项，无须因 API 缺少独立 production_started 字段而搁置该结论。这里指订单的业务状态，不是单独的沟通单 service/customer 状态；不能仅凭未发货推导。工单产品状态的泛化文字不再单独否定这个已确认的订单状态口径。

发送前仍读取最新订单状态；取消及退款是独立执行动作，须核对客户选择、订单及现有退款，遵循实际预览和人工授权。该业务解释不等于开启自动取消／退款，也不代表已经执行。本补充不解决已进入生产订单的计时冲突，不能套用为其他状态一律全额退款。

### 可直接提取的规则

| 条件 | 商品价退款 | 运费退款（含已选 ShipSafe） | 加急费退款 | 处理结论 |
|---|---:|---:|---:|---|
| 尚未开始制作 | 100% | 100% | 100% | 可以取消并全额退款 |
| 表格所述第一个 24 小时窗口 | 100% | 100% | 100% | 可以取消 |
| 表格所述 24–72 小时窗口 | 80% | 100% | 100% | 可以取消，商品价部分扣除 |
| 表格所述 72 小时以后 | 60% | 100% | 0% | 可以取消，商品价部分扣除且加急费不退 |
| 已发货 | 不适用 | 不适用 | 不适用 | 不可取消，应改走适用的退货判断 |

客户须尽快发送取消申请至 `support@dressafford-service.com`，邮件中包含订单号和取消原因。官网称开始制作时会发送自动邮件通知客户。

### 必须核实的事实

1. 订单号与申请取消的具体商品。
2. 订单确认时间及其时区。
3. 当前订单业务状态；Seawave 待处理／待确认按上方用户口径认定未进入生产，其他状态继续核实实际制作及通知时间。
4. 是否已经发货。
5. 商品价、运费、ShipSafe 和加急费各自金额。
6. 是否已有客服承诺、特批或退款记录。

### 需要业务确认的冲突

官网同一页面存在计时起点冲突：

- 桌面端表格写的是订单确认后 24 小时内、24–72 小时、72 小时以后（`of confirmation`）。
- 移动端表格写的是收到开始制作通知后 24 小时内、24–72 小时、72 小时以后（`upon notification of tailoring`）。
- 表格前的说明又称，开始制作后按照制作工时计算退款。

这三种表述可能产生不同退款金额。在业务方明确唯一口径前，系统不得仅凭订单确认时间或通知时间自动计算退款；应展示两种可能结果及原文证据，交由人工确认。

## 退货政策

### 可直接提取的规则

1. 客户须在收到商品后 14 天内联系 `support@dressafford-service.com`，提供订单号并申请退货批准；未事先批准的退货不接受。
2. 获得批准后，客户须在 7 天内寄出商品，填写退货表，并把退件追踪号邮件告知客服。
3. 官网要求使用当地邮局寄回，明确不接受 UPS、DHL 和 FedEx。
4. 退件须保留吊牌，未穿、未洗、未改、无损，且没有香水气味；不满足时可拒绝退款。
5. 商品送达并检查后处理退款；官网提示银行处理退款请求需要 8–10 天。
6. 符合条件的退货退款会扣除10% restocking fee用于处理费用；原运费、加急费和政府关税仍不退。官网full refund措辞须与新增费用一起解释，不可单独承诺商品价全退。
7. 不支持“多买一留一”，也不提供直接换货；no dresses in stock for exchange or do restocking并不是免除restocking fee的依据。

### 不可退换商品

- 所有定制商品。
- 礼品类商品。
- 孕妇装。
- 个人护理类商品，包括内衣、泳装等；因卫生原因属于最终销售。

官网同时要求所有退回商品保持原始状态。

### 必须核实的事实

1. 订单号、退货商品及商品分类。
2. 商品是否定制、礼品、孕妇装或个人护理类商品。
3. 签收时间、申请批准时间和批准后寄出时间，均须保留时区与证据。
4. 是否获得客服事先批准，以及退货表和指定退货地址是否已经发给客户。
5. 承运方式与退件追踪号。
6. 到仓时间和验货结果，包括吊牌、穿洗、修改、损坏及气味情况。
7. 商品价、运费、加急费、关税及10%费用的适用基数；核对已有净额报价或免收批准，避免重复扣除。
8. 是否已有客服承诺、质量问题、错发、拒付或争议升级。

### 政策未明确覆盖的情形

官网未明确说明下列情况的最终责任和费用承担方式，因此不能从本政策自行推导：

- 10% restocking fee具体计算基数、部分退货/折扣拆分、生效日及旧订单适用；不能按订单总额自行计算或保证净退90%。
- 商品存在质量问题、错发、少件或与描述明显不符时，退货运费由谁承担。
- 14 天按自然日还是工作日计算，以及截止时区。
- “收到商品”以承运商签收、客户实际取得还是其他事件为准。
- 7 天寄回期限按取得批准、客服发出退货地址还是客户收到回复开始计算。
- 到仓验货和发起退款各自承诺的处理时限。
- 银行处理所需 8–10 天是自然日还是工作日。
- 部分退货、多件订单、拒收包裹、退件丢失和未按指定运输方式寄回的处理。
- 商品质量争议与“定制商品不可退”发生冲突时的优先级。

上述情形统一转人工，不得向客户承诺退款金额、退货运费或完成日期。

## 决策使用顺序

```text
识别客户诉求（取消 / 退货 / 换货 / 退款进度）
  -> 核实订单与商品身份
  -> 查询生产、发货、签收和批准等事实
  -> 检查不可退换类型与时间窗口
  -> 检查政策冲突、未覆盖情形、历史承诺和争议
  -> 无冲突时生成政策解释草稿
  -> 有冲突或例外时转人工确认
  -> 人工批准后才能执行取消、退款或对外承诺
```

政策文本只能决定“通常适用的规则”，不能证明某张订单当前处于哪个阶段。生产、物流、签收、退款和历史承诺必须来自相应业务系统或原始沟通记录。

## 官网原文快照

以下为2026-10-12历史原文，保留用于审计。退货金额旧措辞已由下方2026-11-11更新覆盖，不能单独作为当前无费用或商品价全退依据。

### Cancellation Policy

> We understand that it is not easy to pick the perfect dress for your special day, and sometimes you might change your mind. However, all our orders, customized items and standard items are made from scratch. There will be an extra cost if you cancel your order while we are processing your order. Please refer to our cancellation policy below.
>
> If you cancel your order before the beginning of tailoring, you are entitled to get a full refund.
>
> If you cancel your order after the beginning of tailoring, your refund is calculated upon tailoring hours.
>
> An automated email will be sent to inform you of the beginning of the tailoring phase.

桌面端退款表：

| Time frame | Product purchase price | Shipping cost (including ShipSafe, if selected) | Rush fee |
|---|---:|---:|---:|
| Canceled within 24 hours of confirmation | 100% | 100% | 100% |
| Canceled between 24–72 hours of confirmation | 80% | 100% | 100% |
| Canceled after 72 hours of confirmation | 60% | 100% | 0% |

移动端对应表使用的时间描述：

- `Cancelled before notification of tailoring`：Refund: Total payment
- `Cancelled within 24 hours upon notification of tailoring`
- `Cancelled from 24 to 72 hours upon notification of tailoring`
- `Cancelled after 72 hours upon notification of tailoring`

> Once the order has been shipped, it cannot be canceled.
>
> The rush fee is non-refundable after 72 hours of order confirmation.
>
> Please email us your cancellation request as soon as you feel it is necessary to cancel your order. Please include your order number and cancellation reason in the email and reach us at support@dressafford-service.com.

### Return Policy

> We hope every customer gets what they are expecting! Just in case you are not satisfied with our product, we’ve made the return&refund process super easy.
>
> We will issue a full refund of the cost of the returned product (shipping fee excluded) if you are not satisfied with your item(s). Request return approval by contacting our customer service within 14 days of receiving your item(s).
>
> All returned items must be tag-attached, unworn, unwashed, unaltered, undamaged, and have no smell of perfume. We will check carefully and reserve the right to decline a refund if any of these defects are present.
>
> We do not allow buy-more-keep-one shopping since all our dresses are made from scratch. We have no dresses in stock for exchange or do restocking.

How to return：

> Step 1: Please send us an email at support@dressafford-service.com with your Order ID within 14 days of receipt of your package. Returns without prior approval from our Customer Service are not acceptable.
>
> Step 2: Please find the return address and a return form to fill in, go to a local post office, and ship out the item(s) within 7 days of receiving the return approval. UPS, DHL, and FedEx shipping services are not accepted. Please email us the tracking number of your returned parcel.
>
> Step 3: We will process your refund as soon as your package is delivered and inspected at our facility. It takes 8-10 days for banks to process our refund request.

Exceptions：

> All customized items do not qualify for return or exchange, including gift items and maternity dresses.
>
> All personal care items (including lingerie, swimwear, etc.) are final sale. Due to hygiene issues, there are no returns/exchanges.
>
> All returned products must be kept in their original condition.
>
> Custom duty charged by your government will not be refunded.
>
> The shipping fee and rush fee are non-refundable.

## 后续确认清单

- [ ] 业务方确认取消政策唯一计时起点。
- [ ] 业务方确认退货各时间窗口的时区和自然日/工作日口径。
- [ ] 补充质量问题、错发、少件和定制商品争议的优先规则。
- [ ] 补充退货运费承担、退件丢失和非指定承运方式的处理规则。
- [ ] 由业务负责人将本文件状态从“待业务确认”改为“已审核”并记录确认日期。

## 2026-11-11 退货政策更新

用户已确认新增10% restocking fee并要求重新获取更新；当前官网原文：

> Please note that a 10% restocking fee will be deducted from your refund to cover processing expenses.

来源：https://www.dressafford.com/article/return-policy.html；抓取时间UTC：2026-11-11T03:36:12.221726+00:00；HTML SHA-256：5acd48c38ea00045b0fb454cd163692fe2d2859b13623200c124bc567ef6b881；正文SHA-256：15dbab9af1f5c7168d71874da15bc2f7b2722ed2a1659f318001727e682aba24。

完整三站当前快照见[2026-11-11退货政策](return-policy-current-20261111.md)。具体计费基数、生效日期、历史订单适用以及既有净额报价须个案核实；不自动扣费或重复扣除。
