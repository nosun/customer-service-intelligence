# DorrisWedding 修改与调整问答研究（48 条）

日期：2026-10-30。范围：本地已同步的 DorrisWedding 历史回答。没有重新远端同步，没有发送客户回复。

> 后续更新：负责人确认三个站点生产模式一致后，四篇生产知识已在第二批升级为明确三站共享的 v2。以下单站范围与无回放描述是首批完成时的记录；当前状态见 [第二批研究](2026-10-30-shared-production-customization-boundaries.md)。

## 样本与方法

扫描 5,619 条已有回答的非回放问题，以英文修改相关词在问题和回答中做宽筛，得到 2,443 条候选；候选含退换模板等误命中，不代表修改咨询数量。再定向选择 48 条，兼顾长度、袖子、保守化、领口后背、两款融合、材料和反例。该样本不是随机抽样，不能估计类别占比或通过率；英语关键词也可能遗漏非英语请求。

使用 MiniMax-M3 分 4 批、每批 12 条独立分析原问题与历史回答，累计 21,260 tokens（输入 10,184，输出 11,076）。Codex 复核全部 48 对原文，校验引用，并整理当前处理方向。原始模型响应留在 `storage/app/private/customization-research-20261030/batch-*.json`；仓库证据保存脱敏后的问答、来源标识、哈希、最终分类和引文。

模型出现 3 处非逐字引文字段错误（两种错误，其中一种在两个字段重复）、6 处主要分类不准，均已按原文修正；另将一条上衣长度答复的质量由 usable 降为 partial。模型还把 Bustle 混为蓬裙衬裙，并把“历史未写费用”扩大成需要人工核费，均未作为当前知识发布。所有自动提取结论都经过汇总复核。

历史回答的作者和生成方式没有独立核验。重复模板只能算观察信号；当前通用能力的 verified 依据是业务负责人在本次会话中的明确确认。

## 归类结果

| 主要类别 | 条数 |
| --- | ---: |
| 裙长与前后摆长度 | 6 |
| 现有袖长 | 5 |
| 袖型与袖子设计 | 3 |
| 保守化与内衬遮盖 | 8 |
| 领口、肩带与后背 | 6 |
| 拖尾长短 | 1 |
| 开衩 | 2 |
| 口袋、蝴蝶结、腰带等细节 | 4 |
| 两款融合与裙摆替换 | 3 |
| 上下身尺寸与衣身比例 | 4 |
| 分层配色与特殊颜色 | 4 |
| 面料图案限制 | 1 |
| 从零新设计 | 1 |

人工复核后的历史答复质量：可用 30 条、部分回答/指导不足 14 条、明显错配或不适合作为该请求依据 4 条。这里评价的是历史材料，不是新流程回放成绩。拒绝和历史限制不必然都是错误，材料限制与笼统模板拒绝需要区分。

## 关键发现

- 常规改短有明确支持信号：#5798、#5698、#5507、#5481 均说明可改短且不另收费。#1879 又引用 US$9.99 的 Custom Length 服务。不能把历史金额变成当前统一报价；一般不另收费与当前具体服务定价要分开。
- #5837 明确支持心形领、无袖和系带后背组合，且该例不另收费。#4754 支持无肩配蕾丝后背方向。仅因改动结构或轮廓转人工不符合负责人确认的常规能力。
- #3640 涉及 A/B 款上身与裙摆融合，答复支持定制并说明没有混搭照片，部分细节未逐一回答。#3651 从另一款借用蕾丝同时属于材料问题，不能将“支持融合”当作供应保证。
- #4907 以保护设计师原样拒绝普通袖子和蝴蝶结，#5896 对纽扣也套用类似拒绝。笼统模板不应压过当前业务确认；材料与具体附件仍按实际证据判断。
- #5792 询问薄纱过敏和换料，却得到查照片的答复，是明确错配，不能作为换料能力依据，更不能保证不过敏。
- #6083 问上衣加长，旧答复机械要求前后长度，说明下单备注要按部位选信息，不能套用统一的裙长清单。
- #5915 一类颜色不可改的答复可能是当时单款材料事实；#5873、#5814 的分层颜色支持同样只证明当时个案。应查当前商品/材料，不将两者任意泛化。
- 旧回答频繁把所有修改都写为不可退换。负责人明确小调整并不一定算定制，因此不能仅凭修改标签决定售后；独立 Custom Size 和退换政策仍适用。

## 已落地知识

| 本地文章 ID | 内容 | 状态与运行用途 |
| --- | --- | --- |
| 121 | 裙长、袖长及拖尾常规调整 | verified，DorrisWedding 对应问答意图 |
| 122 | 袖型、肩带、领口后背与保守化 | verified，DorrisWedding 对应问答意图 |
| 123 | 两款现有产品设计融合 | verified，DorrisWedding 混搭意图 |
| 124 | 面料、颜色及未覆盖请求的确认边界 | verified，DorrisWedding 颜色/其他修改意图 |
| 125 | 48 条历史观察、收费冲突和错配 | observed，无运行绑定，不授权自动回复 |

文章 ID 为本机分配，其他环境以 key 标识。四篇已验证规则来自负责人确认，不是 MiniMax 自动批准；历史问答通过 `product_question_strategy_evidence` 关联，四篇合计 56 个来源关联（跨主题重复），观察篇关联全部 48 条。每篇有版本快照。来源关联在部署时使用 site_key + external_id + sn，不依赖本机主键。

规则限定 DorrisWedding，不覆盖其他站点。新的站点规则优先于同意图旧全局规则；独立 Custom Size、退换和通用 Order Notes 知识保留。没有向外部 WeKnora 发起同步，没有改动历史业务回答。

