# IMPL — PayPal REST P0 加固实现注记

> **环境口径声明（2026-12-09 补记，team-lead）**：§1–§9 的实现与验证结论采自**另一环境** `/www/wwwroot/mg_249_1`（PHP 8.5.9 / MySQL 8.4.10），该环境已不在本机。当前执行环境为 `/www/wwwroot/local.mg.com_249`（Magento CLI 2.4.9 / PHP 8.5.8 / MySQL 8.4.11）。§1–§9 的【源码】【实测】证据与代码基线描述仅对签署时点有效，**不得直接当作当前环境的已核实事实**；当前环境事实以 `PROJECT_STATE.md` 为准。当前代码基线为 git HEAD `57e035f`（P0 加固已提交）。

| 项 | 值 |
|---|---|
| 文档 | `docs/IMPL-paypal-hardening.md`（本轮唯一新增文档，ARCH 未改动） |
| 依据 | `docs/ARCH-paypal-hardening.md`（Proposed）· §3 数据模型 / §4 状态机 / §5.1-5.2 清单 / §5.4 顺序 / §6 范围 |
| 实现人 | 柯可靠（Magento 后端工程师） |
| 环境（实现时另一环境 mg_249_1） | Magento 2.4.9 · PHP 8.5.9（CLI `/www/server/php/85/bin/php`）· MySQL 8.4.10。当前执行环境 `local.mg.com_249`：Magento CLI 2.4.9 / PHP 8.5.8 / MySQL 8.4.11；见文首环境口径声明。 |
| 本轮未执行 | `setup:upgrade`、`setup:di:compile`、启用模块、任何 DB 写入、`cron:run`、`git commit` |
| 代码基线 | `fe6fca6`；工作区改动 = 8 改 + 11 增（见 §1） |

---

## 1. 文件清单

### 1.1 新增（12 个 = 契约 10 个 + 2 个偏差项）

| 文件 | 作用 | 依赖的配置/缓存/索引操作 |
|---|---|---|
| `etc/db_schema.xml` | 声明 `mohan_paypalrest_order`：18 列、1 主键、2 唯一约束（`MOHAN_PAYPALREST_ORDER_PP_ID`、`MOHAN_PAYPALREST_ORDER_ID_SEQ`）、1 索引（`MOHAN_PAYPALREST_ORDER_STATE_CREATED`）、**无外键** | 需运维 `setup:upgrade`；无 `db_schema_whitelist.json`（新建表不受白名单约束） |
| `etc/crontab.xml` | `mohan_paypalrest_reconcile`，组 `default`，`*/5 * * * *`，`instance=Mohan\PaypalRest\Cron\Reconcile`，`method=execute` | 需 `Magento_Cron` 先加载（已在 `module.xml` 加 sequence）；`bin/magento cache:flush` 后进 `cron_schedule` |
| `Model/PaypalOrderLink.php` | link 表 ORM 模型；8 个 state 常量、`INTENT_CAPTURE`、`RECONCILABLE_STATES`、`TERMINAL_STATES`；全列 typed getter/setter | 无（`_init` 指向自有 ResourceModel） |
| `Model/ResourceModel/PaypalOrderLink.php` | 表访问层。`loadByPaypalOrderId`（唯一索引单行反查）、`claim`（D3 条件 UPDATE）、`claimFromPendingSettlement`、`releaseClaim`、`insertAttempt`（D2 行数仲裁）、`markCaptured/markAmountMismatch/markPendingSettlement/markOrphanCaptured/markFailed/markAbandoned`、`restorePendingSettlement`、`updatePaypalStatus`、`scheduleNextAttempt`、`fetchReconcileBatch`（D5 扫描） | 全部写操作是单条条件 UPDATE，`affectedRows` 由调用方判定；无 ORM 批量保存 |
| `Model/ResourceModel/PaypalOrderLink/Collection.php` | 集合类（供 QA 探针与 P1 后台列表；P0 扫描不用它，因为需要 JOIN + LIMIT） | — |
| `Model/AmountValidator.php` | D4 纯函数：`toScaled`（scale=4 整数）、`amountsEqual`、`currenciesEqual`、`isMatch`、`normalize`（→ 4dp）、`formatForPaypal`（→ 2dp）、`describe`（日志安全串） | 无依赖，可单测 |
| `Model/CaptureResult.php` | **偏差新增**：`captureOnce(): CaptureResult` 的返回类型（§5.1 未分配文件）；11 个 outcome 常量 + `isSuccessFamily()` | 无 |
| `Model/CaptureService.php` | **唯一** capture 入口。`captureOnce()`（D3 全流程）、`settleAlreadyCaptured()`（D3 `ORDER_ALREADY_CAPTURED` 补齐 / D5 `COMPLETED`）、`settlePendingSettlement()`（D5 eCheck 轮询）；D4 校验、D7 落账（交易/发票/状态/邮件） | 读 `capture_claim_timeout_minutes`；无缓存 |
| `Model/PaypalOrderManager.php` | D2 create-or-reuse 编排；**唯一**持有 `LockManagerInterface` 与 `POST /v2/checkout/orders` 的地方；`invoice_id` / `custom_id` = 纯 `incrementId`（见 §11）；原 `Start` 的 line items / shipping / 金额组装整体迁入 | 读 `sandbox`、`debug_enabled`、`transfer_line_items`、`transfer_shipping`、`reuse_ttl_minutes`；锁名 `mohan_paypalrest_start_{orderId}`，`lock(...,5)`，`finally` 释放 |
| `Model/Reconciler.php` | D5 扫描逐条决策 + 退避（5/15/60/240/1440 分钟）+ `last_error` + `addMajor`；**不写订单状态**，全部委托 CaptureService | 阈值由 `Cron/Reconcile` 传入 |
| `Cron/Reconcile.php` | cron 入口：熔断开关 `reconcile_enabled` + 4 个阈值 → `Reconciler::run()`；无业务判断 | 读 `mohan_paypalrest/advanced/*` |
| `etc/db_schema_whitelist.json` | **偏差新增**：`db_schema.xml` 的声明快照（18 列 / 1 索引 / 3 约束），由 `db_schema.xml` 派生，与 `setup:db-declaration:generate-whitelist` 输出同构 | 供 `Diff::canBeRegistered()` 在**破坏性**变更时比对；新建表阶段不参与判定，故不影响 `setup:upgrade` |

### 1.2 修改（8 个）

| 文件 | 改动要点 |
|---|---|
| `Controller/Express/Start.php` | 只剩「会话取单 → `PaypalOrderManager::getRedirectUrl()` → 302」。删除内联 create-order、`setAdditionalInformation`、payload 组装；`invoice_id` / `custom_id` 统一由 `PaypalOrderManager` 传纯 `incrementId`（见 §11）；**删除 catch 里"任何异常都 cancel"**，改为三档（见 §3.2）。不接受任何请求参数（防越权枚举）。构造参数保留 `debugLogger`，以维持既有 `etc/di.xml` 的 `<type>` 装配 |
| `Controller/Express/ReturnAction.php` | 改为 `token` → link 表反查（**去掉 `getLastRealOrder()`**）；capture 全权委托 `CaptureService::captureOnce()`；删除内联 `transactionBuilder` / `prepareInvoice` / `setState` / `orderSender`；**删除"任何异常都 cancel"**；按 `CaptureResult` 的 11 个 outcome 映射跳转与文案。`CheckoutSession` 仅保留 `restoreQuote()` |
| `Controller/Express/Cancel.php` | `token` → link 反查；仅 `created` 走受保护的 `markAbandoned`（抢到才取消订单）；`failed` 为终态、不改 link 但可取消订单；`captured` / `capturing` / `pending_settlement` / `amount_mismatch` / `orphan_captured` 一律不碰订单 |
| `Model/Client.php` | `postJson()` 增加可选 `?string $requestId = null`，非空时追加 `PayPal-Request-Id`；**默认 null 时行为逐字节不变**；新增 `postJsonRaw()`（见 §2 偏差 2） |
| `etc/config.xml` | `mohan_paypalrest/advanced` 增 6 项默认值：`reconcile_enabled=1`、`reconcile_batch_size=100`、`reconcile_window_hours=24`、`reconcile_max_attempts=5`、`reuse_ttl_minutes=180`、`capture_claim_timeout_minutes=10` |
| `etc/adminhtml/system.xml` | `advanced` 组增 6 个字段（`id` 与 config key 同名，靠 Magento 派生 `{section}/{group}/{field}`，未加 `<config_path>`），sortOrder 40–90，带 `validate-digits validate-greater-than-zero` |
| `etc/module.xml` | `<sequence>` 增 `<module name="Magento_Cron"/>` |
| `composer.json` | `require` 增 `"magento/module-cron": "^100.4"`（本实例实测 100.4.9） |

