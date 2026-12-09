# PROJECT_STATE

更新时间：2026-12-09 23:17 (+08:00)  ·  维护人：祁必达(交付总监)

## 环境口径（2026-12-09 统一）
- **当前执行环境**：`/www/wwwroot/local.mg.com_249`（Magento CLI 2.4.9 / PHP 8.5.8 / MySQL 8.4.11 / 库 `local_mg_com_249`）；仅 `/www/server/php/85`，无 PHP 84。
- **文档签署时的另一环境**：`/www/wwwroot/mg_249_1`（PHP 8.5.9 / MySQL 8.4.10），已不在本机。`docs/ARCH` 与 `docs/IMPL` 中的【源码】【实测】证据均来自该环境，作为历史记录保留，**不得直接当作当前环境的已核实事实**。
- 后续一切结论以当前环境只读实测为准；跨环境沿用配置、授权、版本事实须逐项复验。

## 当前阶段
Phase 4 准备中：模块已按官方目录安装并在当前环境实测可用；支付配置与 sandbox 凭据已保存；`invoice_id` 已对齐 Magento 核心；webhook 入口已实现并安装（含 sandbox 跳过验签开关）；`DEV-000000005` 端到端资金链路已验证。待 QA 真实验收与 Webhook ID 配置。

## 现场事实（A 级，当前环境只读实测 2026-12-09 23:17）
- Magento CLI 2.4.9；PHP 8.5.8；MySQL 8.4.11；库 `local_mg_com_249`
- **模块目录已按官方手工安装规范迁移**：`/www/wwwroot/local.mg.com_249/app/code/Mohan/PaypalRest/`（旧路径 `app/code/qiangvei/magento2-paypal-rest-checkout` 已不存在）
- git HEAD：`3fcb596`（ahead origin/main 1，未 push）；工作区 13 项未提交：10 改（DECISIONS.md / PROJECT_STATE.md / docs/ARCH / docs/IMPL / Model/Throttle/RouteLimiter.php / etc/adminhtml/system.xml / etc/config.xml / etc/db_schema.xml / etc/db_schema_whitelist.json / etc/di.xml）+ 3 新增目录（`Block/` / `Controller/Webhooks/` / `Model/Webhook/`）
- `Mohan_PaypalRest : Module is enabled`
- `mohan_paypalrest_order` 表已建立（18 列 / 2 唯一键 / 1 索引 / 时间戳默认值正确 / 无外键）
- `mohan_paypalrest_webhook_event` 表已建立（1 唯一键 `event_id` + 1 复合索引，无外键）
- 配置真实前缀是 `mohan_paypalrest/*`（**不是** `payment/mohan_paypalrest/*`）：`api/sandbox=1`、client_id/client_secret 已设（secret 长度 148，不记录明文）、`advanced/debug_enabled=1`、`transfer_line_items=1`、`transfer_shipping=1`、`reconcile_enabled=1`、`rate_limit_per_minute=10`；新增 `api/webhook_id`（空）、`api/skip_verification_sandbox=0`、`advanced/webhook_rate_limit_per_minute=60`
- www crontab 的 Magento cron 已改指向本实例 `/www/wwwroot/local.mg.com_249/bin/magento`，PHP 8.5（备份 `/tmp/crontab-www.bak-before-mohan-move-20261209`）
- 支付方式 `mohan_paypalrest` 可实例化，`isAvailable=YES`；`cron_schedule` 已有 `mohan_paypalrest_reconcile` 行
- 日志证实 `item_count=1`、`has_breakdown=1`、`has_shipping=1`、`shipping_preference=SET_PROVIDED_ADDRESS`
- `DEV-000000005` 端到端：PayPal 单 `69671313YT5172717` COMPLETED，`invoice_id`/`custom_id`/`reference_id` 均为纯 `DEV-000000005`，capture 1 条、invoice 1 张，金额一致
- 历史 sandbox 订单 `DEV-000000001`~`003` 已 CAPTURED，PayPal 侧 `invoice_id` 均带 `-1`（改动前生成，无法回改）；新订单传纯订单号

## 已完成
- Phase 0/1：4 个 P0 定性成立；ARCH 契约定稿（D1–D7 + §10 Amendment + §11 修订）
- Phase 3：P0 加固代码落盘并提交；含 E29 模块内限流 `Model/Throttle/RouteLimiter.php` 与 C4 `Model/ReconcilePlan.php`
- 2026-12-09 19:35：环境口径统一（docs/ARCH、docs/IMPL、PROJECT_STATE、DECISIONS）
- 2026-12-09 20:xx：模块按官方目录迁移并完成安装（`module:enable` / `setup:upgrade` / `setup:di:compile` / `cache:flush` 全 exit 0）
- 2026-12-09 21:xx：后台打开 line items / shipping / debug；PayPal 侧确认生效
- 2026-12-09 21:xx：`invoice_id` 改纯 Magento 订单号 + `custom_id`；反射与 sandbox 反查验证通过；ARCH §7-3 实测闭环
- 2026-12-09 21:47：文档与项目 MEMORY.md 同步修正（路径、invoice_id 口径、§7-3 结论）
- 2026-12-09 22:30：webhook 入口 + 验签 + 事件审计/幂等表 + sandbox 跳过验签开关；400/200/duplicate/恢复 400 全实测
- 2026-12-09 23:17：后台动态 Webhook URL 提示字段（只读、按环境生成、一键复制）；`DEV-000000005` 端到端实测并入 IMPL §13

