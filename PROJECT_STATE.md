# PROJECT_STATE

更新时间：2026-12-09 21:47 (+08:00)  ·  维护人：祁必达(交付总监)

## 环境口径（2026-12-09 统一）
- **当前执行环境**：`/www/wwwroot/local.mg.com_249`（Magento CLI 2.4.9 / PHP 8.5.8 / MySQL 8.4.11 / 库 `local_mg_com_249`）；仅 `/www/server/php/85`，无 PHP 84。
- **文档签署时的另一环境**：`/www/wwwroot/mg_249_1`（PHP 8.5.9 / MySQL 8.4.10），已不在本机。`docs/ARCH` 与 `docs/IMPL` 中的【源码】【实测】证据均来自该环境，作为历史记录保留，**不得直接当作当前环境的已核实事实**。
- 后续一切结论以当前环境只读实测为准；跨环境沿用配置、授权、版本事实须逐项复验。

## 当前阶段
Phase 4 准备中：模块已按官方目录安装并在当前环境实测可用；支付配置与 sandbox 凭据已保存；`invoice_id` 已对齐 Magento 核心。待 QA 真实验收。

## 现场事实（A 级，当前环境只读实测 2026-12-09 21:47）
- Magento CLI 2.4.9；PHP 8.5.8；MySQL 8.4.11；库 `local_mg_com_249`
- **模块目录已按官方手工安装规范迁移**：`/www/wwwroot/local.mg.com_249/app/code/Mohan/PaypalRest/`（旧路径 `app/code/qiangvei/magento2-paypal-rest-checkout` 已不存在）
- git HEAD：`57e035f`；工作区有 `Model/PaypalOrderManager.php` 与 5 份文档 M（invoice_id 修复与文档同步尚未提交）
- `Mohan_PaypalRest : Module is enabled`
- `mohan_paypalrest_order` 表已建立（18 列 / 2 唯一键 / 1 索引 / 时间戳默认值正确 / 无外键）
- 配置真实前缀是 `mohan_paypalrest/*`（**不是** `payment/mohan_paypalrest/*`）：`api/sandbox=1`、client_id/client_secret 已设（secret 长度 148，不记录明文）、`advanced/debug_enabled=1`、`transfer_line_items=1`、`transfer_shipping=1`、`reconcile_enabled=1`、`rate_limit_per_minute=10` 等
- www crontab 的 Magento cron 已改指向本实例 `/www/wwwroot/local.mg.com_249/bin/magento`，PHP 8.5（备份 `/tmp/crontab-www.bak-before-mohan-move-20261209`）
- 支付方式 `mohan_paypalrest` 可实例化，`isAvailable=YES`；`cron_schedule` 已有 `mohan_paypalrest_reconcile` 行
- 日志证实 `item_count=1`、`has_breakdown=1`、`has_shipping=1`、`shipping_preference=SET_PROVIDED_ADDRESS`
- 历史 sandbox 订单 `DEV-000000001`~`003` 已 CAPTURED，PayPal 侧 `invoice_id` 均带 `-1`（改动前生成，无法回改）；新订单传纯订单号

## 已完成
- Phase 0/1：4 个 P0 定性成立；ARCH 契约定稿（D1–D7 + §10 Amendment + §11 修订）
- Phase 3：P0 加固代码落盘并提交；含 E29 模块内限流 `Model/Throttle/RouteLimiter.php` 与 C4 `Model/ReconcilePlan.php`
- 2026-12-09 19:35：环境口径统一（docs/ARCH、docs/IMPL、PROJECT_STATE、DECISIONS）
- 2026-12-09 20:xx：模块按官方目录迁移并完成安装（`module:enable` / `setup:upgrade` / `setup:di:compile` / `cache:flush` 全 exit 0）
- 2026-12-09 21:xx：后台打开 line items / shipping / debug；PayPal 侧确认生效
- 2026-12-09 21:xx：`invoice_id` 改纯 Magento 订单号 + `custom_id`；反射与 sandbox 反查验证通过；ARCH §7-3 实测闭环
- 2026-12-09 21:47：文档与项目 MEMORY.md 同步修正（路径、invoice_id 口径、§7-3 结论）

## 下一步（≤3 条）
1. 【Phase 4】派 QA 跑真实验收（QA-1～QA-21 + §9.4 的 17 条），重点覆盖 D2 / D3 / D5 与 line items / shipping
2. 新下一单验证 PayPal 后台 `invoice_id` = Magento 订单号（无后缀），并检查 debug 日志新增 `invoice_id` / `custom_id` 字段
3. 【Phase 5】运维出 SLO / RUNBOOK / DELIVERY，交付签字

## 待决策（带推荐）
- invoice_id 修复与文档更正尚未提交（**推荐**：QA 验收通过后一并 commit）
- 线上账户若启用 invoice_id 唯一性校验，重复发票分支会给明确错误（**推荐**：保持防御分支，暂不改 PayPal 账户设置）

## 已知风险
- 历史三笔 PayPal 订单 `invoice_id` 带 `-1`，无法回改，只能系统侧映射
- 模块代码改动未提交；回滚可用 `/tmp/PaypalOrderManager.php.bak-invoice-20261209` + `git checkout --`（文档备份 `/tmp/scope-backup-20261209/`）
- QA 尚未执行，sandbox capture / refund 类用例仍 CONDITIONAL

## 交接快照（五字段，≤300 字）
- 当前文件状态：模块在 `app/code/Mohan/PaypalRest/`；`Model/PaypalOrderManager.php` 与 5 份文档已改未提交；代码基线 HEAD `57e035f`
- 已验证：目录迁移后类加载全 OK；建表 / 支付方式 / cron / 配置 / 两开关 / 反射 payload / 重复 invoice 实测均 A 级通过
- 未验证：新订单端到端 PayPal 显示、QA 全量用例、refund、线上账户唯一性校验行为
- 下一步：用户新下一单做端到端核对 → QA 跑真实验收 → 一并 commit → Phase 5
- 不能碰：`vendor/magento/*`、`pub/static`、`generated`、`var`（除 `var/log` 只读）、`app/code/Qiangvei/{SeoAi,ScrollTop}`、其它业务数据表；改 PayPal 账户设置需用户单独授权

## 边界黑名单（全队共用）
`vendor/magento/*` · `pub/static/*` · `generated/*` · `var/*`（除 `var/log` 只读） · `app/code/Qiangvei/SeoAi` · `app/code/Qiangvei/ScrollTop` · `app/etc/*`（仅运维在授权后经 `bin/magento` 间接改）

## 任务归属
- 架构契约：magento24-dev-expert-architect（已完成，§11 修订已并入）
- 代码实现：magento24-dev-expert-backend（已完成，独占 `/www/wwwroot/local.mg.com_249/app/code/Mohan/PaypalRest/{Model,Controller,etc,view}`）
- 独立验证：magento24-dev-expert-qa（待 Phase 4，只读，不改代码）
- 启用部署：magento24-dev-expert-devops（本实例已完成；后续 SLO / RUNBOOK 待出）