### 1.3 未改动（对照 ARCH §5.3，逐条用 `git status` 确认）

`etc/di.xml`（**未加任何 `<preference>`，也未加 `<type>`**）· `etc/payment.xml` · `etc/frontend/routes.xml` · `Model/PaymentMethod.php` · `Model/TransactionService.php` · `view/frontend/**` · `vendor/magento/*` · `pub/static` · `generated` · `var` · 其它 `app/code` 模块。

---

## 2. 与 ARCH 的偏差（含理由）

| # | 偏差 | 理由 | 影响面 |
|---|---|---|---|
| 1 | 新增 `Model/CaptureResult.php`（契约 10 个新增之外的第 11 个文件） | §5.1 把返回值写成 `captureOnce(string): CaptureResult` 却未给该类型分配文件；Magento 的 PSR-4 + `di:compile` 要求一文件一类，无法内联在 `CaptureService.php` 里 | 无行为影响；是契约签名的必要实现件 |
| 2 | `Client` 新增 `postJsonRaw()`（返回 `[status, decodedBody|null, rawBody]`，HTTP 错误码不抛异常）；`postJson()` 改为委托它并在非 2xx 时抛出**完全相同的** `RuntimeException` 文案 | D3 的异常分支表按 `details[].issue` 分派（`ORDER_ALREADY_CAPTURED` / `ORDER_NOT_APPROVED` / `INSTRUMENT_DECLINED` / `PAYER_ACTION_REQUIRED` / `INVALID_RESOURCE_ID`），D6 还要按「4xx=确定 / 5xx=不可判定」分流。原 `postJson()` 把状态码与响应体拼进异常 message，只能靠正则解析，是脆弱实现 | `postJson()` 的签名与默认行为不变（`$requestId` 默认 null）；仅新增方法 |
| 3 | `insertAttempt()` 用 `AdapterInterface::insertOnDuplicate()`（第三参数为 update 字段），**未使用** 契约点名的 `AdapterInterface::INSERT_ON_DUPLICATE` 常量 | 实测 `Pdo\Mysql::insertOnDuplicate($table, array $data, array $fields = [])`（`vendor/.../DB/Adapter/Pdo/Mysql.php:2170`）**没有 mode 参数**；该常量只用于 `insertFromSelect`。契约要的「用受影响行数判胜负」语义仍成立：`INSERT ... ON DUPLICATE KEY UPDATE order_id = VALUES(order_id)` 在重复时返回 0、插入时返回 1 | 与契约等价；行数语义见 §5 待核实 7-7 |
| 4 | 用**异常类型**给 `Start` 传递 D6 的三档语义：`StateException` = 临时占用（保留订单）、`LocalizedException` = PayPal 4xx 明确拒绝（可 cancel）、其它 `\Throwable` = 不可判定（保留订单） | §5.1 规定 `getRedirectUrl()` 返回 URL，没有第二通道表达「是否确定未收款」。不新增异常类、不新增返回类型，用核心已有异常层次表达 | 需 QA 注意：`StateException` 必须先于 `LocalizedException` 捕获（已按此顺序） |
| 5 | `CaptureService` 除 `captureOnce()` 外多出两个 public 方法：`settleAlreadyCaptured()`、`settlePendingSettlement()` | D3 要求 `ORDER_ALREADY_CAPTURED` 走「GET 取回 + 补齐」而**不发第二次 capture**；D5 要求 `pending_settlement` 轮询 capture。二者必须复用同一套落账代码（D7 单一写入者），放在 Reconciler 里就会复制出第二份开发票逻辑（D3 代价 3 明确禁止） | Reconciler 只做决策，不做落账 |
| 6 | 新增类使用全局 `Psr\Log\LoggerInterface`，**没有**挂到模块独立通道 `var/log/mohan_paypalrest.log` | `etc/di.xml` 本轮冻结（§5.3 末句虽允许追加 `<type>` 参数，但本轮任务书禁止改 di.xml）。主告警通道改为 `NotifierInterface::addCritical/addMajor`（后台通知），日志为辅助 | **待决策**：补一行 `<type>` 即可让 `CaptureService/Reconciler/PaypalOrderManager` 走模块独立日志。见 §6 |
| 7 | capture 请求的 `amount.value` 用 **2 位小数**（`formatForPaypal`），与 `Start` 送出的格式一致；D4 仍按契约与 `$order->getGrandTotal()` 做 scale=4 精确比较 | 见 §4 冲突 1 | 3–4 位小数的 `grand_total` 会稳定落入 `amount_mismatch`；已按契约「不放宽校验」处理 |
| 8 | `Cancel` 对 `failed` 链接**不做** `failed → abandoned`（`markAbandoned` 只接受 reconcilable 状态），但仍允许取消订单 | §4.1 把 `failed` 定为终态；`failed` 只可能来自「确定未收款」路径，取消订单安全 | 与契约一致 |
| 9 | `recordCapture()` 在 `isPaymentReview()` 时先把状态抬到 `processing` 再开票 | `Order::canInvoice()`（`module-sales/Model/Order.php:695-700`）在 `payment_review` 下恒返回 false；`pending_settlement → COMPLETED` 的收敛必须能开票 | 仅影响「复核通过后补开票」路径 |
| 10 | 新增 `etc/db_schema_whitelist.json` | ARCH §3.1 明确说"不是必需的"（新建表不受白名单约束，已核对 `Diff.php:167-193`）；但 `magento_module_check.py` 的 **MG-M04 是 P0**，缺文件即报错。文件内容由 `db_schema.xml` 逐列派生（与官方 `generate-whitelist` 同构），对 install 无行为影响 | 门禁 MG-M04 由 FAIL 转 PASS |
| 11 | 在 `Model/Client.php`（OAuth token 调用处）与 `Model/ResourceModel/PaypalOrderLink.php`（`scheduleNextAttempt`）各加一段"为何安全"的说明注释 | 两个门禁命中经复核均为**误报**，按门禁自身要求"写一句为什么安全，而不是删检查"处理：① E26 命中的是 OAuth2 **client-credentials** grant（RFC 6749 §4.4，服务端对服务端，无 user agent/redirect，`state`/PKCE 按规范不存在）；② E12 命中的是 `reconcile_count = reconcile_count + 1` 这个**有界重试计数器**，不是库存/余额扣减，且被唯一键 + 显式状态集守卫、由 InnoDB 行锁串行化、由扫描谓词 `reconcile_count < max_attempts` 封顶 | E12/E26 对本模块转 PASS |

---

## 3. 关键实现注记

### 3.1 D3 六步（`CaptureService::captureOnce`）

1. `token` 为空 → Controller 直接跳 `checkout/cart`（不发任何请求）。
2. 反查：`ResourceModel::loadByPaypalOrderId()` 走唯一索引 `MOHAN_PAYPALREST_ORDER_PP_ID`；查不到 → 记 error + `notFound`，**不读 session**。
3. 幂等短路：`terminalResult()` 在**任何 PayPal 调用之前**按 link 状态返回（`captured` / `amount_mismatch` / `pending_settlement` / `orphan_captured` / `failed` / `abandoned`）。刷新返回页 5 次 = 0 次 PayPal 请求。
4. 抢 claim：`claim()` 一条条件 UPDATE，`SET state='capturing', updated_at=UTC_TIMESTAMP()`，`WHERE paypal_order_id=? AND (state='created' OR (state='capturing' AND updated_at < UTC_TIMESTAMP() - INTERVAL :timeout MINUTE))`，判定 `rowCount() === 1`。
   - `affectedRows=0` → 重读一次：已 `captured` 就短路成功；否则返回 `inProgress`，**不等待、不轮询、不调 PayPal**。
   - 两个并发请求在 InnoDB 行锁下串行化：后者重算 WHERE 必然不匹配 → 0 行。**不存在双 capture**（除非 claim 超时误判，那由 `PayPal-Request-Id` + `ORDER_ALREADY_CAPTURED` 补齐兜住）。
5. 调 capture：`POST /v2/checkout/orders/{id}/capture`，带 `PayPal-Request-Id: {paypal_order_id}-cap-1`，payload 显式带 `amount{value,currency_code}`。
6. 落账：`handleCaptureResponse()` 按 D3 表逐分支处置（见 §3.3）。

### 3.2 D6 三档（`Start` / `ReturnAction` / `CaptureService`）