本轮没有改动 n8n 或后端按意图拦截，也没有真实生成回放，因此不能宣称本类别已经达到 80% 自动解决。后续需让后端按适用政策和独立请求判断，同时对以下边界回放：高低裙改短、袖长、无肩、两款融合、融合并换蕾丝、颜色冲突、完全自绘新设计、修改与退换同问。

## 后续真正待补的边界

- 小修改对退换资格的具体影响：不得由模型自行给“大/小”划线。
- 当前具体服务的收费与通常不另收费原则如何适用；仅当有实际价格冲突时定向处理。
- 指定面料、印花、颜色及附件材料：需要商品级当前事实。
- 全新自绘设计不同于两款现有款融合，不能自动承诺。
- 开衩、口袋、蝴蝶结等历史细节保留证据，通用能力以独立已验证政策或进一步业务确认确定。
- 交期、照片、胸部支撑效果、不过敏保证等独立请求，不能从支持修改推导。

## 完整逐条证据

下列编号为站点 external_id，链接指向本地记录详情。各条分类按客户主要目标，可能包含多个独立请求。英文保留原始大小写与空格；个人邮箱和电话已脱敏。

### DorrisWedding #5798 · 裙长与前后摆长度

- 本地来源：[记录 766](/admin/product-questions/766)；商品 `724145`；历史结论 `supported`；质量 `usable`。

**客户问题**

Can I get a dress partially customized like just the length??
My daughter is an extremely hard fit and she’s very short and the dress she’s interested in can’t be shortened. It has to be made shortened.
Thank you
Marilyn

**历史回答**

Yes, we can make this dress shorter without changing the other measurements, at no extra charge. Please select the size that fits her bust, waist and hips, then write the exact front and back lengths you would like in the Order Notes. Please note that a dress made to a custom length cannot be returned or exchanged.

**复核后的处理方向**

支持只调整裙长而保留其他标准尺码；备注目标长度及单位，不强制改选整套 Custom Size。

### DorrisWedding #5698 · 裙长与前后摆长度

- 本地来源：[记录 866](/admin/product-questions/866)；商品 `724995`；历史结论 `supported`；质量 `usable`。

**客户问题**

Can this dress be made to be ankle length?  I will be wearing 3.3 inch heels.

**历史回答**

Yes, we can make this floor-length dress ankle length. Please write in the Order Notes that you want the hem at your ankles while wearing 3.3-inch heels, and include your desired finished length. There is no extra charge for shortening the dress. Because the length would be customized, the dress would not be returnable or exchangeable.

**复核后的处理方向**

支持脚踝长调整；备注目标长度、穿鞋状态及鞋跟信息，不能从身高自动计算成衣长度。

### DorrisWedding #5507 · 裙长与前后摆长度

- 本地来源：[记录 1050](/admin/product-questions/1050)；商品 `723710`；历史结论 `supported`；质量 `usable`。

**客户问题**

Can this dress be shortened?

**历史回答**

Yes, this dress can be shortened at no extra charge. Please write your desired length in the Order Notes when ordering. Customized dresses cannot be returned or exchanged.

**复核后的处理方向**

常规改短直接说明支持，备注期望成品长度；一般不另收费。

### DorrisWedding #5481 · 裙长与前后摆长度

- 本地来源：[记录 1076](/admin/product-questions/1076)；商品 `721615`；历史结论 `supported`；质量 `usable`。

**客户问题**

I am 5’1” and I’d like to know if this dress is available in a shorter length.

**历史回答**

Yes, this dress can be made shorter at no extra charge. Please write your desired length in the Order Notes when ordering. Customized dresses cannot be returned or exchanged.

**复核后的处理方向**

身高较矮不构成能力缺口；说明支持改短，下单记录准确长度。

### DorrisWedding #5024 · 裙长与前后摆长度

- 本地来源：[记录 1527](/admin/product-questions/1527)；商品 `DR_700290`；历史结论 `mixed`；质量 `partial`。

**客户问题**

Hello, I looking at the Contemporary High-Low Satin Dress and I was wondering about the fabrics and lining. The top part of the free appears to a jersey or has a stretch, which I would prefer over solid satin. It a different fabric possible. Also could the bottom A-line silhouette in the front come up higher, 4 or so inches,  while the back is full length? Last questions! Is it’s possible to have a lighter weight layered fabric on the bottom piece and a have a slim profile. If that is possible for the bottom I was hoping to have the inner layer be a color like dusky rose, mauve/beige, amber, or faded burnt sienna  (late fall wedding) that  would show a little because of the A line cut. Let me know your thoughts. Thank you for your time!

**历史回答**

Yes, we can make these requested customizations. The bodice fabric already has stretch, and we can raise the front hem by approximately 4 inches while keeping the back floor-length. We can also create a lighter, slimmer layered skirt. For the inner layer, please choose a color available in our Color Chart and enter the exact color name, along with all other requested details, in the Order Notes at checkout. Please note that customized items cannot be returned or exchanged.

**复核后的处理方向**

前短后长的长度调整按支持范围回答；换上身面料、减轻裙层和指定内层颜色分别核实材料，不把整组需求一并拒绝。

### DorrisWedding #1879 · 裙长与前后摆长度

- 本地来源：[记录 4500](/admin/product-questions/4500)；商品 `708674`；历史结论 `conditional`；质量 `partial`。

**客户问题**

Can this dress be made floor length? I like rhe strapless, fabric and color. Just not sure above the hem line

**历史回答**

Yes. our Custom Length service is $9.99. Measure from your collarbone (hollow) to desired dress length and note it in "Order Notes".

**复核后的处理方向**

支持改为及地长；9.99 美元是历史服务报价，不作为当前固定费用。客户没有要求把已有无肩设计再次改无肩。

