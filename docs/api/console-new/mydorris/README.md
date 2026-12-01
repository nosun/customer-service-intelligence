# MyDorris Console Admin API 文档快照

- 公开来源：<https://console-new.mydorris.com/api/admin/openapi.json>，无需 Token。
- 保存时间：2026-11-12 00:36:43 UTC（北京时间 08:36:43），下载 HTTP 200。
- 原始文件：[openapi.json](openapi.json)，165,739 字节。
- SHA-256：`07733d9d2fe5448a084451039321eb218e0108788db32ebaa1c4f1412ebbfd6c`。
- Swagger 2.0，`info.version=2026-11-10`，`host=console-new.mydorris.com`，34 个路径；447 个本地 `$ref` 已全部解析校验。
- 该终端对应 `dorriswedding.com`、`dorrisbridal.com`，站点范围依据用户确认；实际账号的数据可见范围仍需独立 Token 联调。

通用 API 模型及操作阅读见[原阅读记录](../README.md)和[操作索引](../operations.md)。使用终端地址以已配置的 `base_url` 为准，不能用 Swagger 中的 `host` 自动覆盖其他终端地址。

本快照与 2026-11-10 从原终端下载的快照相比，高优先级订单的说明更明确：基础范围是正常站点、近 90 天支付、已付款、未发货且未结束，并满足**付费特急 `delivery_urgent=3`、逾期或今天至后天交付**任一条件。**48/72 小时发货承诺不作为加急或独立入选条件。** `PriorityOrder` 模型说明同步修订。不同下载时间的文档差异不能证明两个终端的部署行为不同。

下载本快照时尚未配置业务 Token。后续用户补齐凭据，2026-11-12 已完成订单、工单及客服沟通单与历史的只读查询，见[MyDorris 联系客户问题分类与流程研究](../../../research/2026-11-12-mydorris-customer-contact-workflows.md)。接入、权限及研究命令见[多套 Console 接入](../../../runbooks/console-multi-terminal.md)。