| 位置 | 判定 | 处置 |
|---|---|---|
| `Start` | `StateException`（同单正在被其它请求准备） | 保留订单，`notice` "正在准备"，回购物车 |
| `Start` | `LocalizedException`（create-order 返回 4xx） | **cancel** + `restoreQuote`（确定未收款） |
| `Start` | 其它（5xx / 超时 / curl / 落行失败） | **保留订单**，`restoreQuote`，`error` "稍后再试" |
| `ReturnAction` | 由 `CaptureResult` 决定 | 只有 `failed_cancelled` 会 `restoreQuote`；其余分支不动订单 |
| `CaptureService` | `ORDER_NOT_APPROVED`、capture `status=DECLINED/FAILED` | `state=failed` + `orderManagement->cancel()`（`canCancel()` 为真时） |
| `CaptureService` | `INSTRUMENT_DECLINED` / `PAYER_ACTION_REQUIRED` | `state=failed`，**不 cancel**，回购物车换支付方式 |
| `CaptureService` | 404 / `INVALID_RESOURCE_ID` | `state=abandoned`，**不 cancel**（交给 `sales/orders/delete_pending_after`） |
| `CaptureService` | 5xx / 传输异常 / 2xx 无 capture id / 未分类 4xx | `releaseClaim()`（`capturing → created`）+ 保留订单 + `indeterminate` |
| `CaptureService` | 自身 DB 写失败（开票异常） | 订单置 `payment_review` + `addCritical`，**不丢"已收款"事实** |

### 3.3 D4 判定与唯一处置

- 比较：`capture.amount.value` ↔ `$order->getGrandTotal()`；`capture.amount.currency_code` ↔ `$order->getOrderCurrencyCode()`。
- 算法：字符串 → `^(\d{1,14})(?:\.(\d{1,4}))?$` → 小数右补零到 4 位 → 拼成整数比较。拒绝空、负号、`+`、科学计数、>4 位小数、>14 位整数（防 64 位溢出）。**容差 0**。
- 不一致：`state=amount_mismatch`；订单 `STATE_PAYMENT_REVIEW` + `sales_order_status_state` 的默认 status（实测已种子 `payment_review`）；写 `sales_order_status_history` 注释（含两侧金额与币种、capture id）；**不开发票、不写 `sales_payment_transaction`、不置 processing、不写 `additional_information['paypal_capture_id']`**（避免后台"Capture Online"按错误金额开票）；`NotifierInterface::addCritical` + `logger->critical`。

### 3.4 D7 单一写入者（已用 grep 验证）

`prepareInvoice` / `setState` / `setStatus` / `TransactionBuilder` 在本模块内**只出现在 `Model/CaptureService.php`**；`Controller/**` 命中数为 0。`Reconciler` 只调 `CaptureService` 的三个入口。

### 3.5 写序（为什么先写订单、后写 link）

`recordCapture()`（订单侧：交易 → 发票 → 状态 → 邮件）先执行，`markCaptured()`（link → `captured`）最后执行。
反向顺序的风险：link 已 `captured` 而发票写失败 → 之后每次返回都短路成功、永远不会补发票。
当前顺序的风险：link 停在 `capturing` → claim 超时回收 → 再 capture 得到 `ORDER_ALREADY_CAPTURED` → 走补齐 → `canInvoice()` 与 `getLastTransId()` 双闸门保证不重复开票/不重复建交易。

### 3.6 时区（新增证据）

`vendor/magento/framework/DB/Adapter/Pdo/Mysql.php:548` 在建立连接时执行 `SET time_zone = '+00:00'`，因此 `CURRENT_TIMESTAMP` 列默认值与 `UTC_TIMESTAMP()` 同钟 —— D3/D5 的 UTC 假设成立，`created_at`/`updated_at` 与 claim/退避比较可直接互算。

---

## 4. 契约与源码的冲突（**已按契约实现，需架构师裁决**）

**冲突 1：D4 的严格相等 vs `Start` 送值只保留 2 位小数。**

- 事实：`Start` 原实现（现迁至 `PaypalOrderManager`）用 `number_format($grandTotal, 2, '.', '')`（line items 路径用 `formatCents`，同样 2 位）送 PayPal；`sales_order.grand_total` 是 `decimal(20,4)`。
- 后果：若某订单 `grand_total` 的小数第 3–4 位非零（如 `12.3456`），PayPal 侧只会拿到 `12.35`，D4 的 scale=4 精确比较**必然判为 mismatch**，该订单永远只能落 `payment_review`。
- 契约自身的处置（§D4 代价 3 / §7-8）："修 `Start` 送出的 `amount.value` 格式，不是放宽校验"。
- 本轮选择：**不动送值格式**（改动会变更 PayPal 线上报文，需 sandbox 验证 7-8，且可能被 PayPal 以"币种精度不符"拒绝），严格校验照实现。两侧金额都写进注释、`last_error` 与 critical 告警，可人工处置。
- 需要裁决：是否在 7-8 实测后按币种精度改送值（`JPY` 0 位、`KWD` 3 位），或把 D4 的比较基准改为 link 表 `amount_requested`（即"与我们实际请求的金额一致"）。

**冲突 2（设计缺口，未改契约）：S6 在 cron 侧不可达。**

- 事实：D5 扫描口径含 `o.state NOT IN ('canceled','closed','complete')`。而 Magento 的 `sales_clean_orders` 会在 `sales/orders/delete_pending_after`（默认 480 分钟）后自动 cancel `pending_payment` 订单。
- 后果：若某单在 8 小时后被自动取消、而 PayPal 侧早已 `COMPLETED`，该 link 行从此**不再被扫描**，`orphan_captured` 只能靠"用户恰好点回返回页"触发。
- 本轮选择：S6 分支按契约完整实现（用户返回路径可达）；cron 侧不擅自扩大扫描口径（会与人工流程打架）。
- 需要裁决：P1 增加一条**独立窄扫描**（`o.state IN ('canceled','closed')` 且 link 非终态），或在 `sales_clean_orders` 前完成收敛（把 `reconcile_window_hours` 压到 < 8 并把退避阶梯压到窗口内）。

**冲突 3（窗口与退避不自洽，仅记录）**：退避阶梯 5+15+60+240+1440 = 1760 分钟 ≈ 29.3 小时 > 扫描窗口 24 小时。即 `max_attempts=5` 实际不可达，行会在 24 小时处被窗口静默丢弃。本轮按契约两个值都照实现，不改默认值。

---

## 5. 我解掉的待核实项与依据

| # | 结论 | 依据 |
|---|---|---|
| 7-4 | 锁后端 = `db`（`Magento\Framework\Lock\Backend\Database`，`SELECT GET_LOCK`），`lock($name, 5)` 可用 | `php -r 'include app/etc/env.php'` → `lock => ['provider' => 'db']` |
| 7-6 | `magento/module-cron` 实装版本 **100.4.9** → composer 约束取 `^100.4` | `composer.lock` 解析 |
| 7-7 | `insertOnDuplicate()` 返回 `$stmt->rowCount()`；MySQL 语义 1=插入 / 2=更新 / 0=无变化。用「更新列赋自身值」把 2 消除，只剩 1 与 0 两态作为仲裁信号 | 源码 `Pdo/Mysql.php:2170-2235`；**未做真库实测**（本轮禁止写库）→ 见 §7 QA-13 |
| 7-11 / 7-12 | 沿用架构师实测结论（`payment_review` 已种子；`additional_information` 为 `text`） | ARCH §7 |
| 新增 | MySQL 会话时区恒为 `+00:00`，`CURRENT_TIMESTAMP` 与 `UTC_TIMESTAMP()` 同钟 | `Pdo/Mysql.php:548` |
| 新增 | `Order::canInvoice()` 在 `payment_review` 下恒 false；`Order::canCancel()` 在 `payment_review` 下恒 false（`_canVoidOrder`） | `module-sales/Model/Order.php:633-715` |
| 新增 | `Magento\Framework\DB\Expr` 在 2.4.9 已不存在（php-db 迁移），故所有 SQL 走 `query($sql, $bind)` + 整型插值，不用 `Zend_Db_Expr` | `vendor/magento/framework/DB/` 目录实测 |

**仍未闭环（需 sandbox / 运维，代码已按"正确性不依赖外部假设"实现）**