### DorrisWedding #5956 · 现有袖长

- 本地来源：[记录 609](/admin/product-questions/609)；商品 `345354`；历史结论 `supported`；质量 `usable`。

**客户问题**

Can the jacket have long sleeves

**历史回答**

Yes, the jacket sleeves can be made longer. Please select the Sleeve Length service when ordering and provide your measurement from shoulder to desired sleeve length in the Order Notes section. Customized dresses cannot be returned or exchanged.

**复核后的处理方向**

支持外套现有袖子加长；记录袖长目标，使用当前页面的测量指引，不把历史测量法升级为通用标准。

### DorrisWedding #5910 · 现有袖长

- 本地来源：[记录 655](/admin/product-questions/655)；商品 `SF_200019`；历史结论 `supported`；质量 `usable`。

**客户问题**

Hello,
I love this dress, but want long sleeves. Is it possible to get this with full length sleeves?
Thank you

**历史回答**

Yes, the existing three-quarter sleeves can be made full length. Please select the Sleeve Length service when ordering and provide your measurement from the shoulder to your desired sleeve length in the Order Notes, including the units. Please note that customized dresses cannot be returned or exchanged.

**复核后的处理方向**

支持现有七分袖改长袖；订单备注写明目标袖长和必要测量。

### DorrisWedding #5834 · 现有袖长

- 本地来源：[记录 731](/admin/product-questions/731)；商品 `DR_700396`；历史结论 `supported`；质量 `usable`。

**客户问题**

Can the sleeves on this dress be shortened to 3/4 or half sleeves ?

**历史回答**

Yes, the existing long sleeves can be shortened to three-quarter or half length. Please select the Sleeve Length service when ordering and provide your measurement from the shoulder to your desired sleeve length in the Order Notes, stating which sleeve length you want and the units. Please note that customized dresses cannot be returned or exchanged.

**复核后的处理方向**

支持长袖改七分或半袖；选择客户实际希望的目标长度，记录单位。

### DorrisWedding #5633 · 现有袖长

- 本地来源：[记录 931](/admin/product-questions/931)；商品 `716873`；历史结论 `supported`；质量 `usable`。

**客户问题**

I like the dress but I wouldn't want cap sleeves.Would you be able to add more sleeves like short?Sleeves

**历史回答**

Yes. Please choose the Sleeve Length service and write in the Order Notes that you would like short sleeves, including the exact sleeve length you prefer. Because this is a custom request, the dress would not be eligible for return or exchange.

**复核后的处理方向**

支持盖袖改短袖，说明袖型与长度；下单时补充具体要求。

### DorrisWedding #5299 · 袖型与袖子设计

- 本地来源：[记录 1258](/admin/product-questions/1258)；商品 `356026`；历史结论 `supported`；质量 `usable`。

**客户问题**

Hi can you please tell me if this gown is available to have custom made sleeves , instead of tulle cap sleeves as shown , is it possible to have straight half /elbow sleeves with the fabric of the bodice instead ?
Thank you

**历史回答**

Yes, we can replace the tulle cap sleeves with straight half-length or elbow-length sleeves made from the same fabric as the bodice. Please select Sleeve Length and specify your preferred sleeve length in the Order Notes, including the measurement in centimeters. As this is a customized request, the dress would not be eligible for return or exchange.

**复核后的处理方向**

袖型、袖长可以调整；由薄纱改用上身同面料涉及材料选择，应单独核实，不能笼统拒绝整项。

### DorrisWedding #5008 · 现有袖长

- 本地来源：[记录 1541](/admin/product-questions/1541)；商品 `200291`；历史结论 `supported`；质量 `usable`。

**客户问题**

Can the sleeves on this dress be lengthened? If not, can you recommend another dress?

**历史回答**

Yes. Please select the Sleeve Length service at checkout and provide the measurement from your shoulder to your desired sleeve length in the Order Notes. Since this is a custom alteration, the dress cannot be returned or exchanged.

**复核后的处理方向**

支持加长现有袖子，无需因客户提到备选款就改为推荐其他款。

### DorrisWedding #5934 · 保守化与内衬遮盖

- 本地来源：[记录 631](/admin/product-questions/631)；商品 `727691`；历史结论 `supported`；质量 `usable`。

**客户问题**

Are their any options to make the front V-line more modest/less revealing?

**历史回答**

Yes, we can raise the front V-neckline for more coverage. Choose Modest Look when placing your order and describe how much coverage you would like in the Order Notes. Please note that a dress made with custom changes cannot be returned or exchanged.

**复核后的处理方向**

提高前 V 领以更保守属于常规支持范围；备注覆盖程度。

### DorrisWedding #5870 · 保守化与内衬遮盖

- 本地来源：[记录 695](/admin/product-questions/695)；商品 `728776`；历史结论 `supported`；质量 `usable`。

**客户问题**

Can a modesty piece be added to the front?

**历史回答**

Yes, we can add a modesty panel at the front for more coverage. Please select Modest Look when ordering and describe the coverage you would like in the Order Notes. Please note that customized dresses cannot be returned or exchanged.

**复核后的处理方向**

增加前部遮盖属于保守化调整；备注位置和范围，指定新增面料另核实。

### DorrisWedding #5848 · 保守化与内衬遮盖

- 本地来源：[记录 717](/admin/product-questions/717)；商品 `SF_700169`；历史结论 `supported`；质量 `usable`。

**客户问题**

Is it possible to make minor alterations to the dress when "modest look" or "sleeve length" are not an option?  I'm willing to pay extra, but I would love to buy this dress or one similar with a higher neckline.

**历史回答**