## 下一步（≤3 条）
1. 【用户操作】PayPal Developer Dashboard 创建 webhook：URL 用后台生成的**公网可达**地址（当前 `local.mg.com:249` 是内网地址，PayPal 无法投递，需公网 HTTPS 或内网穿透），订阅 4 类事件；回填 Webhook ID 到 **Mohan > PayPal REST Checkout > API Credentials > Webhook ID**
2. 【Phase 4】派 QA 跑真实验收（QA-1～QA-21 + §9.4 的 17 条），覆盖 D2 / D3 / D5、line items / shipping、webhook 幂等与跳过验签
3. 全部通过后把 13 项未提交变更一并 commit → Phase 5 出 SLO / RUNBOOK / DELIVERY 并签字

## 待决策（带推荐）
- `webhook_id` 仍为空（**推荐**：用户完成第 1 步后再跑真实签名通知；在此之前 fail-closed 400 是预期行为）
- 退款事件本轮只审计、不开 credit memo（**推荐**：单独排期做退款落账）
- 全部代码与文档改动未提交（**推荐**：QA 验收通过后一并 commit）

## 已知风险
- 历史三笔 PayPal 订单 `invoice_id` 带 `-1`，无法回改，只能系统侧映射
- `webhook_id` 为空时真实签名通知一律 400（有意的 fail-closed）
- 当前 Webhook URL 是内网地址，PayPal 服务器无法主动投递；必须先解决公网可达性
- 13 项改动未提交；备份 `/tmp/webhook-before-20261209.tar.gz`、`/tmp/webhook-hint-before-20261209.tar.gz`
- QA 尚未执行，sandbox capture / refund 类用例仍 CONDITIONAL

## 交接快照（五字段，≤300 字）
- 当前文件状态：模块在 `app/code/Mohan/PaypalRest/`；HEAD `3fcb596`；webhook 一批 + 动态 URL 提示共 13 项未提交
- 已验证：目录迁移类加载、建表、支付方式、cron、配置、两开关、invoice_id、`DEV-000000005` 端到端、webhook 400/200/duplicate、动态 URL 提示全部 A 级通过
- 未验证：PayPal Dashboard 真实 webhook 投递、QA 全量用例、refund credit memo、线上账户唯一性校验行为
- 下一步：用户建 webhook 并回填 ID → QA 跑真实验收 → 一并 commit → Phase 5
- 不能碰：`vendor/magento/*`、`pub/static`、`generated`、`var`（除 `var/log` 只读）、`app/code/Qiangvei/{SeoAi,ScrollTop}`、其它业务数据表；改 PayPal 账户设置需用户单独授权

## 边界黑名单（全队共用）
`vendor/magento/*` · `pub/static/*` · `generated/*` · `var/*`（除 `var/log` 只读） · `app/code/Qiangvei/SeoAi` · `app/code/Qiangvei/ScrollTop` · `app/etc/*`（仅运维在授权后经 `bin/magento` 间接改）

## 任务归属
- 架构契约：magento24-dev-expert-architect（已完成，§11–§13 已并入）
- 代码实现：magento24-dev-expert-backend（已完成，独占 `/www/wwwroot/local.mg.com_249/app/code/Mohan/PaypalRest/{Model,Controller,etc,view,Block}`）
- 独立验证：magento24-dev-expert-qa（待 Phase 4，只读，不改代码）
- 启用部署：magento24-dev-expert-devops（本实例已完成；后续 SLO / RUNBOOK 待出）

## 2026-12-09 22:30 — Webhook support added (uncommitted)
- Webhook endpoint implemented and installed: `POST /mohanpaypalrest/webhooks/index/`.
- New table `mohan_paypalrest_webhook_event` created; config fields
  `webhook_id` (empty), `skip_verification_sandbox` (0), `webhook_rate_limit_per_minute` (60).
- LIVE always verifies signatures; sandbox skip is opt-in, default off, logged on every use.
- Verified: 400 on invalid body / missing headers / disabled switch, 200 processed +
  duplicate replay with switch on, 400 again after switch restored to 0.
- NOT YET DONE: PayPal Dashboard webhook not created, `webhook_id` still empty,
  so real signed notifications will be rejected until the operator configures it.
- NOT YET DONE: refund credit-memo booking (events are audited only).
- Git state: new code uncommitted on top of `3fcb596`; batch commit pending QA.

## 2026-12-09 23:17 — Webhook URL hint + E2E (uncommitted)
- `Block/Adminhtml/System/Config/WebhookUrlHint.php` added; read-only field
  `webhook_url_hint` inserted under `webhook_id` in `etc/adminhtml/system.xml`.
- Admin now shows the environment-specific full Webhook URL, mode, status lights
  and a CSP-safe copy button; no DB write, no `setup:upgrade`.
- `DEV-000000005` E2E: PayPal `69671313YT5172717` COMPLETED, all three id fields
  equal the Magento increment id; one capture + one invoice; log fields confirmed.
- Git state unchanged (`3fcb596`, 13 uncommitted items); batch commit pending QA.