| # | 状态 | 代码的兜底方式 |
|---|---|---|
| 7-1 capture 是否支持 `PayPal-Request-Id` | **未实测** | 主防线是本地 claim；该头是附加保护。若不支持，行为退化为「claim + `ORDER_ALREADY_CAPTURED` 补齐」，不会二次扣款（第二次会被 PayPal 拒为 `ORDER_ALREADY_CAPTURED`，进入补齐） |
| 7-2 422 响应体结构 | **未实测** | `extractIssue()` 同时读 `details[].issue` 与 `name`，两者都取不到则归入"未分类 4xx → 不可判定"，保守保留订单 |
| 7-3 `DUPLICATE_INVOICE_ID` | **已闭环（2026-12-09 sandbox）** | 实测同 `invoice_id` 连建两单均 201、不拒绝；代码已改为纯 `incrementId` + `custom_id`，保留重复发票专门报错分支（见 §11） |
| 7-5 cron 是否在跑 | **确认停摆**（系统 crontab 用 PHP 8.4，vendor 要求 ≥8.5） | `crontab.xml` 已写对；**P0-4 的运行验证 = NOT RUN**，需运维修 PHP 版本后验收 |
| 7-8 零/3 位小数币种 | **未实测** | 见 §4 冲突 1 |
| 7-9 eCheck `PENDING` 是否可能出现 | **未实测** | `pending_settlement` 分支已实现；若确认不可能，删分支即可（属收缩） |
| 7-10 日志可写性 | **未测**（未产生日志） | 新类当前走全局 logger，模块通道待 §6 决策 |
| `PayPal-Request-Id` 在 create-order 上 | **有意不加** | 契约只要求 capture 侧；create-order 若被拒会直接导致下单失败，收益（去重）低于风险。如 7-1 证明该头在 Orders v2 通用，可作为 P1 增强 |

---

## 6. 需 team-lead 决策的事项

1. **日志通道**（偏差 6）：是否批准在 `etc/di.xml` 追加 3 个 `<type>` 块，把 `CaptureService` / `Reconciler` / `PaypalOrderManager` 的 `logger` 参数指向既有虚拟类型 `Mohan\PaypalRest\Model\Logger\PaypalRest`（→ `var/log/mohan_paypalrest.log`）。这是 §5.3 末句明文允许的写法，不加 `<preference>`。
2. **冲突 1**（2 位小数送值 vs scale=4 严格校验）：是否在 7-8 实测后改送值格式，或改比较基准为 `amount_requested`。
3. **冲突 2**（S6 在 cron 侧不可达）：是否开 P1 窄扫描。
4. **Start 的 5xx 分支**：当前「保留订单 + `restoreQuote`」。代价是用户可能重新下单产生第二张订单（旧单 8 小时后被 `sales_clean_orders` 取消）。若更在意"不重复下单"，可改为不 `restoreQuote`（用户需联系客服重试）。

---

## 7. 留给 QA 的测试点

> 环境前提：需运维先 `setup:upgrade` 建表并启用模块；cron 需先修 PHP 版本。以下用例按 P0 分组，含并发与异常路径。

### P0-1 会话丢失不丢单
- **QA-1** 下单 → 跳 PayPal → **清空 cookie / 换浏览器** → 用带 `token` 的返回 URL 打开 → 期望：订单被 capture、`processing`、有发票；`sales_order_payment.additional_information` 与 link 表都有 capture id。**证明未读 session**。
- **QA-2** 同上，但用一个**不存在**的 `token` → 期望：`checkout/cart` + 错误提示，`mohan_paypalrest_order` 无新增行，日志有 `no link row`，无任何 PayPal 调用。
- **QA-3** `token` 为空 → 直接跳购物车，无日志 error。

### P0-2 重复触发幂等
- **QA-4** 正常 capture 成功后**刷新返回页 5 次** → 期望：`sales_payment_transaction` 只有 1 条 `capture`，`sales_invoice` 只有 1 张，订单邮件 1 封；第 2–5 次**不产生任何 PayPal 请求**（`debug_enabled=1` 时 `mohan_paypalrest.log` 应无新的 create/capture 记录，可用 sandbox 请求计数佐证）。
- **QA-5（并发）** 两个终端**同时**请求同一个返回 URL（间隔 < 100ms）→ 期望：一方 `captured`、一方 `in_progress`（页面提示"处理中"），**总计 1 笔 capture、1 张发票**；link 表最终 `captured`。
- **QA-6（并发 Start）** 同一订单**同时**两次 `mohanpaypalrest/express/start` → 期望：只新增 1 行 link（`attempt_seq=1`），另一请求复用同一个 `paypal_order_id`；若出现第二张 PayPal 单，日志应有 `lost the attempt_seq race` warning 且用户被送往**同一** `token`。
- **QA-7（重复 Start）** 30 分钟内连续 3 次进入 Start → 期望：始终复用同一个 `paypal_order_id`，`attempt_seq` 恒为 1；把 `reuse_ttl_minutes` 改成 1 后再试 → 新建 `attempt_seq=2`，PayPal 后台 `invoice_id` 仍为**纯 `{incrementId}`（无后缀）**，`custom_id` 同为 `{incrementId}`，**不报 `DUPLICATE_INVOICE_ID`**（7-3 已实测闭环，见 §11）。

### P0-3 金额/币种校验
- **QA-8** sandbox 用折扣/改价使 `grand_total` 与 PayPal capture 金额不等（例如下单后后台改价，或直接用 3–4 位小数总价）→ 期望：link `amount_mismatch`，订单 `payment_review`，**无发票、无 capture 交易**，后台通知 `addCritical`，状态历史注释含两侧金额。
- **QA-9** 币种不符（sandbox 用 JPY/USD 交叉构造）→ 期望同 QA-8。
- **QA-10** 金额完全相等（含 `12.3400` vs `12.34`）→ 期望**不得**误判为 mismatch（验证 scale=4 归一化）。
- **QA-11** 对 `amount_mismatch` 的订单点后台 "Capture Online" 开票 → 期望：报 `This PayPal order has not been approved...`（因未写 `paypal_capture_id`），**不会按错误金额入账**。

### P0-4 兜底对账
- **QA-12** 在 PayPal sandbox 侧手动 capture（或让返回请求在 capture 成功后、落账前被杀掉）→ 等 cron 跑一轮 → 期望：link 由 `created/capturing` 收敛为 `captured`，订单 `processing` + 1 张发票 + 1 条交易；日志有 `was already captured on the PayPal side; recovering`。
- **QA-13（DB 语义）** 在**临时表**（不得在业务表）验证 `INSERT ... ON DUPLICATE KEY UPDATE order_id = VALUES(order_id)` 的 `ROW_COUNT()` 三态：首次 1、重复 0。对应 7-7。
- **QA-14（异常）** 断网 / 把 `api-m.sandbox.paypal.com` 指向黑洞使 capture 超时 → 期望：订单**不被取消**，link 回到 `created`，页面提示"处理中"，`reconcile_count` 不变（本次不消耗退避次数）。
- **QA-15（异常）** 构造 5xx（sandbox 用无效 `PayPal-Request-Id` 或中间人返回 500）→ 期望同 QA-14，且下一轮 cron 会重试。
- **QA-16（S6）** 订单先被 cancel（后台手动或等 8 小时），再让 PayPal 侧 COMPLETED → 用户点返回 → 期望：link `orphan_captured`，订单状态**保持 canceled**，`addCritical` 通知，日志 critical。
- **QA-17（退避）** 用户批准后不返回、也不付款（PayPal 侧 `CREATED`）→ 期望：`reconcile_count` 按 5/15/60/240/1440 递增，`next_attempt_at` 相应后移，达到 `max_attempts` 时出现 `addMajor` 通知，**订单始终未被 cron 取消**。
- **QA-18（熔断）** 把 `reconcile_enabled` 设为 0 → 期望 cron 立即 return，无任何查询与请求。

### 通用
- **QA-19** `php bin/magento setup:upgrade` 后 `SHOW CREATE TABLE mohan_paypalrest_order`：2 个 UNIQUE、1 个普通索引、**0 个外键**，`created_at/updated_at` 为 `timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP [ON UPDATE CURRENT_TIMESTAMP]`。
- **QA-20** `php bin/magento setup:di:compile` 通过，且 `generated/code/Mohan/PaypalRest/Model/PaypalOrderLinkFactory.php` 已生成。
- **QA-21** 后台 `Mohan > PayPal REST > Advanced Options` 6 个新字段可见、可保存、`config:show` 能读到。

---

## 8. 本轮已执行的验证（可复现）