Yes, we can raise the neckline of this dress for more coverage. We have added the Modest Look service for this design. Please select Modest Look when ordering and specify the neckline height and coverage you would like in the Order Notes. Please note that customized dresses cannot be returned or exchanged.

**复核后的处理方向**

未显示 Modest Look 不等于修改能力不存在；常规领口改高可说明支持，不能承诺已添加页面服务。

### DorrisWedding #5749 · 保守化与内衬遮盖

- 本地来源：[记录 815](/admin/product-questions/815)；商品 `402780`；历史结论 `mixed`；质量 `usable`。

**客户问题**

Can the sleeve be lined with the material like the dress? So it won’t be sheer.

**历史回答**

Yes, our production team has confirmed that we can add a lining of the same fabric to the sleeves at no extra cost. When placing your order, please write in the Order Notes: "Please add a lining of the same fabric to the sleeves for extra coverage." The added layer will provide more coverage, but we have not confirmed that the finished sleeves will be completely opaque. Please note that this is a custom request, so the dress would not be eligible for return or exchange.

**复核后的处理方向**

常规增加遮盖可承接；明确要求某种衬料时核实该材料，不保证绝对不透。旧个案工厂确认不代表本次已确认。

### DorrisWedding #5420 · 保守化与内衬遮盖

- 本地来源：[记录 1137](/admin/product-questions/1137)；商品 `340102`；历史结论 `supported`；质量 `usable`。

**客户问题**

Can the lining on this dress go longer, down to the outlining length?

**历史回答**

Yes, we can extend the lining to the length of the outer layer. Please select Modest Look and write in the Order Notes: "Please extend the lining to the same length as the outer layer." As this is a customized request, the dress would not be eligible for return or exchange.

**复核后的处理方向**

延长内衬以增加覆盖可按保守化需求处理；明确目标层次与长度，材料问题单独判断。

### DorrisWedding #3300 · 保守化与内衬遮盖

- 本地来源：[记录 3185](/admin/product-questions/3185)；商品 `333694`；历史结论 `mixed`；质量 `usable`。

**客户问题**

Is the bodice of this dress lined with a nude fabric? Or is it sheer to the skin?  Thank you.

**历史回答**

This elegant dress is designed with a sheer tulle bodice liner. If you would prefer a fully lined or opaque bodice, we can easily customize it for you.To request this or any other alteration, please provide details in the "Order Notes" section during checkout. Our expert tailors will bring your personalized vision to life.As custom work cannot be resold, these dresses are final sale. We take great care to ensure you'll be delighted with your one-of-a-kind creation.

**复核后的处理方向**

可说明支持增加上身遮盖；该商品原始透明程度须读取当前商品事实，不能沿用旧回答作为所有款事实。

### DorrisWedding #5837 · 领口、肩带与后背

- 本地来源：[记录 728](/admin/product-questions/728)；商品 `715795`；历史结论 `supported`；质量 `usable`。

**客户问题**

Hello, can this dress be customized into a sweetheart neckline without sleeves and a lace-up back?
Thank you very much!

**历史回答**

Yes, we can make this dress with a sweetheart neckline, no sleeves and a lace-up back at no additional charge. These changes do not extend the standard production time. Please specify all three changes in Order Notes when ordering. Customized dresses are not eligible for return or exchange.

**复核后的处理方向**

心形领、无袖和系带背分别记录，不能只因同时三项修改而拒绝；不沿用旧答复的不增加工期承诺。

### DorrisWedding #5650 · 领口、肩带与后背

- 本地来源：[记录 914](/admin/product-questions/914)；商品 `718354`；历史结论 `conditional`；质量 `usable`。

**客户问题**

Is it possible to order this dress with a modest, more closed back part? Maybe with buttons?

**历史回答**

Yes. Please choose the Modest Look service and write in the Order Notes that you would like a more closed back with buttons. Because this is a custom request, the dress would not be eligible for return or exchange.

**复核后的处理方向**

可说明支持后背更保守的调整，注明覆盖和纽扣偏好；指定纽扣材料另核实。

### DorrisWedding #4754 · 领口、肩带与后背

- 本地来源：[记录 1771](/admin/product-questions/1771)；商品 `714203`；历史结论 `mixed`；质量 `usable`。

**客户问题**

HelloAre you able to add a bustle to the dress and/or make this strapless with a lace back?

**历史回答**

Yes, a bustle can be added by selecting the Bustle service. For a strapless look with a lace back, please add the exact request in Order Notes when placing your order. Kindly note customized items cannot be returned or exchanged.

**复核后的处理方向**

支持无肩调整；Bustle 指提裙/收拖尾安排，不是蓬裙衬裙，独立读取服务信息。蕾丝材料需求单独判断。

### DorrisWedding #3039 · 领口、肩带与后背

- 本地来源：[记录 3432](/admin/product-questions/3432)；商品 `334459`；历史结论 `conditional`；质量 `partial`。

**客户问题**

I love this dress but wanted to know if it could be made without the spaghetti strap on one side but have the same fabric straps on both sides??  Thank you.

**历史回答**

We can customize your dress as per your request! Describe your desired alterations in the "Order Notes" at checkout. Our tailors will bring your vision to life. Please note: Custom alterations are non-returnable and non-exchangeable, but we're confident you'll love the final result!

**复核后的处理方向**

支持肩带形式调整；备注两侧希望一致的结构。指定同面料时核实所指材料，不承诺绝对效果。

### DorrisWedding #2425 · 领口、肩带与后背

- 本地来源：[记录 4000](/admin/product-questions/4000)；商品 `716530`；历史结论 `conditional`；质量 `partial`。

**客户问题**

Can this dress be made strapless or with the straps but adjustable?

**历史回答**

