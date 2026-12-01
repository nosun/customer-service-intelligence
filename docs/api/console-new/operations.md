# console-new Admin API 操作索引

根据同目录 `openapi.json`（版本 `2026-11-10`）生成。所有路径相对于 `/api/admin`；权限来源为各操作的 `x-permission`。

| 方法 | 路径 | 说明 | 权限 |
| --- | --- | --- | --- |
| GET | `/openapi.json` | 获取当前部署版本的接口文档 | `公开，无需认证` |
| GET | `/orders` | 查询已支付订单列表 | `order.read` |
| GET | `/orders/{order_no}` | 查询订单详情 | `order.read` |
| PATCH | `/orders/{order_no}` | Preview 或修改订单 | `order.update` |
| PATCH | `/orders/{order_no}/items/{item_id}` | Preview 或修改订单商品 | `order.update` |
| POST | `/orders/{order_no}/items/{item_id}/cancel` | Preview 或取消部分订单商品 | `order.update` |
| POST | `/orders/{order_no}/items/{item_id}/split` | 异步拆分一件订单商品 | `order.update` |
| GET | `/order-item-splits/{uuid}` | 查询订单商品拆分进度 | `order.update` |
| POST | `/orders/{order_no}/refunds` | Preview 或创建退款记录 | `order.refund.create` |
| POST | `/orders/{order_no}/complaints` | Preview 或创建订单投诉 | `order.complaint.create` |
| GET | `/refunds` | 查询退款列表 | `refund.read` |
| GET | `/refund-options` | 查询退款选项 | `order.refund.create` |
| PATCH | `/refunds/{refund_id}` | Preview 或修改内部退款状态 | `refund.update` |
| POST | `/shipping-merges/preview` | 预览合并发货 | `order.shipping.merge` |
| GET | `/shipping-merges` | 查询合并包裹列表 | `order.shipping.merge` |
| POST | `/shipping-merges` | 创建合并包裹 | `order.shipping.merge` |
| GET | `/shipping-merges/{operation_id}` | 查询合并包裹详情 | `order.shipping.merge` |
| POST | `/shipping-merges/{operation_id}/ship` | 发出合并包裹 | `order.shipping.merge` |
| GET | `/work-orders` | 查询工单列表 | `ticket.read` |
| GET | `/work-orders/{work_order}/images/{image_id}/download` | 获取工单图片下载地址 | `ticket.image.download` |
| POST | `/product-images` | 上传或覆盖单张产品图片 | `product-image.upload` |
| GET | `/priority-orders` | 查询高优先级订单 | `order.read` |
| GET | `/customer-contacts` | list 查询沟通单 | `customer-contacts.view` |
| POST | `/customer-contacts` | create 创建沟通单 | `customer-contacts.edit` |
| GET | `/customer-contacts/lookup` | lookup 核对订单商品 | `customer-contacts.view` |
| GET | `/customer-contacts/{id}` | show 查询详情 | `customer-contacts.view` |
| PATCH | `/customer-contacts/{id}` | edit 编辑沟通单 | `customer-contacts.edit` |
| DELETE | `/customer-contacts/{id}` | delete 删除沟通单 | `customer-contacts.delete` |
| GET | `/customer-contacts/{id}/histories` | histories 查询操作历史 | `customer-contacts.view` |
| POST | `/customer-contacts/{id}/publish` | publish 刷新制作要求 | `customer-contacts.publish` |
| POST | `/customer-contacts/{id}/release` | release 解除分配阻断 | `customer-contacts.release` |
| POST | `/customer-contacts/attachments` | upload 上传附件分片 | `customer-contacts.edit` |
| GET | `/customer-contacts/images/{id}` | image 读取私有图片 | `customer-contacts.view` |
| GET | `/order-modifications` | 查询订单修改事项 | `order-modifications.view` |
| POST | `/order-modifications` | 创建修改事项 | `order-modifications.edit` |
| PATCH | `/order-modifications/{id}` | 编辑修改事项 | `order-modifications.edit` |
| GET | `/order-modifications/{id}` | 修改事项详情及全部订单商品 | `order-modifications.view` |
| GET | `/order-modifications/lookup` | 按完整订单号查找订单及已有条目 | `order-modifications.view` |
| GET | `/order-modifications/{id}/histories` | 查询保存历史 | `order-modifications.view` |
| POST | `/order-modifications/attachments` | upload 上传附件分片 | `order-modifications.edit` |
| GET | `/order-modifications/images/{id}` | image 读取私有图片 | `order-modifications.view` |