```bash
# 1. 语法：模块内 16 个 PHP 文件全部通过（PHP 8.5.9）
find . -name '*.php' -not -path './.git/*' | while read f; do /www/server/php/85/bin/php -l "$f"; done

# 2. XML：对真实 Magento XSD 校验（本机无 xmllint，用 UrnResolver + DOMDocument::schemaValidate）
#    db_schema.xml / crontab.xml / config.xml / adminhtml/system.xml / module.xml / di.xml /
#    payment.xml / frontend/routes.xml / checkout_index_index.xml  → 全部 XSD OK

# 3. AmountValidator 行为探针：10 条用例（含 0、4 位小数、负号、科学计数、5 位小数、14 位上限）全 PASS
# 4. link 资源层 SQL 语义单测（假连接，不碰库）：33 条断言全 PASS
#    覆盖 claim 的 affectedRows 判定、超时回收条件、interval 钳制、绑定而非拼接、
#    D5 扫描 SQL 的窗口/宽限/上限/退避/排除状态、insertAttempt 仲裁字段、
#    markAbandoned 只接受 reconcilable 状态、markCaptured 的 state 守卫
# 5. DI 装配静态检查：所有构造参数类型均可解析（仅 PaypalOrderLinkFactory 为 di:compile 生成）
```

### 8.1 门禁输出（原样摘录）

```
magento_p0_check.py --root <项目> --min-sev P0     → SUMMARY: 0 finding(s)          [PASS]
magento_module_check.py --root <项目>              → 1 finding: MG-M03 [P1]        [见下]
gates_engineering.py --root <项目>/app --min-sev P0 → 合计 P0 33 · 命中门禁 2/32
    E12 扣减无守卫        PASS   （本模块误报已按门禁要求加注说明）
    E26 OAuth 缺 state    1 FAIL （命中 app/code/Qiangvei/SeoAi，非本模块）
    E29 敏感端点无限流     32 FAIL （本模块占 3 处，见下）
api_contract_check.py --root <项目>                → [N/A] 没有接口（也没有 API.md）
```

**MG-M03 [P1]（既有问题，非本轮引入）**：`etc/module.xml` 的 `name="Mohan_PaypalRest"` 与目录名 `Qiangvei_magento2-paypal-rest-checkout` 不一致。这是该第三方 composer 包安装到 `app/code` 后的既有形态（`registration.php` 用 `Mohan_PaypalRest`，`PROJECT_STATE.md` 记录的路径也是它）。改目录名会牵动 composer 包名、`app/etc/config.php` 与运维脚本，**不在本轮范围**，建议由交付总监决定是否在 P1 统一命名。

**E29 [P0]（本模块 3 处，经复核为关键词误报，但按 P0 如实上报）**
命中文件：`Controller/Express/{Start,ReturnAction,Cancel}.php`。实际触发串是：
- `Start.php`：docblock 里引号之间的一段散文（`"inside" ... else's`）；
- `ReturnAction.php` / `Cancel.php`：面向客户的提示文案 `'Your payment is being processed...'` / `'...PayPal payment.'`。

规则 `SENSITIVE_ROUTE` 只做"引号内含 payment/code/verify/..."的关键词匹配，没有路由概念（同一条规则在全站命中 32 处，含 `bootstrap.php` 与 `SeoAi/Block/**` 这类非端点文件）。本模块这三个端点**不可被放大**：无凭据、无短信、无用户提交金额；无 link 行的请求只做一次索引查询、零 PayPal 调用；有效 token 因 claim 机制最多触发一次 capture。因此按 P0 上报而不自行加限流（实现限流需新增配置与共享存储，ARCH §6 未列入本轮范围，且可能误伤双击/刷新）。**需决策**：由反向代理对 `/mohanpaypalrest/express/*` 做边缘限速，或 P1 在模块内按 `paypal_order_id` 做轻量计数。

**NOT RUN / BLOCKED**

| 项 | 原因 |
|---|---|
| `setup:upgrade`（建表） | 任务书禁止；运维执行 |
| `setup:di:compile` | 同上 |
| 启用模块 / 结账页出现支付方式 | 同上 |
| 任何 PayPal sandbox 调用 | 无凭据且禁止下单 |
| cron 运行验证 | 系统 crontab PHP 版本不兼容（已知），**P0-4 业务验收 = BLOCKED** |
| 真库 `ROW_COUNT()` 三态实测（7-7） | 禁止写库 |
| 邮件发送、后台通知可见性 | 需启用环境 |

---

## 9. ARCH §10 Amendment 1 回改（第二轮，2026-12-09）

§10 优先于 §2/§3/§5 被修订处。本节逐条对齐 team-lead 下发的 10 项增量；架构师另行直发的
C4（退避阶梯 480min / `ReconcilePlan` / `reconcile_max_attempts=6`）按 team-lead 控制指令
**未执行**，见 §9.7。

### 9.1 逐文件回改点

| 文件 | §10 依据 | 回改内容 |
|---|---|---|
| `Model/AmountValidator.php` | §10.1.4 | 六方法定稿：`currencyPrecision()` / `normalize($orderAmount,$currencyCode)` → `{value,scaled,delta_scaled}` / `toScaledInt()` / `isSameCurrency()` / `validateCapture()` → `{ok,cause,diff_scaled}`（判定顺序 invalid_format → currency_mismatch → capture_vs_requested → requested_vs_order_total 固定）。精度源为 `Locale\Format::getPriceFormat(null,$code)['precision']`，按币种实例缓存 |
| `Model/PaypalOrderManager.php` | §10.1.5 / §10.4.2 | `normalize()` **只调一次**，同一个字符串同时进 PayPal payload 与 link 行；写 `rounding_delta = delta_scaled`；删 `number_format()` / `toCents()` / `formatCents()`，金额链路零浮点；`buildLineItems()` 等式改 scale=4（三位小数币种下按分比较恒不成立）；插入成功后 `scheduleFirstReconcile()` 落 `next_attempt_at = created_at + 5min` |
| `etc/db_schema.xml` | §10.2.5 / §10.1.3 | 新增 `claimed_at`（timestamp，nullable，无默认）、`rounding_delta`（int，not null，default 0）；索引仍为 `(state, created_at)`，**不**为 `capturing` 单开 `(state, claimed_at)`；无外键 |
| `Model/PaypalOrderLink.php` | §10.3 | 新增 `STATE_ORPHAN_DELETED='orphan_deleted'`（终态，收进 `TERMINAL_STATES`，**不**进 `RECONCILABLE_STATES`）；`get/setRoundingDelta()`、`get/setClaimedAt()` |
| `Model/ResourceModel/PaypalOrderLink.php` | §10.2.3 / §10.2.5 | `fetchReconcileBatch($batchSize,$windowHours,$claimTimeoutMinute,$settlementWindowDays,$maxAttempts)`：`LEFT JOIN sales_order`，**WHERE 无任何订单状态**，三态三锚（created→`created_at` 24h / capturing→`claimed_at` 10min / pending_settlement→`created_at` 30d）；`claim()`/`claimFromPendingSettlement()` 同语句写 `claimed_at`；新增 `markClaimed()`、`bumpAttempt()`（**不碰 `claimed_at`**）、`markOrphanDeleted()`、`scheduleFirstReconcile()`；其余迁移动作一律 `claimed_at = NULL` |
| `Model/CaptureService.php` | §10.1.4 / §10.2.7 / §10.3 | 第 2/3 段改调 `validateCapture()` 并按 `cause` 分流到同一 `amount_mismatch`；落账改**单事务**：`BEGIN` → `SELECT state,status FROM sales_order WHERE entity_id=? FOR UPDATE` → 复读 canceled/closed 则 `ROLLBACK` 转 `orphan_captured` → 复读无行转 `orphan_deleted` → 交易+发票+订单+payment **一次 `save()`** → `COMMIT`；`live_order_id IS NULL` 且 PayPal 有 COMPLETED capture → `orphan_deleted` |
| `Model/Reconciler.php` | §10.2.3 / §10.2.4 | 改调五参 `fetchReconcileBatch()`；删「按订单状态过滤」分支；新增 `orphan_deleted` / `orphan_captured` 两条告警分支；`APPROVED` 且订单行缺失/已关单 → 只 `abandoned` 告警、**绝不 capture**；记账改 `bumpAttempt()` |
| `Cron/Reconcile.php` | §10.2.3 | 新增 `settlement_window_days`（默认 30）并透传；`reconcile_window_hours` 语义收窄为「仅 created 态 backstop」 |
| `etc/config.xml` / `etc/adminhtml/system.xml` | §10.2.3 | 加 `settlement_window_days=30`；`reconcile_window_hours` label/comment 改为「纳管上界 backstop」 |
| `etc/di.xml` | §10.4.2 | 追加 3 个 `<type>`，把 `PaypalOrderManager` / `CaptureService` / `Reconciler` 的 `logger` 指向既有虚拟类型 `Mohan\PaypalRest\Model\Logger\PaypalRest`；**零 `<preference>`** |
| `Controller/Express/ReturnAction.php` | §10.3 | 新增 `OUTCOME_ORPHAN_DELETED` 分支（不承诺订单号，不宣称成功） |
| `Model/CaptureResult.php` | §10.3 | 新增 `OUTCOME_ORPHAN_DELETED` + `orphanDeleted()` 工厂，收进 success family |
| `Controller/Express/Start.php` | §10.1.5 | 无金额格式化可删；docblock 明确 `LocalizedException` 现同时覆盖 `AmountValidator` 守卫（回购物车、取消订单），这是唯一允许「因取整问题拦住支付」的位置 |