We can customize your dress to have no straps! Describe your desired alterations in the "Order Notes" at checkout. Our tailors will bring your vision to life. Please note: Custom alterations are non-returnable and non-exchangeable, but we're confident you'll love the final result!

**复核后的处理方向**

无肩方案可直接支持；客户在无肩与可调肩带之间尚未选定，这是偏好输入而非整体能力缺口。

### DorrisWedding #2088 · 领口、肩带与后背

- 本地来源：[记录 4309](/admin/product-questions/4309)；商品 `102896`；历史结论 `conditional`；质量 `partial`。

**客户问题**

Is it possible to have more coverage in the back? Some of your other dresses do not have the scoop in the back in the zipper comes up higher. Is it possible to make that modification on this stress?

**历史回答**

Our tailoring service can help! Choose "Modest Look" at checkout and describe your desired changes in your order notes. We'll handle the rest.

**复核后的处理方向**

支持提高后背覆盖，说明想保留的其他部分；参考其他款的背部特征可用于说明。

### DorrisWedding #5947 · 拖尾长短

- 本地来源：[记录 618](/admin/product-questions/618)；商品 `715716`；历史结论 `supported`；质量 `usable`。

**客户问题**

Can you get a dress without the train?

**历史回答**

Yes, this dress can be made without the train at no extra charge. Please write "Please make the dress floor length with no train" in the Order Notes when ordering. Please note that this is a custom alteration, so the dress cannot be returned or exchanged.

**复核后的处理方向**

去拖尾、保留及地裙长属于常规长度调整；记录要求，不推断现款拖尾原本可拆。

### DorrisWedding #5823 · 开衩

- 本地来源：[记录 742](/admin/product-questions/742)；商品 `721405`；历史结论 `mixed`；质量 `partial`。

**客户问题**

Love this dress! Wedding is next month- Nov. 21st. Hoping would arrive in time?  I am in California.
I wanted to ask if it’s possible to add a side slit. I’d like it to be just slightly above the knee. I mainly want the slit so my cowboy boots can show when I walk and in photos. Would that be possible without changing the overall look of the dress?

**历史回答**

Yes, we can add a side slit ending slightly above your knee. Please specify the left or right side and the exact slit height in the Order Notes, and state that you want the rest of the dress unchanged. The slit can help show your boots as you walk, although how much is visible will depend on movement and the skirt. Please note that customized dresses cannot be returned or exchanged. The current standard delivery estimate for one dress to California is October 29, 2026, before your November 21 wedding. This is an estimate rather than a guaranteed arrival date. Rush service is currently unavailable. Please order promptly and check the delivery estimate at checkout.

**复核后的处理方向**

开衩位置和高度属具体设计要求，历史仅支持该款个案；交期另查实时目的地 ETA，不能沿用旧到货日期。

### DorrisWedding #5702 · 口袋、蝴蝶结、腰带等细节

- 本地来源：[记录 862](/admin/product-questions/862)；商品 `710572`；历史结论 `conditional`；质量 `partial`。

**客户问题**

Hi! I really love this dress and I’m interested in ordering it for my quinceañera. I have a few questions: Can the dress be made longer than the standard length, and if so, can I give you my exact measurements? Can the skirt be made fuller or accommodate a 6-hoop petticoat/crinoline underneath, and would the petticoat fit comfortably without showing through the tulle? would i be  add a large, dramatic bow to the back of the dress. Can you add the bow during production, or would I need to have it added by a seamstress after receiving the dress? If you can make these custom changes, is there an additional cost? How much extra length would i have to  add to the skirt?

**历史回答**

Yes — we can make the skirt up to 5 inches longer than the standard length at no additional charge.

A 6-hoop petticoat can work if you're ordering a standard height. Whether the hoops show through the outer tulle depends on the finished length — the hollow-to-hem measurement should not be under 58 inches.

We can also add a larger, dramatic bow on the back during production at no extra charge.

**复核后的处理方向**

历史加长上限、58 英寸和六圈衬裙适配条件仅为个案；蝴蝶结和蓬度要求记录清楚，不能推广固定阈值。

### DorrisWedding #5629 · 开衩

- 本地来源：[记录 935](/admin/product-questions/935)；商品 `352170`；历史结论 `supported`；质量 `usable`。

**客户问题**

Can a slit be added to this dress?

**历史回答**

Yes, a slit can be added to this dress as a custom request. Please write the desired slit position and height clearly in the Order Notes when placing your order. Because this is a custom modification, the dress will not be eligible for return or exchange.

**复核后的处理方向**

该款历史支持加开衩，记录位置高度；是否作为通用能力仍需其他已验证政策，不能仅凭此例推广全部款。

### DorrisWedding #5605 · 口袋、蝴蝶结、腰带等细节

- 本地来源：[记录 959](/admin/product-questions/959)；商品 `357136`；历史结论 `supported`；质量 `usable`。

**客户问题**

Can pockets be added to the dress? Are clear straps available? When looking to pick a color we can't see what the color on the dress. That is making it hard to choose which shade of purple we want.

**历史回答**

Yes, we can add pockets and clear straps to this dress. Please request both in the Order Notes at checkout. Because these are custom changes, the dress would not be eligible for return or exchange. The dress photo does not update for each selected color. You can compare the purple shades on our Color Chart: https://www.dorriswedding.com/color-charts.html. We do not have actual fabric swatch photos for this dress. Which purple shade are you considering? Once you tell us, we can check for a suitable reference photo.

**复核后的处理方向**

口袋按现行独立口袋政策，肩带按支持范围回答；透明肩带材料、照片可用性分别查证，不承诺之后主动发图。

### DorrisWedding #3662 · 口袋、蝴蝶结、腰带等细节

