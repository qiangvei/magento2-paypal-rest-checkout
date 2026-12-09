# PROJECT_STATE

更新时间：2026-12-09 17:40 (+08:00)  ·  维护人：祁必达(交付总监)

## 当前阶段
Phase 3 实现（P0 加固），尚未启用模块。

## 现场事实（A 级，远程只读实测 2026-12-09）
- Magento CLI 2.4.9 / PHP 8.5.9 / MySQL 8.4.10
- 模块目录：/www/wwwroot/mg_249_1/app/code/Qiangvei/magento2-paypal-rest-checkout
- git HEAD：fe6fca6（Add sandbox mode labels, debug log, line items and shipping transfer），工作区干净
- 模块未注册：app/etc/config.php 无 Mohan_PaypalRest；module:status = disabled
- 配置项未保存：payment/mohan_paypalrest/active 等 path doesn't exist
- 7 个 PHP 文件 php -l 全部通过
- 环境：ssh ubuntu26 → sudo su - www -s /bin/bash

## P0 缺口（本轮必须修）
P0-1 会话丢失即丢单：Start/ReturnAction 依赖 checkoutSession->getLastRealOrder()
P0-2 重复触发无幂等：Start 覆盖写 paypal_order_id；ReturnAction 可二次 capture
P0-3 capture 后未校验金额与币种
P0-4 无兜底对账：PayPal 已 COMPLETED 而 Magento 仍 pending_payment 的孤儿单无人处理

## 交接快照（五字段，≤300 字）
- 当前文件状态：v1.0.0 骨架原封未动，无任何本轮改动
- 已验证：目录/权限/git/语法/模块未注册/无配置值
- 未验证：结账页是否出现支付方式、sandbox 真实下单、capture 与退款、后台 credit memo
- 下一步：架构师定幂等与反查契约 → 后端实现 → QA 验证 → 运维启用部署
- 不能碰：vendor/magento/*、pub/static、generated、var、app/code/Qiangvei/{SeoAi,ScrollTop}、其他 app/code 第三方模块、任何业务数据表

## 边界黑名单（全队共用）
vendor/magento/* · pub/static/* · generated/* · var/*（除 var/log 只读）· app/code/Qiangvei/SeoAi · app/code/Qiangvei/ScrollTop · app/etc/*（仅运维在授权后经 bin/magento 间接改）

## 任务归属
- 架构契约：magento24-dev-expert-architect
- 代码实现：magento24-dev-expert-backend（独占 app/code/Qiangvei/magento2-paypal-rest-checkout/{Model,Controller,etc,view}）
- 独立验证：magento24-dev-expert-qa（只读，不改代码）
- 启用部署：magento24-dev-expert-devops（授权已取得：2026-12-09 用户允许 setup:upgrade）