### 9.2 偏差与实现决策（编号续 §2）

12. **`scheduleFirstReconcile()`（新增资源层方法，§10.4.2 的落地方式）**
    §10.2.3 要求「`next_attempt_at = created_at + 5min` 在插入时表达」。`insertOnDuplicate()`
    只接受值不接受表达式（2.4.9 已无 `Magento\Framework\DB\Expr`），若在 PHP 里算 `created_at`
    会引入第二个时钟。故插入成功后立即执行一条
    `UPDATE ... SET next_attempt_at = created_at + INTERVAL 5 MINUTE WHERE order_id=? AND attempt_seq=? AND state='created' AND next_attempt_at IS NULL`，
    完全由 DB 时钟表达，且对 attempt_seq 竞争的败者天然 no-op。

13. **`saveOrderBundle()` 显式把 payment 加入 DB 事务**
    核对 `vendor/magento/module-sales/Model/ResourceModel/Order.php`：`Order::save()` **不**级联
    `sales_order_payment`。若只 `addObject($invoice)->addObject($order)`，`paypal_capture_id`
    不会落库（D1 兼容双写的另一半就丢了）。故 bundle 追加 `addObject($payment)`（仅在
    payment 已有 entity_id 时），仍是一次 `save()`、一个事务。

14. **§10.1.4 的守卫是防御性不变量**
    `abs(delta_scaled) >= 10**(4-precision)` 在 half-away-from-zero 取整下数学上不可达
    （`|delta| <= factor/2 < factor`）。保留它作为「若将来改取整模式，必须在这里炸」的断言，
    单测显式断言该行存在；同时断言真正的语义边界：`10.005 JPY → "10"`（差半个最小单位，
    §10.1 明确允许）、`10.9 JPY → "11"`。

15. **`formatScaled()` 是 §10.1.4 清单外的新增方法**
    行项目合计（item_total / shipping / tax / discount）是 1e-4 整数，仍需按币种精度渲染；
    `normalize()` 只接受「订单总额」语义且会做守卫，不适合复用。

16. **orphan 事故会有两条后台通知（故意）**
    `CaptureService` 在请求路径上发一条，`Reconciler` 在批量路径上再发一条（标题不同）。
    资金类事故宁可重复也不静默；批量通知用于「本次 cron 跑出了什么」。

17. **`bumpAttempt()` 的就近安全说明**
    门禁 E12（扣减无守卫）会命中 `reconcile_count = reconcile_count + 1`。这不是共享余额扣减，
    是自有记账行的有界重试计数器（PK 定位 + `state IN (...)` + 扫描侧 `reconcile_count < max`），
    按门禁要求把「为何安全」写在 SQL 语句上方的 3 行窗口内。

18. **`o.entity_id IS NULL` 且 PayPal 未 capture 的收口时点比 §10.2.4 表更晚**
    §10.2.4 表要求「`o.entity_id` 为 NULL + PayPal 非 `COMPLETED` → `abandoned`」。实现里
    `CREATED` / `PAYER_ACTION_REQUIRED` 仍先走退避阶梯，直到 `abandonIfExpired()` 才 `abandoned`；
    只有 `APPROVED` 与 404/`VOIDED`/`EXPIRED` 是立即 `abandoned`。差异仅「收口时点更晚」，方向一致，
    无资金风险（该行永不会被 capture：`APPROVED` 分支已显式拒绝 `orderGone || orderClosed`）。
    若要严格对齐，只需在 `CREATED` 分支加 3 行 `if ($orderGone) { markAbandoned(); alertNoCapture(); return; }`
    —— 待 team-lead 确认后改，本轮未动。

### 9.3 10-A 实测（§10.5 的精度口径）

`Magento\Framework\Locale\Format::getPriceFormat($locale,$code)['precision']`：

| 币种 | precision | 结论 |
|---|---|---|
| USD | 2 | 2 位小数 |
| JPY | 0 | 0 位小数 |
| KWD | 3 | 3 位小数 |
| EUR | 2 | 对照 |
| CNY | 2 | 对照 |

- 跨 `en_US` / `ja_JP` / `de_DE` / `ar_KW` / `zh_CN` 五个 locale **完全一致**；
- 跨 `global` 与 `crontab` 两个 area **完全一致**；
- 结论：精度是**币种驱动**（ICU `@currency=`），不是 locale 驱动，也不是 area 驱动。
  因此 `AmountValidator::currencyPrecision()` 只按币种缓存是安全的，cron 与前台同口径。

### 9.4 新增 QA 用例（§10 相关，含并发/异常路径）

**P0-3 金额（§10.1）**
1. USD 订单 `grand_total=10.0050` → 送 PayPal 与 `amount_requested` 均为 `10.01`，`rounding_delta=50`；
   抓包确认**没有第二个**格式化路径。
2. JPY 订单 `grand_total=1000.00` → PayPal `value="1000"`（不是 `"1000.00"`）；`amount_requested` 同值。
3. KWD 订单 `grand_total=1.2345` → `"1.235"`；打开 `transfer_line_items`，确认 `items[]` 与
   `amount.breakdown` **真的发出**（旧按分比较会静默不生效）。
4. 构造 `grand_total` 含 5 位小数/负号/科学计数 → `Start` 抛 `LocalizedException`，**订单被取消 +
   购物车恢复 + 回到 cart**，且**没有**任何 PayPal create-order 调用（日志无 create-order）。
5. PayPal 返回 capture `value` 比 `amount_requested` 少 0.01 → `state=amount_mismatch`、
   `cause=capture_vs_requested`、`diff_scaled=-100`、订单进 `payment_review`、
   **无发票 / 无 `sales_payment_transaction`**、critical 告警。
6. 建 PayPal 单后改订单总额再 capture → `cause=requested_vs_order_total`，处置同上。
7. PayPal 返回 capture 币种与订单币种不同 → `cause=currency_mismatch`（先于金额差判定）。

**P0-2 / 并发（§10.2.5 / §10.2.7）**
8. 两个并发 return 请求：一个拿到 claim（`claimed_at` 非空），另一个 `affectedRows=0` 只读本地、
   不重试、不 capture，返回 in_progress；`updated_at` 变化**不**影响 claim 归属。
9. 进程在 `capturing` 中被 kill：`claimed_at` 停在旧值，10 分钟后 cron 回收；
   期间任何 `reconcile_count + 1` / `next_attempt_at` / `last_error` 写入**都不得**刷新 `claimed_at`
   （否则活锁）。
10. capture 成功但发票写入抛异常：整个订单侧写入 `ROLLBACK`（无半张发票），订单落
    `payment_review` 并 critical 告警；link 行仍 `captured`，capture id 保留在 payment 上。
11. 复读 `FOR UPDATE` 拿到 `canceled`：不 bend 回、不开发票，落 `orphan_captured` + critical。
12. 与 `sales_clean_orders` 竞争：在 capture 事务窗口内触发 cron，确认最终**不会**出现
    「已开票 + 已取消」（旧两次提交会）。

**P0-4 兜底（§10.2.3 / §10.3）**
13. `sales_order` 行被物理删除但 PayPal 已 capture：`fetchReconcileBatch` 用 `LEFT JOIN` 取到
    `live_order_id IS NULL`，落 `orphan_deleted` + critical，`last_error` 内含 capture id。
14. `sales_order` 行被删但 PayPal 只是 `APPROVED`（钱未动）：只 `abandoned` + major 告警，
    **绝不** capture。
15. `created` 行：`created_at` 24h 内仍扫；`next_attempt_at` 未到不扫；`reconcile_count >= max` 不扫。
16. `capturing` 行：只按 `claimed_at` 判活；`claimed_at IS NULL` 视为过期可回收。
17. `pending_settlement` 行：按 `created_at` 30d 内继续轮询，**不受** 24h 窗口限制。

### 9.5 本轮验证输出（可复现）