- 本地来源：[记录 2833](/admin/product-questions/2833)；商品 `DR_700405`；历史结论 `supported`；质量 `partial`。

**客户问题**

Can the belt be removed easily myself or by a seamstress? I love everything else about the dress, just not totally sure about the belt and jewels.

**历史回答**

We can remove the belt for you! Describe your desired alterations in the "Order Notes" at checkout. Our tailors will bring your vision to life. Please note: Custom alterations are non-returnable and non-exchangeable, but we're confident you'll love the final result!

**复核后的处理方向**

区分生产时去腰带、原款可拆、客户收到后自行改动三个问题；旧答案只支持商家制作时去腰带。

### DorrisWedding #3640 · 两款融合与裙摆替换

- 本地来源：[记录 2855](/admin/product-questions/2855)；商品 `DR_700363`；历史结论 `supported`；质量 `partial`。

**客户问题**

Is it possible to get this dress with a v neck and buttons at the back? Like the V-neck Two Piece Floor-length Sweep Brush Train 3-4 Length Sleeve Lace Wedding Dress with Illusion Back dress? Or can I get the skirt from this dress and the top from the dress mentioned above? Are you able to provide an image of what that might look like? Also, with both dresses: is the lace fixed to the top/bra underneath or do you put them on separately? I would like them separate if possible. So that I can put the lace sleeved top on once it cools down a bit. But just wear the under top when it is hot.

**历史回答**

Yes, we'd be happy to customize your dress!How to Request Customizations:Simply describe your desired alterations in the "Order Notes" at checkout, and our expert tailors will bring your vision to life.Custom Options Available:• While the bodice is designed with the lace overlay and lining sewn together, we can separate the liner and lace overlay upon request.• You may also purchase individual parts of a two-piece dress—just specify which pieces you'd like.Important Notes:• Because these are custom requests, your order will not be eligible for returns.• As this type of customization is rare, we don't have photos of mixed-match styles to share. However, our tailors are skilled at interpreting your vision based on your notes.

**复核后的处理方向**

两款混搭可支持，备注 A/B 款和各自采用部位；照片请求独立处理，不承诺混搭效果图或完美还原。

### DorrisWedding #3651 · 两款融合与裙摆替换

- 本地来源：[记录 2844](/admin/product-questions/2844)；商品 `DR_700400`；历史结论 `refused`；质量 `mismatched`。

**客户问题**

Can you make this top using the lace from this dress instead ITEM CODE:#IV_411316

**历史回答**

We're happy to help with minor alterations to ensure your dress fits perfectly! However, to preserve the designer's original vision and construction, we're unable to make changes that would significantly alter the dress's overall silhouette or style.For the best experience, we recommend selecting a design that already includes the key elements you're looking for. 

**复核后的处理方向**

两款借鉴不应按保护设计师原样拒绝；从另一款取蕾丝同时涉及材料，须确认该蕾丝供应。

### DorrisWedding #1695 · 两款融合与裙摆替换

- 本地来源：[记录 4679](/admin/product-questions/4679)；商品 `GC_313629`；历史结论 `conditional`；质量 `partial`。

**客户问题**

Hi, I really love the top of the dress...is there any way the bottom could be changed?

**历史回答**

We understand you'd like a different skirt for the dress. While customization is possible, keep in mind that altering the skirt may change the dress's silhouette. For the best fit and style, consider dresses already designed with your preferred skirt.

**复核后的处理方向**

可承接换裙摆/两款融合方向；客户需说明想采用的裙摆，不能将尚缺参考设计写成不支持。

### DorrisWedding #4892 · 上下身尺寸与衣身比例

- 本地来源：[记录 1654](/admin/product-questions/1654)；商品 `DR_700363`；历史结论 `supported`；质量 `usable`。

**客户问题**

I wanting a size 14 top and 8 skirt. Is that possible? As I have big breasts so my sizes are different

**历史回答**

Yes, we can make the top and skirt based on different measurements through Custom Size. Please choose Custom Size and enter your exact measurements, especially bust, waist, hips, hollow-to-floor, height, armhole, arm length, and arm circumference. In Order Notes, please write your request clearly, such as: "Please make the top to fit like size 14 and the skirt to fit like size 8."

Please note that custom-size/customized dresses are not eligible for return or exchange.

**复核后的处理方向**

上下身比例不匹配可用准确测量值定制；保留现行 Custom Size 独立费用规则，不把标准码组合当唯一尺寸依据。

### DorrisWedding #4636 · 上下身尺寸与衣身比例

- 本地来源：[记录 1889](/admin/product-questions/1889)；商品 `716371`；历史结论 `supported`；质量 `usable`。

**客户问题**

Hello. Vintage Two Piece Short-sleeve Tea-length Chiffon Wedding Dress with Lace TopITEM CODE:#460346Can it come in a custom size? I would need a different size too than the bottom. A custom color? Like peacock green. And would you be able to change the length of the top size so it is more cropped?

**历史回答**

Yes, these requests can be customized. Please select Custom Size and enter your measurements. Peacock is available on our color chart, and you can request it in the Order Notes. For the cropped top, please also provide your desired top length measurement in the Order Notes.

**复核后的处理方向**

上衣长短和上下身不同尺寸分别记录；Peacock 当时在色卡不证明现在可用，颜色独立核实。没有两款融合请求。

### DorrisWedding #6083 · 上下身尺寸与衣身比例

- 本地来源：[记录 6924](/admin/product-questions/6924)；商品 `715968`；历史结论 `supported`；质量 `partial`。

**客户问题**

Hi ya, can the top be made a little longer like and extra inch and half?

**历史回答**

Yes, we can customize the length. Please include the exact front length and back length you would like in the order notes. Please note that customized items cannot be returned or exchanged.

**复核后的处理方向**

客户问上衣/衣身加长 1.5 英寸；备注本次上衣部位和要求，不机械索取裙摆前后长度。

### DorrisWedding #5915 · 分层配色与特殊颜色

- 本地来源：[记录 650](/admin/product-questions/650)；商品 `737140`；历史结论 `refused`；质量 `usable`。

**客户问题**

Or could you do this one in green?

**历史回答**

This dress is available only in the pictured color combination and cannot be made in green.

**复核后的处理方向**

历史该款不支持绿色为当时个案限制；按当前商品和材料判断，不能推广成全站不能改色。

### DorrisWedding #5873 · 分层配色与特殊颜色

- 本地来源：[记录 692](/admin/product-questions/692)；商品 `715794`；历史结论 `supported`；质量 `usable`。

**客户问题**

Can this be lined in ivory and the lace and embellishments be in black?

**历史回答**

Yes, we can make this dress with Ivory lining and Black lace and embellishments. Please select Black when ordering and specify Ivory lining with Black lace and embellishments in Order Notes. This customized color combination is not eligible for return or exchange.

**复核后的处理方向**

历史黑蕾丝配象牙内衬为个案可行；本次要核实不同层材料与颜色，不承诺所有组合可做。

### DorrisWedding #5814 · 分层配色与特殊颜色

- 本地来源：[记录 751](/admin/product-questions/751)；商品 `715587`；历史结论 `conditional`；质量 `usable`。

**客户问题**

Would it be possible to keep the black lace and change the white part underneath to a different color? Im considering either red or dark purple.

**历史回答**

Yes, we can keep the Black lace and make the lining Red. For a purple lining, please choose the exact shade name from our Color Chart; "Dark Purple" is not a listed shade name. When ordering, write "Black outer lace; Red lining" in the Order Notes, or replace Red with your chosen listed purple shade. Please note that a dress made in custom colors cannot be returned or exchanged.

**复核后的处理方向**

按外层和内衬分别说明颜色，使用当前准确色名；历史 Red/Dark Purple 可用性不代表现在。

### DorrisWedding #5691 · 保守化与内衬遮盖

- 本地来源：[记录 873](/admin/product-questions/873)；商品 `200676`；历史结论 `supported`；质量 `usable`。

**客户问题**

"Please make custom: NO illusion tulle on front and back. I want the lace appliqué sewn directly onto SATIN lining, fully lined front and back. No transparent tulle, because tulle itches my skin. Skirt also in satin, ankle length."

**历史回答**

Our production team has confirmed that we can make these custom changes: fully line the front and back with satin, sew the lace appliqué onto the satin lining without transparent illusion tulle, make the skirt in satin, and shorten it to ankle length. Please include these exact requests in the Order Notes when placing your order, including your preferred finished length. Because this would be a custom dress, it would not be eligible for return or exchange.

**复核后的处理方向**

保守化、长度调整可说明支持；移除薄纱并改缎面是材料变更，需独立确认，不能保证无过敏风险。

### DorrisWedding #5004 · 分层配色与特殊颜色

- 本地来源：[记录 1545](/admin/product-questions/1545)；商品 `348813`；历史结论 `supported`；质量 `usable`。

**客户问题**

Can this dress be ordered in a different color polka dot fabric?

**历史回答**

Yes. This polka-dot fabric is available in 13 color combinations. Please see the attached chart and choose your preferred option from 01 to 13. At checkout, enter the selected number in the Order Notes so our tailors can use that combination. Please note that customized items cannot be returned or exchanged.

**复核后的处理方向**

13 种波点配色及编号是旧商品资料；用当前材料色卡核实，不将旧附图当作仍可访问。

### DorrisWedding #3766 · 面料图案限制

- 本地来源：[记录 2736](/admin/product-questions/2736)；商品 `335424`；历史结论 `mixed`；质量 `usable`。

**客户问题**

The placement of the yellow flowers on the front bodice of the dress is unfortunate can they be repositioned. How can I see the dress  different colour options?Regards Julie

**历史回答**

We completely understand that the yellow flowers on the chest may not be to your preference. As they are part of the fabric design, we’re unfortunately unable to change their placement.While we don’t have photos of the dress in other colors, we’ve included an image of the available fabric options to help you explore alternative choices. We hope this gives you a better idea of how the dress may look in different shades.

**复核后的处理方向**

花朵属于面料印花时不能等同可移动贴花；保留该材料限制，核实当前布料方案。

### DorrisWedding #5896 · 口袋、蝴蝶结、腰带等细节

- 本地来源：[记录 669](/admin/product-questions/669)；商品 `740260`；历史结论 `refused`；质量 `mismatched`。

**客户问题**

Can silk covered buttons be added to the back of this all the way down? Thank you. If so, can you please quote me a price?

**历史回答**

We're happy to help with minor alterations to ensure your dress fits perfectly! However, to preserve the designer's original vision and construction, we're unable to make changes that would significantly alter the dress's overall silhouette or style.

For the best experience, we recommend selecting a design that already includes the key elements you're looking for.

**复核后的处理方向**

加整排丝包纽扣不能用保护设计师原样笼统拒绝；指定纽扣材料、数量及报价没有通用确认，需具体核实。

### DorrisWedding #5812 · 从零新设计

- 本地来源：[记录 753](/admin/product-questions/753)；商品 `724775`；历史结论 `refused`；质量 `mismatched`。

**客户问题**

Hello! I have my own wedding dress design that I would like to have made in Champagne.

I really like the quality and delicate embroidery of some of the gowns on your website, and I would like to know if your tailoring team can create a completely custom wedding dress based on my own design, rather than modifying one of your existing styles.