```bash
# 1) 语法：16 个 PHP 文件全通过（PHP 8.5.9）
#    → "php -l failures: 0"

# 2) XML 对真实 XSD（UrnResolver + libxml_set_external_entity_loader 解析嵌套 urn:）
#    db_schema / crontab / config / di / module / adminhtml:system / frontend:routes / payment
#    → "xml failures: 0"

# 3) 单测（假连接/反射，不碰库）
#    /tmp/unit_amount_validator.php   41 passed, 0 failed
#    /tmp/unit_link_resource.php      44 passed, 0 failed
#    /tmp/unit_hardening10.php        84 passed, 0 failed   ← 本轮新增
#    合计 169 条断言

# 4) 五条完成判据
grep -n "o.state NOT IN" Model/ResourceModel/PaypalOrderLink.php      → (no output)
grep -c "claimed_at" etc/db_schema.xml                                → 1
grep -n "number_format\|toCents\|formatCents" Model/PaypalOrderManager.php Controller/Express/Start.php
                                                                      → (no output)
grep -n "STATE_ORPHAN_DELETED" Model/PaypalOrderLink.php              → :29 :52
grep -n "function currencyPrecision\|function validateCapture\|function normalize(string \$orderAmount" Model/AmountValidator.php
                                                                      → :63 :96 :155

# 5) 门禁
magento_p0_check.py --min-sev P0            → 0 finding(s)
magento_module_check.py                     → 1 finding: MG-M03 [P1] 模块名与目录名不一致（既有偏差，见 §2）
api_contract_check.py                       → N/A（本模块无 webapi/GraphQL 契约）
gates_engineering.py --min-sev P0           → P0 13，全部为 E29 误报（证据见下）
```

**E29（敏感端点无速率限制）—— 口径：范围外豁免（WAIVED），不是"误报"**

先纠正上一轮的口头结论。E29 的**规则本意是正当的**（敏感路由应有速率限制），所以不能整条
打成"误报"。准确口径分两半：

- **3 处是真实命中但属范围外缺陷**：`Cancel.php` / `ReturnAction.php` / `Start.php` 确实是
  三个 HTTP 端点，确实没有速率限制。但限流在 Magento 的标准位置是 nginx/反代层（与 CDN/WAF
  同一层），模块内再造一套会重复且难调；加限流也不在本轮改动清单内。
  → **本轮 WAIVED，owner = 运维（反代层）**，决策记录见 `DECISIONS.md` 2026-12-09 条目
  「E29 命中（"payment" 文案触发串）| 不在模块内加限流 | Magento 标准做法在 nginx/反代层」。
- **10 处是规则实现缺陷**：E29 用「含敏感词的引号字符串」近似"路由"，正则
  `['\"][^'\"]*(payment|charge|refund|...)[^'\"]*['\"]` 的 `[^'\"]` 可以**跨行、跨字面量**，
  于是把 docblock 散文、客户提示文案、PayPal API 路径常量都当成了路由声明。这 10 个文件
  是 DTO / 模型 / 资源模型 / cron 服务 / HTTP 客户端，**没有任何入站入口**，限流无处可加。

**规则位置与原文**（我执行的那份脚本，`md5 fb63c0be24832a8e8a26b5d0811e2781`）：

- 文件：`/tmp/gates_engineering.py`（本模块内**没有** `scripts/gates/` 目录，仓库副本不在
  本实例；team-lead 手上的 `scripts/gates/gates_engineering.py` 里查不到 E29，说明两份不同版本）
- 规则：`:1003` 注释 → `:1005` `SENSITIVE_ROUTE` 正则 → `:1008` `RATE_LIMIT` 正则 →
  `:1012-1025` `def e29_rate_limit(ctx)` → `:1135` 注册
  `("E29", "敏感端点无限流", e29_rate_limit, "登录/短信/支付路由无 rateLimit")`
- 一句话原意：后端文件里若出现含 login/payment/refund 等敏感词的引号字符串、且全文没有
  `rateLimit|throttle|limiter|bucket` 等标记，就报 P0。

**13 处命中完整列表**

| # | 文件:行 | 命中片段（`\n` 为真实换行） | 性质 | 为何不可执行 |
|---|---|---|---|---|
| 1 | `Controller/Express/Cancel.php:61` | `'You have cancelled your PayPal payment.'` | 客户提示文案 | 真端点，但命中行是 message 不是路由；限流归反代 → **范围外** |
| 2 | `Controller/Express/ReturnAction.php:67` | `'Your payment is being processed. Please check your order history later.'` | 客户提示文案 | 同上 → **范围外** |
| 3 | `Controller/Express/Start.php:21` | 跨行 docblock 散文（起止引号分属两行不同语句） | 正则跨引号伪命中 | 真端点，命中位置非路由声明 → **范围外** |
| 4 | `Model/AmountValidator.php:14` | 跨行 docblock 散文 | 伪命中 | 纯函数类，无 HTTP 入口 |
| 5 | `Model/CaptureResult.php:24` | `';\n\n    /** ... parked in payment_review. */\n    public const O` | 伪命中 | 不可变 DTO |
| 6 | `Model/CaptureService.php:73` | `'/v2/payments/captures/%s'` | PayPal **出站** API 路径常量 | 出站调用，非入站端点 |
| 7 | `Model/Client.php:63` | `' . base64_encode($clientId . '` | 跨两个字面量的伪命中 | HTTP 客户端，无入口 |
| 8 | `Model/PaymentMethod.php:22` | `';\n\n    protected $_code = self::CODE; ...` | 伪命中 | 支付模型 |
| 9 | `Model/PaypalOrderLink.php:33` | `';\n\n    /** States the reconciler may still advance ... */` | 伪命中 | 数据模型 |
| 10 | `Model/PaypalOrderManager.php:37` | `"\n * cannot drift. A rounding ... one minor unit or more ..."` | 伪命中 | 服务类 |
| 11 | `Model/Reconciler.php:160` | `':\n                if ($orderGone || $orderClosed) {` | 伪命中 | cron 服务 |
| 12 | `Model/ResourceModel/PaypalOrderLink.php:347` | `',\n            $this->getMainTable()\n        );` | 伪命中 | 资源模型 |
| 13 | `Model/TransactionService.php:14` | `'REFUNDED'` | 交易类型常量 | 非端点 |

合计：**3 真阳性（范围外，交运维在反代配） + 10 规则实现缺陷 = 13**。
门禁严重度是 P0，`DECISIONS.md` 记的是 P1 + 反代层承接 —— 两处口径不一致，需 team-lead 在
DECISIONS.md 里统一（我未改该文件，避免越权）。**代码内不加限流。**

### 9.6 仍未闭环（需环境/凭据，状态不变）

| 编号 | 项 | 状态 |
|---|---|---|
| 7-1 | `PayPal-Request-Id` 是否支持 capture 端点 | NOT RUN（无凭据） |
| 7-2 | 422 响应体是否含 `details[].issue` | NOT RUN |
| 7-3 | `DUPLICATE_INVOICE_ID` 触发条件 | DONE（2026-12-09 sandbox；同 invoice 连建两单均 201，见 §11） |
| 7-5 | cron 实际运行（系统 crontab PHP 8.4 与站点 8.5 不一致） | BLOCKED |
| 7-9 | eCheck `PENDING` → `COMPLETED` 全链路 | NOT RUN |
| 7-10 | `var/log/mohan_paypalrest.log` 可写性 | NOT RUN |
| 10-B | JPY `"1000"` / KWD `"1.234"` sandbox 实测 | NOT RUN（10-A 已用本地 Format 实测，见 §9.3） |
| 10-C | `FOR UPDATE` 与 `OrderManagement::cancel()` 的串行化实测 | NOT RUN（静态推理：两者都取 `sales_order` 行锁） |
| 10-D | 开票后 `cancel()` 是否变 no-op | NOT RUN |
| 10-E | 生产是否真有 3–4 位小数 `grand_total` | NOT RUN（需读生产库，禁止） |

### 9.7 按 team-lead 指令挂起、未执行

C4 增量（架构师直发，team-lead 判定作废并合并中）：

- `Reconciler::BACKOFF_MINUTES` 仍为 `[5, 15, 60, 240, 1440]`，`DEFAULT` 仍 1440；
- 未新增 `Model/ReconcilePlan.php`；
- `reconcile_max_attempts` 仍默认 5；
- `abandonIfExpired()` 仍以 24h 硬编码判定。

单测里显式断言了阶梯仍为旧值（`REC backoff ladder untouched (C4 is a separate increment)`），
确保这批改动不会与后续 C4 指令产生半套状态。

### 9.8 文档落盘记录

- 本文档的实际交付位置是模块内 `docs/IMPL-paypal-hardening.md`（追加 §9，未覆盖 §1–§8）。
- 上一轮误把 §9 写到 `/tmp/IMPL-paypal-hardening.md`（临时目录，重启即失），已在本轮并入项目。
- `DECISIONS.md` 中已存在 2026-12-09 的 E29 条目（"不在模块内加限流"），本轮只引用、未改动；
  如需把"记 P1"改成"WAIVED / 反代层 owner"，由 team-lead 在该文件登记。


---

## 10. 环境口径统一与 E29 口径裁决（2026-12-09，team-lead 补记）

### 10.1 环境口径
§1–§9 的实现与验证结论采自另一环境 `/www/wwwroot/mg_249_1`（PHP 8.5.9 / MySQL 8.4.10），该环境已不在本机。当前执行环境为 `/www/wwwroot/local.mg.com_249`（Magento CLI 2.4.9 / PHP 8.5.8 / MySQL 8.4.11 / 库 `local_mg_com_249`）。§1–§9 中的【源码】【实测】证据作为历史记录保留，**不得直接当作当前环境的已核实事实**；当前环境事实以 `PROJECT_STATE.md` 为准。

### 10.2 E29 口径统一（覆盖 §9.5 的 WAIVED 表述）
§9.5 将 E29 记为「范围外豁免（WAIVED，owner=运维反代层）」，与 `DECISIONS.md` 最新条目冲突。现统一如下：

- **最终口径**：E29 判为 **P0**，`owner = 后端`；模块内轻量限流 `Model/Throttle/RouteLimiter.php` + 配置项 `rate_limit_per_minute` 已实现并落盘（git HEAD `57e035f`）。
- **反代层**：nginx `limit_req` 为补充手段，由运维承接，**不是**模块内限流的替代。
- **适用范围**：仅本模块 3 条匿名支付路由（Start / ReturnAction / Cancel）为规则适用对象；§9.5 表中其余 10 处为规则实现缺陷（正则跨行伪命中），不构成需修复的端点。
- **§9.5 的 WAIVED 表述作废**，以本节为准。

### 10.3 C4 增量状态更正
§9.7 记载「C4 挂起未执行、`Model/ReconcilePlan.php` 未新增」。当前环境 git HEAD `57e035f` 中 `Model/ReconcilePlan.php` **已存在**，说明 C4 增量已在 §9 落盘后补做。§9.7 的记载仅对 §9 签署时点有效，当前状态以代码为准。

### 10.4 严禁项
本次口径统一**未执行**任何环境操作：`setup:upgrade`、`setup:di:compile`、修 cron 指向、保存支付配置、sandbox 调用全部 NOT RUN。第 3 步须待用户备好凭据并单独授权。

---

## 11. invoice_id 修复实施记录（2026-12-09，用户拍板 A）

- **改动文件**：`Model/PaypalOrderManager.php`（备份 `/tmp/PaypalOrderManager.php.bak-invoice-20261209`）。`php -l` 通过，`cache:flush` 完成。
- **代码变更**：`buildCreateOrderPayload()` 去掉 `attemptSeq` 入参；`invoice_id` 与 `custom_id` 均改为纯 `incrementId`；debug create-order 日志新增 `invoice_id` / `custom_id` 两个字段；新增 `DUPLICATE_INVOICE_ID` 专门分支（明确提示、error 日志、不扣款、不自动取消订单）。
- **验证**：反射调用 payload 组装，`invoice_id = custom_id = reference_id = DEV-000000003`；PayPal `GET /v2/checkout/orders/{id}` 反查同 `invoice_id` 两单 `9TK8716473696103A` / `2WP64390X0463493D` 字段一致，均 HTTP 201 未被拒。
- **§7-3 状态**：NOT RUN → **DONE**（本 sandbox 账户不拒绝重复 `invoice_id`，后缀方案无必要）。
- **未做**：模块内无 Test 目录与 PHPUnit 配置，未新增单测文件；以反射 + PayPal 实单反查替代。历史三笔 `DEV-000000001`~`003` 已 CAPTURED，PayPal 侧 invoice_id 无法回改。

## 12. Webhook implementation record (2026-12-09 22:30 CST)

### 12.1 Files
| File | Change |
|---|---|
| `Controller/Webhooks/Index.php` | NEW. `HttpPostActionInterface` + `CsrfAwareActionInterface`; raw body; 400/429/503/200 |
| `Model/Webhook/Verifier.php` | NEW. verify-signature call, fail-closed checks, sandbox-only opt-out |
| `Model/Webhook/EventProcessor.php` | NEW. event claim / dispatch / idempotency / audit |
| `etc/db_schema.xml` + `etc/db_schema_whitelist.json` | NEW table `mohan_paypalrest_webhook_event` |
| `etc/adminhtml/system.xml` + `etc/config.xml` | 3 new config fields, defaults 0 / empty / 60 |
| `etc/di.xml` | 3 new logger bindings to the module channel |
| `Model/Throttle/RouteLimiter.php` | `webhook` route code with its own 60/min budget |

### 12.2 Verification
`php -l` on all 4 touched PHP files OK; all 4 XML files parse; whitelist JSON
parses; effective config read via ScopeConfig: `sandbox=1`,
`skip_verification_sandbox=0`, `webhook_rate_limit_per_minute=60`.
Class load: all 3 new classes OK. Route verified over HTTP on the real base URL.

### 12.3 Rollback
`git checkout -- <files>`; delete the three new files; `DROP TABLE
mohan_paypalrest_webhook_event`; remove the 3 config rows. Full pre-change
archive: `/tmp/webhook-before-20261209.tar.gz`.

### 12.4 Operator prerequisites
Create the webhook in the PayPal Developer Dashboard pointing to the URL in
ARCH §12.6, subscribe to the four event types in ARCH §12.3, and paste the
Webhook ID into **Mohan > PayPal REST Checkout > API Credentials > Webhook ID**.
Until that ID is set, verification fails closed with HTTP 400 — this is intended.

## 13. Webhook URL hint + end-to-end verification (2026-12-09 23:17 CST)

### 13.1 Files
| File | Change |
|---|---|
| `Block/Adminhtml/System/Config/WebhookUrlHint.php` | NEW. `Magento\Config\Block\System\Config\Form\Field` subclass, overrides `_getElementHtml()` |
| `etc/adminhtml/system.xml` | NEW field `webhook_url_hint` (`type="label"`, sortOrder 45) under `webhook_id`; static placeholder comment replaced |

Pre-change archive: `/tmp/webhook-hint-before-20261209.tar.gz`.

### 13.2 Implementation notes
- Base URL selection: `web/secure/base_url` if `web/secure/use_in_frontend = 1`,
  else `web/unsecure/base_url`; then `rtrim(..., '/') . '/mohanpaypalrest/webhooks/index/'`.
- Four status states: empty Webhook ID (red), internal host (amber), sandbox
  skip on (green), all-ready event checklist. Mode badge from
  `mohan_paypalrest/api/sandbox`.
- Copy button uses `Magento\Framework\View\Helper\SecureHtmlRenderer`
  (`renderEventListenerAsTag`) so the admin CSP does not strip it; no inline script.
- `type="label"` is a native read-only field — verified zero `core_config_data` rows.

### 13.3 Verification output (A-level)
- `php -l` OK; XML parses; `Structure::getElement('mohan_paypalrest/api/webhook_url_hint')`
  → `type=label` with the correct frontend_model.
- Rendered field value decoded → `http://local.mg.com:249/mohanpaypalrest/webhooks/index/`;
  copy button and all four status strings present.
- `core_config_data` rows for `webhook_url_hint` = **0**.
- `cache:flush` executed.

### 13.4 DEV-000000005 end-to-end money-path verification (A-level)
An operator placed a real sandbox order; verified after completion:
- PayPal order `69671313YT5172717`, HTTP 200, status `COMPLETED`.
- `invoice_id = DEV-000000005`, `custom_id = DEV-000000005`,
  `reference_id = DEV-000000005` — no `-1` suffix; `items` = 1, `shipping` present.
- Magento: order `processing/processing`; link `state=captured`,
  `capture_status=COMPLETED`, `attempt_seq=1`;
  `grand_total = amount_captured = 154.9900`; capture transactions = 1,
  invoices = 1 (no double booking).
- Debug log: `order_id=DEV-000000005 attempt_seq=1`,
  `invoice_id=DEV-000000005 custom_id=DEV-000000005`,
  `item_count=1 has_breakdown=1 has_shipping=1 pref=SET_PROVIDED_ADDRESS`.

This closes the "new order E2E" item that PROJECT_STATE had listed as pending.
The three historic orders `DEV-000000001`~`003` remain unchangeable on PayPal's
side.

### 13.5 Rollback
Delete `Block/Adminhtml/System/Config/WebhookUrlHint.php` and restore
`etc/adminhtml/system.xml` from `/tmp/webhook-hint-before-20261209.tar.gz` (or
`git checkout --`), then `cache:flush`. No DB rollback needed.