I have photos/sketches of the exact design I would like and can provide all of my measurements. I would also like to specify the fabrics, color, embroidery style, neckline, sleeves, and exact dress length.

Would it be possible for me to send you my design for your tailoring team to review? If so, please let me know how I can send the images and receive a price quote.

Thank you!

**历史回答**

We're happy to help with minor alterations to ensure your dress fits perfectly! However, to preserve the designer's original vision and construction, we're unable to make changes that would significantly alter the dress's overall silhouette or style.

For the best experience, we recommend selecting a design that already includes the key elements you're looking for.

**复核后的处理方向**

完全按客户自绘图从零设计，不等于融合两款现有产品；当前确认未覆盖，需设计与材料评估，不能承诺可做。

### DorrisWedding #5792 · 保守化与内衬遮盖

- 本地来源：[记录 772](/admin/product-questions/772)；商品 `200676`；历史结论 `pending`；质量 `mismatched`。

**客户问题**

Hello 😊 Sorry to bother you. I would really love to buy this dress, but I have a question before placing my order. I am allergic to tulle, and I noticed that the top part of the dress has tulle. Would it be possible to line or cover that part with satin or another type of fabric that is not tulle, so that I can wear the dress without having an allergic reaction?

If this alteration is possible, could you please let me know? I really would love to buy the dress. Thank you so much for your help and understanding! ❤️

**历史回答**

We'd be happy to check for additional photos. Could you please send us the item code of the dress and the color you're interested in? If we have quality-check photos or samples in that color, we'll be glad to share them with you.

**复核后的处理方向**

旧回答查照片明显答非所问；按更保守需求承接，但替换薄纱涉及材料及过敏顾虑，需材料确认且不保证不过敏。

### DorrisWedding #5771 · 袖型与袖子设计

- 本地来源：[记录 793](/admin/product-questions/793)；商品 `347905`；历史结论 `pending`；质量 `partial`。

**客户问题**

Can you have it altered to have cap sleeves instead of off the shoulder?

**历史回答**

Could you please send a reference picture showing the cap sleeves and neckline you would like? Our tailoring team needs an approximate style picture to confirm the exact change from the current off-the-shoulder design before you order.

**复核后的处理方向**

盖袖形状不明确时可以用参考图说明偏好；不把正常收集要求变成常规肩袖能力未经确认。

### DorrisWedding #5557 · 上下身尺寸与衣身比例

- 本地来源：[记录 1001](/admin/product-questions/1001)；商品 `715622`；历史结论 `mixed`；质量 `partial`。

**客户问题**

Hello!

I'm interested in ordering the White Lace Cap Sleeve A-Line Wedding Dress with Front Split using the Custom Size option.

I am 154 cm tall (approximately 5'1"), and I would like to make sure the dress is properly proportioned to my height.

Could you please confirm the following?

Does Custom Size include adjustments to the bodice length, waist placement, and overall dress proportions, or does it only cover the six measurements listed on your website?
Can the front slit be made lower and more discreet without closing it completely?
Can the back opening be made slightly less deep while maintaining the original lace design?
Can you ensure that the bodice provides adequate bust support, considering the open-back design?
Can I combine Custom Size, Modest Look, and Bustle in the same order?
Will I need to provide my heel height, or is the dress length calculated using barefoot measurements?

Could you also confirm any additional customization fees and whether you can provide photos

**历史回答**

We're reviewing your Custom Size and customization questions for this dress carefully. Modest Look and Bustle are available as optional services at checkout and can be selected together with your size choice. For bodice proportions beyond the listed custom measurements, slit and back-opening adjustments, and bust support with the open-back design, we want to confirm the details with our team before giving a final answer. We will get back to you as soon as possible. Please note that customized items cannot be returned or exchanged.

**复核后的处理方向**

比例、遮盖、支撑、鞋跟和服务组合分项回答；常规调整直接说明，支撑效果和测量方法另据事实，不能整体转人工。

### DorrisWedding #4907 · 袖型与袖子设计

- 本地来源：[记录 1639](/admin/product-questions/1639)；商品 `725177`；历史结论 `refused`；质量 `partial`。

**客户问题**

I ask the question about the zipper I forgot to ask with this yellow wedding dress can you do plain long sleeve and add a bow on back of dress ?

**历史回答**

We're happy to help with minor alterations to ensure your dress fits perfectly! However, making the sleeves plain and adding a bow to the back would significantly alter this dress's overall silhouette and style. To preserve the designer's original vision and construction, we're unable to make those changes.

For the best experience, we recommend selecting a design that already includes the key elements you're looking for.

**复核后的处理方向**

普通袖子和背蝴蝶结不能只以改变轮廓拒绝；具体材料和附件按实际要求处理，不承诺历史未核实的拉链事实。

## 重跑与验证

冻结的结构化证据：`resources/data/dorriswedding-customization-research-20261030.json`。知识载荷：`resources/data/dorriswedding-customization-knowledge-v1.json`。

重跑单批分析（会调用 MiniMax，使用新 run key，保留已有结果）：

```bash
php ops/research/dorriswedding-customization.php 0 new-research-run
```

迁移为幂等新增，保留后续版本；回退通过新审核版本，不能删除既有审计历史。只应用本次迁移的命令：

```bash
php artisan migrate --path=database/migrations/2026_10_30_000067_publish_dorriswedding_customization_knowledge.php --force
```

针对性检查：来源去重、引文逐字匹配、内容哈希、站点隔离、observed 不进入运行检索、独立 Custom Size/退换政策保留、来源跨环境身份匹配及迁移重复执行。验证结果在本次交付说明中记录。
