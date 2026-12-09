# ARCH — PayPal REST 支付模块 P0 加固实现契约

> **环境口径声明（2026-12-09 补记，team-lead）**：本文的环境锚点及全部【源码】/【实测】证据采自**另一环境** `/www/wwwroot/mg_249_1`（PHP 8.5.9 / MySQL 8.4.10），该环境已不在本机。当前执行环境为 `/www/wwwroot/local.mg.com_249`（Magento CLI 2.4.9 / PHP 8.5.8 / MySQL 8.4.11 / 库 `local_mg_com_249`）。本文结论作为历史契约记录保留，**不得直接当作当前环境的已核实事实**；当前环境事实以 `PROJECT_STATE.md` 为准，跨环境沿用版本、配置、授权须逐项复验。

| 项 | 值 |
|---|---|
| 文档 | `docs/ARCH-paypal-hardening.md` |
| 模块 | `Mohan_PaypalRest`（`app/code/Qiangvei/magento2-paypal-rest-checkout`） |
| 阶段 | Phase 3 · P0 加固 · **只定契约，不含实现代码** |
| 架构决策人 | 陆承构（Magento 首席架构师） |
| 状态 | Proposed（待后端实现 + QA 验证后转 Accepted，转 Accepted 后不可变，变更须新开 ADR） |
| 环境锚点（签署时另一环境 mg_249_1） | Magento 2.4.9（`magento/framework` 103.0.9、`module-sales` 103.0.9、`module-payment`/`module-checkout` 100.4.9）· PHP 8.5.9 · MySQL 8.4.10。当前执行环境 `local.mg.com_249`：Magento CLI 2.4.9 / PHP 8.5.8 / MySQL 8.4.11；见文首环境口径声明。 |
| 本轮不触碰 | `vendor/magento/*`、`pub/static`、`generated`、`var`、`app/code/Qiangvei/{SeoAi,ScrollTop}`、其他第三方模块、任何 `Model`/`Controller`/`etc` 文件 |

## 核实声明

本文出现的每个 Magento 标识符，标注了核实来源：

- **【源码】** = 在签署时另一环境 `/www/wwwroot/mg_249_1/vendor/magento/*` 中逐行读过（该环境已不在本机；证据作历史保留，**不可当作当前环境 `local.mg.com_249` 的已核实事实**）；
- **【实测】** = 在本实例以只读方式跑过（`php -r` / `SELECT` / `-l` 语法检查）；
- **【外部】** = PayPal 官方文档，非 Magento 源码，已注明 URL；
- **【待核实】** = 未验证，实现前必须补验证，附验证方法。

PayPal 侧的 issue code 与幂等头属【外部】，其**在 sandbox 的实测结果**列入第 7 节待确认项。

---

## 1. 背景

### 1.1 现场事实（A 级）

> 以下为**签署时环境 mg_249_1** 的现场事实，非当前环境现状；当前环境状态见 `PROJECT_STATE.md`。

| 事实 | 证据 |
|---|---|
| 模块未注册：`app/etc/config.php` 无 `Mohan_PaypalRest`；`module:status` = disabled | `PROJECT_STATE.md`（2026-12-09） |
| 配置值未保存（`payment/mohan_paypalrest/*` 不存在） | 同上 |
| git HEAD `fe6fca6`，工作区干净，7 个 PHP 文件语法通过 | 同上 |
| `db.table_prefix` 为空串，只有一个 `default` 连接 | 【实测】读 `app/etc/env.php` |
| 全库无 `mohan_paypalrest_*` 表 | 【实测】`SHOW TABLES` 口径（模块从未安装） |
| 现有 3 个 Controller 全部只依赖 `Magento\Checkout\Model\Session::getLastRealOrder()` | 【源码】`Controller/Express/Start.php:43`、`ReturnAction.php:43`、`Cancel.php:25` |
| `Start.php` 用 `setAdditionalInformation('paypal_order_id', ...)` 无判重直接覆盖，随后 `orderRepository->save()` | 【源码】`Start.php:119-120` |
| `ReturnAction.php` 拿到 `token` 后**直接** `POST /v2/checkout/orders/{id}/capture`，无任何"是否已 capture"判断 | 【源码】`ReturnAction.php:62-67` |
| `ReturnAction.php` 从不读 `capture.amount` / `currency_code` 做校验，只读 `id` 与 `status` | 【源码】`ReturnAction.php:69-77` |
| `ReturnAction.php` 与 `Start.php` 在 `catch (\Throwable)` 里 `orderManagement->cancel()` | 【源码】`Start.php:136-138`、`ReturnAction.php:126-128` |
| `Client::postJson()` 只 `setHeaders()` 两个头（`Authorization`、`Content-Type`），无自定义头通道 | 【源码】`Model/Client.php:126-135` |
| 模块已自带独立日志通道 `Mohan\PaypalRest\Model\Logger\PaypalRest` → `var/log/mohan_paypalrest.log` | 【源码】`etc/di.xml` virtualType |
| 无 `etc/crontab.xml`、无 `etc/db_schema.xml`、无 `Setup/` 目录 | 【源码】目录树 |

### 1.2 五类约束

| 约束类 | 本轮取值 | 对架构的硬影响 |
|---|---|---|
| 规模 | SKU/订单量未提供；按"单库单节点、日订单 ≤ 万级"设计 | 反查必须走索引，禁止全表扫描；扫描批次必须限额 |
| 延迟 | PayPal 返回路径（ReturnAction）落在用户浏览器等待链上 | 幂等短路口不得调 PayPal（去掉一次 ~300–800ms RTT） |
| 成本 | 不自建消息队列、不新增中间件 | 兜底只用 cron + 本模块既有 Client，不引入 webhook 公网端点 |
| 合规 | 不在日志/DB 落卡数据与 token；`Client` 已声明不落凭据 | `last_error` 只存金额、状态、issue code，不存响应体全文 |
| 团队能力 | 只有 1 名后端 + 1 名 QA，无 7×24 值守 | 兜底必须"自愈为主、告警为辅"，不能依赖人工盯盘 |

### 1.3 四个 P0 的复核结论

**P0-1（丢单）成立。** `ReturnAction.php:43` 与 `Start.php:43` 都以 `checkoutSession->getLastRealOrder()` 为唯一订单来源。`getLastRealOrder()` 读的是 checkout session（`Magento\Checkout\Model\Session`），浏览器换设备、清理 cookie、session 过期（默认 `session/cookie/lifetime` 之外还有 PHP `gc_maxlifetime`）任一发生即返回空订单 —— 代码随即 `redirect('checkout/cart')`。此时 PayPal 侧可能已 `APPROVED` 甚至已扣款，Magento 订单永久停在 `pending_payment`。

**P0-2（重复触发）成立，且是两个独立缺口。**
- 缺口 A（Start）：`Start.php:119` 每次进入都新调 `/v2/checkout/orders` 并把新 `id` 覆盖写进 `additional_information`。同一订单可对应 N 个 PayPal order，旧的全部成为无主单。
- 缺口 B（ReturnAction）：`ReturnAction.php:63` 无论此前是否 capture 过都再发 capture 请求。用户刷新返回页、浏览器预取链接、或双标签返回，都会触发第二次 capture。

**P0-3（金额不校验）成立。** `ReturnAction.php:69-77` 只取 `id` 与 `status`；`amount.value` / `amount.currency_code` 仅在写交易 `RAW_DETAILS` 时被当字符串拼进去（`:90`），从未参与比较。

**P0-4（无兜底）成立。** 全模块唯一的订单状态收敛点是 `ReturnAction`。没有 cron、没有 webhook、没有后台补单入口。

**额外发现（不在四个 P0 内，但会直接造成资金损失，必须同轮修）：**

> `sales_order` 的 `pending_payment` 订单会被 Magento **自己**取消。
> 【源码】`Magento\Sales\Model\CronJob\CleanExpiredOrders::execute()` 按 `status = 'pending_payment'` 且 `TIMEDIFF(CURRENT_TIMESTAMP, updated_at) >= lifetime*60` 逐单调 `OrderManagementInterface::cancel()`；`lifetime` 取自 `sales/orders/delete_pending_after`，默认 **480（分钟）**【源码】`vendor/magento/module-sales/etc/config.xml:33`，后台字段名 "Pending Payment Order Lifetime (minutes)"【源码】`vendor/magento/module-sales/etc/adminhtml/system.xml:137`；驱动 cron 任务 `sales_clean_orders`，`0 * * * *`【源码】`vendor/magento/module-sales/etc/crontab.xml`。
>
> 即：**8 小时后，一笔已扣款但未入账的订单会被系统自动 cancel。** 兜底窗口必须显著小于 8 小时，且必须显式处理"订单已 canceled 但 PayPal 已 COMPLETED"这一态（见 D5 / 状态机 S6）。

---

## 2. 决策

格式：**决策 → 替代方案与否决理由 → 代价**。每条只给一个结论。

### D1 反查机制：新增 `mohan_paypalrest_order` 轻表，`paypal_order_id` 唯一键反查

**决策。** 新增一张本模块自有表 `mohan_paypalrest_order`，作为 `paypal_order_id → Magento order` 的唯一权威反查索引。同时**保留** `additional_information['paypal_order_id']` 与 `['paypal_capture_id']` 的写入（向后兼容 `PaymentMethod::capture()` 与 `refund()`），但**它不作为反查依据、不参与任何幂等判定**。

**替代方案与否决理由：**

- **(b) 复用 `sales_order_payment.additional_information` —— 否决，理由是硬技术不可行 + 语义不可靠。**
  1. 该列是 `text` 类型【源码】`vendor/magento/module-sales/etc/db_schema.xml`（`<column xsi:type="text" name="additional_information" ...>`），【实测】`SHOW COLUMNS` 返回 `text / Null=YES`。MySQL 的 TEXT 列不能建不带前缀长度的普通索引，而 Magento 声明式 schema 的 `<index>` 元素**只接受** `indexType`（`btree`/`hash`/`fulltext`）、`referenceId`、`disabled` 三个属性【源码】`vendor/magento/framework/Setup/Declaration/Schema/etc/index.xsd:21-24`，**没有列前缀长度的表达方式**。结论：无法给 `paypal_order_id` 建索引 → 反查退化为 `sales_order_payment` 全表扫描。
  2. 该列被 `Magento\Sales\Model\ResourceModel\Order\Payment::$_serializableFields = ['additional_information' => [null, []]]`【源码】接管序列化，序列化器由 `app/etc/di.xml:170` 绑定为 `Magento\Framework\Serialize\Serializer\Json`，即库内存的是 JSON 文本 —— 无法用 SQL 做等值过滤以外的任何定位，更无法加 DB 级唯一约束。
  3. 幂等需要**原子性**。`setAdditionalInformation()` 是读-改-写整个 JSON blob【源码】`Magento\Sales\Model\Order\Payment\Info::setAdditionalInformation():159-171`，两个并发请求必然出现 Last-Writer-Wins —— 这正是 P0-2 缺口 A 的成因，用它当幂等载体等于让缺陷自我复制。
- **(c) quote 侧 —— 否决。** 订单落库后 quote 被置 `is_active=0`，`Magento_Sales` 的 `sales_clean_quotes` cron 会清理；且 quote 与 order 是 1:N 关系，quote 侧无法表达"这笔 PayPal order 属于哪一笔 Magento 订单"这一终态事实。P0-4 要跨 8 小时对账，quote 侧没有那个寿命。

**代价。**
1. 多一张表、多一次 `setup:upgrade`（运维已获授权）。
2. 需要在 `ReturnAction` / `Cancel` / cron **三处**都改用新反查，改面比"只给 `additional_information` 加个读取"大。
3. 双写 `additional_information` 带来一致性负担：以新表为准，`additional_information` 写失败只记日志不阻断（它是兼容层，不是账本）。
4. 新增表无历史数据可回填 —— 本模块从未安装，无历史行，**不需要 `Setup/Patch/Data` 回填**，也不需要 `Setup/Patch/Schema`（声明式 schema 由 `setup:upgrade` 直接建表）。

### D2 Start 幂等：复用已有「有效」PayPal order，不新建；判定依据是本地 link 表 + 短租期，实现位置在 Model 层

**决策。**
- 复用条件（三条全真）：① 该 `order_id` 存在 link 行且 `state = 'created'`；② `created_at > UTC_TIMESTAMP() - INTERVAL :reuse_ttl_minutes MINUTE`（默认 180 分钟）；③ 该行 `paypal_order_id` 非空。满足 → **直接复用**该 `paypal_order_id` 生成跳转 URL，**不调 PayPal create-order**。
- 否则新建，`attempt_seq = 该 order_id 已存在的最大 attempt_seq + 1`。
- 竞态互斥用 `Magento\Framework\Lock\LockManagerInterface`（锁名 `mohan_paypalrest_start_{orderId}`，`lock($name, 5)`）；抢不到锁 → 走只读复用路径（读最近一条 `created` 行），读不到则提示"请稍后重试"。
- **实现位置：`Model/` 层**（`Model/PaypalOrderManager`），**不在 Controller**。Controller 只负责：会话取单 → 调 manager → 302。

**替代方案与否决理由：**

- **每次 Start 都新建 —— 否决。** 这正是 P0-2 缺口 A。代价是每次刷新都多一个 PayPal order，且旧 order 上的用户批准动作会失效（用户可能已在旧单页面上点了确认）。
- **永远复用、不设 TTL —— 否决。** PayPal order 本身有有效期（approve 链接会失效），复用一张过期单会让用户落到 PayPal 的错误页，且每次重试都撞同一张死单，形成死循环。
- **用条件 UPDATE 的受影响行数做互斥（不用锁）—— 否决用于 Start。** 条件 UPDATE 需要有一个"必须唯一"的本地键可抢。Start 竞争的是**外部资源创建**，本地唯一键只能表达"唯一尝试序号"，表达不了"唯一有效尝试"；而捕获阶段抢的是**本地资金状态转移**，那里必须持久化，锁不适用（见 D3）。两处机制不同，是刻意的。
- **把 create-or-reuse 放进 Controller —— 否决。** cron（D5）与将来的后台补单需要同一段逻辑，放 Controller 会逼出一份复制实现。

**代价。**
1. 引入 `LockManagerInterface` 依赖（已核实 `app/etc/di.xml:38` 把 `Magento\Framework\Lock\LockManagerInterface` 绑定到 `Magento\Framework\Lock\Proxy`，无需我们写 preference）。
2. 180 分钟 TTL 是经验值：TTL 内若 PayPal 单已失效，用户会看到 PayPal 侧过期页并返回重试；此时 TTL 内仍会复用死单 —— 可接受（用户重试成本 = 一次点击），换来的是零额外 API 调用。
3. **`invoice_id` 与 Magento 订单号对齐。** 按 Magento 核心 `module-paypal`（NVP `INVNUM` = `getIncrementId()`）传**纯 `incrementId`**，不带 `attemptSeq`；`custom_id` 同为纯 `incrementId`，`reference_id` 保持纯 `incrementId`。`attempt_seq` 只留在本地 link 表用于并发去重与审计，不进入发往 PayPal 的订单号。原「必须加后缀」源于 §7-3 的未验证假设；2026-12-09 sandbox 实测同 `invoice_id` 连建两单均 201 且不拒，详见 §11。

### D3 ReturnAction 幂等：**先查本地、再调 PayPal**；本地 `state = captured` 直接短路上成功页；抢 claim 用条件 UPDATE 的行数判定

**决策。** 处理顺序固定为六步，不得调换：

1. `paypal_order_id = request['token']`，为空 → 跳 `checkout/cart`（保持现状）。
2. **反查本地**：`SELECT ... WHERE paypal_order_id = ?` 得 `order_id`；查不到 → 记 error，跳 `checkout/cart`。**此步不读 session**（修 P0-1）。
3. **幂等短路**：若 link 行 `state = 'captured'` → **不调 PayPal、不重建发票、不重发邮件**，直接 `redirect('checkout/onepage/success')`。
4. **抢 claim（原子）**：
   ```sql
   UPDATE mohan_paypalrest_order
      SET state = 'capturing'
    WHERE paypal_order_id = ?
      AND ( state = 'created'
         OR (state = 'capturing' AND updated_at < UTC_TIMESTAMP() - INTERVAL :claim_timeout_minute MINUTE) )
   ```
   - `affectedRows = 1` → 本进程获得执行权，进第 5 步。
   - `affectedRows = 0` → **不报错**。回到第 3 步重读一次：已是 `captured` → 短路上成功页；仍是 `capturing` → 说明另一进程正在处理，**不等待、不轮询**，跳成功页并提示"支付处理中，稍后可在订单详情查看结果"（D5 的 cron 会在下一轮把它收敛到终态）。
5. **调 PayPal capture**：`POST /v2/checkout/orders/{id}/capture`，带 `PayPal-Request-Id: {paypal_order_id}-cap-1`，payload 显式带 `amount{value, currency_code}` = `amount_requested`（D4）。
6. **落账 + 置终态**：校验金额（D4）→ 通过则 `state='captured'`、写 `sales_payment_transaction`、开发票、订单置 `processing`；不通过见 D4。

**替代方案与否决理由：**

- **先查 PayPal 状态（`GET /v2/checkout/orders/{id}`），状态 `COMPLETED` 就短路 —— 否决作为第一判据。** 理由三条：① 每次刷新都多一次 PayPal RTT，落在用户等待链上；② PayPal 状态是**最终一致**的，capture 成功后短时间内 `GET` 可能仍返回旧状态，用它做短路会漏，用它做"未 capture"判定会重复扣款；③ 幂等判定的权威源必须是**我们自己的账本**，否则我们无法解释"钱为什么扣了两次"。PayPal 查询只在**本地状态不可判定**时使用（第 5 步已知幂等冲突、D5 cron 扫描）。
- **只查本地、完全不看 PayPal —— 否决。** 若 PayPal 侧已 capture 而我们本地因进程崩溃停在 `capturing`，单靠本地永远收不回来。所以有 stale claim 超时 + `ORDER_ALREADY_CAPTURED` 兜底补齐（见下）。
- **用 `LockManagerInterface` 保护 capture —— 否决用于 capture。** 锁随进程死亡即释放，但资金状态必须持久且可恢复；`capturing` 卡死必须能被**超时回收**而不是被"锁自动释放"掩盖。捕获阶段唯一的互斥机制是 DB 行状态。

**竞态与异常分支（必须逐条实现，不允许"统一 catch"）：**

| PayPal 响应 | 判定 | 处置 |
|---|---|---|
| 2xx + `capture.status = COMPLETED` | 成功 | 进 D4 校验 |
| 2xx + `capture.status = PENDING`（eCheck 等资金待清算） | 未定 | `state='pending_settlement'`，记 `paypal_capture_id`；**不入账、不开发票**；订单置 `payment_review`；交 D5 轮询 capture 状态 |
| 2xx + 其它 status（`DECLINED`/`FAILED`） | 失败且确定未收款 | `state='failed'`，订单可 `cancel` + `restoreQuote`（保留现状 UX） |
| 422 且 `details[].issue = ORDER_ALREADY_CAPTURED` | **已收过款，我们漏记** | **不抛错**。转 `GET /v2/checkout/orders/{id}` 取回 `purchase_units[0].payments.captures[0]`，补齐本地记录并走 D4 校验（"对账补齐"路径） |
| 422 且 `issue = ORDER_NOT_APPROVED` | 用户没批准，确定未收款 | `state='failed'`，cancel + `restoreQuote` |
| 422 且 `issue = INSTRUMENT_DECLINED` / `PAYER_ACTION_REQUIRED` | 需用户重试新资金源 | `state='failed'`（允许重新 Start 建新单），不 cancel 订单，回购物车并提示换支付方式 |
| 404 / `INVALID_RESOURCE_ID` | token 不存在 | `state='abandoned'`，回购物车 |
| 5xx / 网络超时 / curl 异常 | **不可判定**（钱可能已扣） | `state` **回滚到 `'created'`**（释放 claim，让 D5 与下次返回都能再试），**订单绝不 cancel**，提示"支付处理中" |

**代价。**
1. 多一条 `UPDATE` + 一次重读（约 1–2ms），换掉一次 PayPal RTT。
2. 「`affectedRows = 0` 就跳成功页」这个语义需要后端准确实现（不能当成失败）；QA 必须用并发双请求验证。
3. 「`ORDER_ALREADY_CAPTURED` 补齐」这条路径要写一次 `GET /v2/checkout/orders/{id}` 并复用同一套落账逻辑 —— 落账逻辑必须抽成一个方法，否则会出现两份开发票代码。

### D4 金额/币种校验：按最小单位**精确相等**，容差 0；不一致时**唯一处置 = 置 `payment_review`，不开发票、不入账、告警**

**决策。**

- **比较对象**：`purchase_units[0].payments.captures[0].amount.value` ↔ `$order->getGrandTotal()`；`amount.currency_code` ↔ `$order->getOrderCurrencyCode()`。
  - 理由：`Start.php:57-58` 送出去的就是 `getOrderCurrencyCode()` + `getGrandTotal()`。改用 `base_grand_total` / `base_currency_code` 会与送出值口径不一致，在多币种站点必然误判。
- **比较算法**：**不做浮点比较**。以字符串解析成 scale=4 的整数（即 1/10000 单位）后比较：
  1. `trim()`，拒绝空、拒绝科学计数法、拒绝负号（金额必须 ≥ 0）；
  2. 匹配 `/^(\d+)(?:\.(\d{1,4}))?$/`；小数位 > 4 或含其它字符 → 视为**格式非法**（等同不一致）；
  3. 小数部分右补零到 4 位，与整数部分拼接后转 `int`。
  - 为什么 scale=4：`sales_order.grand_total` 是 `decimal(20,4)`【源码】`vendor/magento/module-sales/etc/db_schema.xml`，PayPal 对不同币种返回不同小数位（JPY 整数、USD 两位、KWD 三位）。统一到 1e-4 整数即可跨币种比较，且不需要引入"币种小数位"知识表。全部金额上限 < 9×10^15 时不会溢出 64 位整数。
- **币种**：`strtoupper(trim())` 后**严格字符串相等**。
- **容差：0，不存在例外。** 不做 `±0.01`、不做"小于 1 分忽略"。
- **不一致的唯一处置（单选）**：`state = 'amount_mismatch'`，订单 `setState(STATE_PAYMENT_REVIEW)` + `setStatus('payment_review')`，加一条 `sales_order_status_history` 注释（写明两个金额与两个币种），**不开发票、不写 `sales_payment_transaction`、不置 `processing`**，跳 `checkout/onepage/success`（订单已存在，客户可看到订单号），同时 `NotifierInterface::addCritical()` 进后台通知 + 模块日志 error。

**替代方案与否决理由：**

- **`±0.01` 容差 —— 否决。** 两侧金额同源（都来自 `grand_total`），正常路径差值恒为 0；任何容差都是在给"真实少收/多收"开静默通道。
- **拒绝入账 + 取消订单 —— 否决。** 钱已在 PayPal 收到。取消订单会制造"收了钱、没有订单"，比 `payment_review` 严重得多。
- **只记日志、订单置 `processing` 并开发票 —— 否决。** 这等于用错误金额入账，污染所有财务报表，且事后无法自动回滚。
- **抛异常 → 走 `catch` → `cancel` —— 否决。** 这是现状（`ReturnAction.php:126-128`）的行为，会把"钱已收"变成"订单已取消"。

**代价。**
1. 需要人工处理队列。`payment_review` 是 Magento 原生为此设计的状态【源码】`Magento\Sales\Model\Order::STATE_PAYMENT_REVIEW = 'payment_review'`；【实测】`sales_order_status_state` 中 `state = payment_review` 的默认状态正是 `payment_review`（`is_default = 1`），无需自建状态。
2. 客户看到"下单成功"但后台是复核中 —— 需要客服话术，也意味着 D5 必须监控 `payment_review` 堆积量。
3. 严格相等会放大小概率的 PayPal 侧金额格式化差异（例如某些币种 PayPal 只接受整数而 Magento 送了 `.00`）。若 sandbox 实测出现这种合法差异，**处理方式是修 `Start` 送出的 `amount.value` 格式，不是放宽校验**（写入第 7 节待确认项）。

### D5 P0-4 兜底：**只用 cron，本轮不做 webhook**；cron 与用户返回路径共用同一个 capture 入口，靠 D3 的 claim 消歧

**决策：cron，不叠加 webhook。**

**为什么不做 webhook（否决理由）：**
1. webhook 要求 PayPal 应用后台登记回调 URL，且该 URL 必须公网 HTTPS 可达并回 2xx —— 当前实例的公网可达性与反向代理配置**未验证**，属运维未闭环项；
2. webhook 必须在 `area/webapi` 暴露匿名端点（`<resource ref="anonymous"/>`【源码】`vendor/magento/module-checkout/etc/webapi.xml` 有多处用例），并实现 `/v1/notifications/verify-webhook-signature` 验签；这是一条新的、面向公网的信任边界，为一个 P0 缺口引入它，风险收益不划算；
3. webhook 与 cron **不互补而是重复** —— 两者都要调同一套 capture/对账逻辑，webhook 只减少延迟，不减少代码。延迟从「最长 5 分钟」缩到「秒级」不值得一个公网匿名端点。

**扫描口径（cron `mohan_paypalrest_reconcile`，组 `default`，`*/5 * * * *`）：**

```sql
SELECT l.entity_id, l.order_id, l.paypal_order_id, l.paypal_capture_id,
       l.state, l.amount_requested, l.currency_code, l.reconcile_count
  FROM mohan_paypalrest_order AS l
  JOIN sales_order AS o ON o.entity_id = l.order_id
 WHERE l.state IN ('created', 'capturing', 'pending_settlement')
   AND l.created_at >= UTC_TIMESTAMP() - INTERVAL :window_hours HOUR      -- 默认 24
   AND l.created_at <= UTC_TIMESTAMP() - INTERVAL 5 MINUTE                -- 让行用户返回路径
   AND (l.next_attempt_at IS NULL OR l.next_attempt_at <= UTC_TIMESTAMP())
   AND l.reconcile_count < :max_attempts                                  -- 默认 5
   AND (l.state <> 'capturing'
        OR l.updated_at < UTC_TIMESTAMP() - INTERVAL :claim_timeout_minute MINUTE)  -- 默认 10
   AND o.state NOT IN ('canceled', 'closed', 'complete')
 ORDER BY l.entity_id ASC
 LIMIT :batch_size                                                        -- 默认 100
```

- **订单状态口径**：`o.state NOT IN ('canceled','closed','complete')`。`pending_payment` 是主战场；`payment_review` 的订单也要救（`PENDING` 转 `COMPLETED`）。`canceled`/`closed` 由 S6 分支单独处理（见状态机），不进主扫描，避免和人工流程打架。
- **时间窗**：上界 `>= now - 24h`（有界回溯，不无限扫历史）；下界 `<= now - 5min`（给用户正常返回路径留 5 分钟独占期，正常用户几乎不会触发 cron 抢跑）。
- **批次上限**：100 条 / 轮。`ORDER BY l.entity_id ASC` 保证分页稳定；靠 `next_attempt_at` 退避而不是靠 limit 推进，避免"每轮都从头发一遍"。
- **单条动作**：
  1. `state = 'pending_settlement'`：`GET /v2/payments/captures/{paypal_capture_id}` → `COMPLETED` 走入账（D4 校验 + 置 `processing`）；`DECLINED`/`FAILED` → `state='failed'`、订单转 `payment_review` 待人工。
  2. 其余：`GET /v2/checkout/orders/{paypal_order_id}`
     - `status = COMPLETED` → 已有 capture：**不调 capture**，直接补齐落账（复用 D3 的落账方法）；
     - `status = APPROVED` → 走向 D3 第 4 步起的**同一个** `CaptureService::captureOnce()`；
     - `status = CREATED` / `PAYER_ACTION_REQUIRED` → 用户没付款，只更新 `paypal_status`，`state` 不变，按退避重试；到第 6 档（905 min）收口 `state='abandoned'`（阶梯、上限与收口时点见 §10.6，**本节原"超 24h"表述已作废**），**不取消订单**（交给 Magento `sales/orders/delete_pending_after` 的既有机制，避免两套取消逻辑打架）；
     - `status = VOIDED` / `EXPIRED` / 404 → `state='abandoned'`。
- **谁执行 capture**：唯一入口 `Mohan\PaypalRest\Model\CaptureService::captureOnce(string $paypalOrderId): CaptureResult`。ReturnAction 与 cron **都只能调它**，两者都不允许直接 `postJson('/v2/checkout/orders/.../capture')`。
- **与用户返回路径的竞态如何避免双 capture**：靠 D3 第 4 步的条件 UPDATE。两边谁先拿到 `affectedRows = 1` 谁执行；另一方 `affectedRows = 0` 后**只读本地结果**，不调 PayPal。因为条件 UPDATE 是 InnoDB 单行原子操作，且 claim 状态落在 DB（进程崩溃后仍可被 `claim_timeout` 回收），所以"双 capture"只能在一种情况下出现：claim 超时被判死、实际原进程还活着并已完成 capture —— 这一情况由 `PayPal-Request-Id` 幂等头 + `ORDER_ALREADY_CAPTURED` 补齐路径兜住，落到"补齐"而不是"二次扣款"。
- **失败重试**：`reconcile_count + 1`，`next_attempt_at` 按 5 / 15 / 60 / 240 / 1440 分钟退避；`last_error` 存 `issue code + 两个金额`（不存响应体）。达到 `max_attempts` → 停止自动重试，`NotifierInterface::addMajor()` 进后台通知。
- **告警**：① `var/log/mohan_paypalrest.log`（模块既有独立通道，不污染 system.log）记 error/major；② 后台通知 `Magento\Framework\Notification\NotifierInterface`（已核实 `app/etc/di.xml:56` 绑定到 `NotifierPool`），`addCritical` 用于 `orphan_captured` 与 `amount_mismatch`。
- **配置开关**：`mohan_paypalrest/advanced/reconcile_enabled`（默认 1），关掉后 cron 立即 return —— 给运维留一个不动代码的熔断开关。

**代价。**
1. 最坏延迟 5 分钟（cron 粒度）+ 1 个 RTT，可接受；换来零公网端点。
2. 每 5 分钟一批最多 100 次 PayPal GET。按 PayPal 常规 REST 速率限制，低频站点无压力；高订单量站点需调 `batch_size`，写入运维交接说明。
3. 新增一个 DB 列 `next_attempt_at` 与一套退避逻辑 —— 比"只数次数"复杂，但避免了"用户 30 分钟后才付款、而我们已经放弃"。
4. `pending_settlement`（eCheck）需要额外轮询路径，是本轮唯一无法用 sandbox 快速验证的分支（eCheck 只在特定账户/国家可用）。

### D6 capture 失败时的订单处置：**只有"确定未收款"才 cancel；"不可判定"一律保留订单**

**决策。** `catch (\Throwable)` 统一 cancel 的做法**必须拆开**。判定表见 D3 的异常分支表，归纳为一条规则：

> 只有能证明"PayPal 侧未产生任何资金移动"的错误（`ORDER_NOT_APPROVED`、`INSTRUMENT_DECLINED`、`PAYER_ACTION_REQUIRED`、404 token 不存在、create-order 阶段的 4xx）才允许 `orderManagement->cancel()` + `restoreQuote()`。
> 一切"不可判定"（5xx、超时、curl 异常、JSON 解析失败、我们自己的 DB 写失败）**必须保留订单**，`state` 回滚释放 claim，提示"处理中"，交 D5 收敛。

**替代方案与否决理由：**
- **保留现状"任何异常都 cancel" —— 否决。** 超时后 cancel，PayPal 侧却完成了 capture，是"钱收了、单没了"，且用户被 `restoreQuote` 引导去重新下单，极可能二次付款。这是本轮最高危的一条。
- **任何异常都不 cancel —— 否决。** `ORDER_NOT_APPROVED` 是确定未付款，此时不 cancel 会让客户卡在一个永远不会成功的订单上，且库存被占。

**代价。** 用户端在"不可判定"分支看到的是"处理中"而不是"失败"，需要客服兜底；必须把这个分支写进 QA 用例（用 sandbox 断网/改超时模拟）。

### D7 订单状态与 PayPal 状态的**唯一写入者**

**决策。** 只有两个类可以调 `Order::setState()` / `setStatus()` / `InvoiceService::prepareInvoice()` / `PaymentTransaction\Builder`：

- `Mohan\PaypalRest\Model\CaptureService`（成功/复核/待清算的落账）
- `Mohan\PaypalRest\Model\Reconciler`（cron 的收敛动作，内部仍委托 CaptureService）

`Controller/*` 一律不得直接写订单状态、不得直接开发票、不得直接建交易记录。`PaymentMethod::capture()` / `refund()` 保持现有语义不变（它们服务于后台开票与退款，读 `additional_information['paypal_capture_id']`）。

**理由。** P0-4 之后，同一笔订单有两条写入路径（用户返回 + cron）。若两条路径各自写状态，必然出现"cron 已开发票、ReturnAction 又开一张"。单一写入点是唯一可控解。

**代价。** Controller 变薄，需要后端接受"Controller 只做参数解析 + 重定向 + 文案"。

---

## 3. 数据模型

### 3.1 新表 `mohan_paypalrest_order`

`etc/db_schema.xml`（新建）。`resource="sales"` 是本 schema 合法的资源枚举值【源码】`vendor/magento/framework/Setup/Declaration/Schema/etc/schema.xsd:99-105`（枚举仅 `default` / `checkout` / `sales`），与 `sales_order`、`sales_order_payment` 同资源组；本实例未配置分库连接（`env.php` 只有 `default`），故实际落在同一库。

| 列 | 类型 | 空 | 默认 | 说明 |
|---|---|---|---|---|
| `entity_id` | `int unsigned` identity | N | — | 主键 |
| `order_id` | `int unsigned` | N | — | `sales_order.entity_id` |
| `store_id` | `smallint unsigned` | Y | — | 下单 store，便于按店铺限流 |
| `paypal_order_id` | `varchar(64)` | N | — | PayPal Orders v2 `id`；**唯一** |
| `paypal_capture_id` | `varchar(64)` | Y | — | capture 成功后写入 |
| `intent` | `varchar(16)` | N | `CAPTURE` | 本模块只用 CAPTURE，留字段便于将来区分 |
| `state` | `varchar(24)` | N | `created` | link 状态机，见 §4 |
| `paypal_status` | `varchar(32)` | Y | — | 最近一次读到的 PayPal order status |
| `capture_status` | `varchar(32)` | Y | — | 最近一次 capture 状态 |
| `currency_code` | `varchar(3)` | N | — | 创建时送出币种（= order_currency_code） |
| `amount_requested` | `decimal(20,4)` | N | — | 创建时送出金额（= grand_total） |
| `amount_captured` | `decimal(20,4)` | Y | — | PayPal 回报的 capture 金额 |
| `attempt_seq` | `smallint unsigned` | N | 1 | 同一 order 的第几次 PayPal 尝试；仅用于并发去重与审计，不进入发往 PayPal 的订单号 |
| `reconcile_count` | `smallint unsigned` | N | 0 | 已对账次数 |
| `next_attempt_at` | `timestamp` | Y | — | 退避控制；NULL = 立即允许 |
| `last_error` | `varchar(255)` | Y | — | 只存 issue code + 金额摘要 |
| `created_at` | `timestamp` | N | `CURRENT_TIMESTAMP` | UTC |
| `updated_at` | `timestamp` | N | `CURRENT_TIMESTAMP` on update | UTC；同时作为 claim 心跳 |

**约束与索引：**

| 类型 | referenceId | 列 | 作用 |
|---|---|---|---|
| `primary` | `PRIMARY` | `entity_id` | — |
| `unique` | `MOHAN_PAYPALREST_ORDER_PP_ID` | `paypal_order_id` | **P0-1 反查的唯一入口**；也是"同一 PayPal 单只可能有一行"的硬保证 |
| `unique` | `MOHAN_PAYPALREST_ORDER_ID_SEQ` | `order_id`, `attempt_seq` | **D2 并发去重的硬保证**：两个并发 Start 都算出 `attempt_seq=1`，DB 只放一个，另一个走复用路径 |
| `index` | `MOHAN_PAYPALREST_ORDER_STATE_CREATED` | `state`, `created_at` | D5 扫描驱动索引 |

**不建外键。** 理由：带 `ON DELETE CASCADE` 的外键会在订单行消失时连带删除 link 行 —— 而 link 行恰恰是"钱动了、单没了"的**唯一证据**，被 DB 静默销毁即无法审计。`Magento_SalesArchive`（搬行式归档，是订单物理消失的一种来源）在本实例**未安装**【实测】，真正的删除来源是管理员手工或第三方扩展，概率低但非零，故这条证据必须独立存活。一致性由应用层保证（`order_id` 只来自刚创建的订单），孤儿行由保留期清理（本轮不做，见 §6）。**代价**：无 DB 级引用完整性，需在 QA 用例里确认不会写入不存在的 `order_id`。**完整裁定见 §10.3**（含新增终态 `orphan_deleted`）。

**语法细节（易错，已核实）：**
- 唯一约束必须写成 `<constraint xsi:type="unique" referenceId="..."><column name="..."/></constraint>`；核心用例见【源码】`vendor/magento/module-asynchronous-operations/etc/db_schema.xml:27`。
- **`<index>` 元素没有 `unique` 属性**，写了会被 `index.xsd` 拒绝【源码】`vendor/magento/framework/Setup/Declaration/Schema/etc/index.xsd:21-24`。
- 本模块自带 `etc/db_schema_whitelist.json` **不是必需的**：`Diff::canBeRegistered()` 只在 `$destructiveOperations`（如 DropTable）时查白名单【源码】`vendor/magento/framework/Setup/Declaration/Schema/Diff/Diff.php:167-193`；新建表属于 create，不受白名单约束。
- 不需要 `Setup/Patch/Schema`，不需要 `Setup/Patch/Data`（无历史数据）。

### 3.2 与 `sales_order_payment` 的关联

**逻辑关联，不是物理外键：** `mohan_paypalrest_order.order_id` → `sales_order.entity_id` → 1:1 `sales_order_payment.parent_id`。

读侧统一走：
```php
$orderId = $link->getOrderId();
$order   = $this->orderRepository->get($orderId);   // OrderRepositoryInterface，已核实 preference
```

**双写兼容（临时，不是账本）：** capture 成功后仍写 `payment->setAdditionalInformation('paypal_capture_id', $captureId)` 与 `('paypal_order_id', $paypalOrderId)`，供 `PaymentMethod::capture()`（`Model/PaymentMethod.php:73`）与 `refund()`（`:86`）读。写失败只记日志、不阻断主流程 —— 它的失败模式是"后台手工开票会报错"，而新表是"用户付了钱单没了"，两者严重性不同级。

### 3.3 为什么不用 `sales_payment_transaction`

`sales_payment_transaction` 是**已发生资金动作**的账本（capture 成功后才写），不能承载"PayPal order 已创建、等待用户批准"这种前置状态。用它当反查表会出现两难：要么为未发生的动作预写脏行，要么拿不到 token 时无从反查 —— 而 P0-1 恰恰是"token 回来了、我们什么都没写"。

---

## 4. 状态机

### 4.1 Link 状态（`mohan_paypalrest_order.state`）

```
                        ┌──────────── PayPal create-order 成功 ────────────┐
                        ▼                                                  │
                   ┌─────────┐   claim 条件 UPDATE 命中                     │
                   │ created │ ───────────────────► ┌───────────┐          │
                   └─────────┘                      │ capturing │          │
                     │   ▲                          └───────────┘          │
      capture 确定失败 │   │ claim 超时回收 / 5xx 不可判定   │                │
                     ▼   └──────────────────────────────┤                │
                   ┌────────┐                    ┌──────┴───────┐        │
                   │ failed │                    │   D4 校验    │        │
                   └────────┘                    └──────┬───────┘        │
                                                        │                │
             ┌──────────────────────┬───────────────────┼──────────────┐ │
             ▼                      ▼                   ▼              ▼ │
      ┌──────────┐        ┌──────────────────┐  ┌──────────────┐ ┌──────────────┐
      │ captured │        │ amount_mismatch  │  │pending_      │ │orphan_       │
      └──────────┘        └──────────────────┘  │settlement    │ │captured      │
        （终态）              （待人工）           └──────────────┘ └──────────────┘
                                                     │ 清算完成/失败     （待人工）
                                                     ▼
                                              captured / failed

      ┌────────────┐
      │ abandoned  │  ← PayPal EXPIRED/VOIDED/404，或未付款且到第 6 档（905 min）收口，见 §10.6
      └────────────┘
```

允许迁移的**唯一**执行者：`CaptureService`（`created→capturing→*`）与 `Reconciler`（`capturing→captured/failed`、`pending_settlement→*`、`created→abandoned`）。`captured`、`amount_mismatch`、`orphan_captured`、`abandoned`、`failed` 为不可再自动前进的终态。

### 4.2 PayPal → Link → Magento 订单状态映射

| PayPal order status | capture status | Link state | Magento `state` / `status` | 资金动作 |
|---|---|---|---|---|
| `CREATED` / `PAYER_ACTION_REQUIRED` | — | `created` | `pending_payment` / `pending_payment`（不变） | 无 |
| `APPROVED` | — | `created`（等 claim） | `pending_payment`（不变） | 无 |
| `COMPLETED` | `COMPLETED` | `captured` | `processing` / `processing` | 建 `capture` 交易 + 开发票 + 置 paid |
| `COMPLETED` | `COMPLETED` 但金额/币种不符 | `amount_mismatch` | `payment_review` / `payment_review` | **无**（不开发票、不写交易） |
| `COMPLETED` | `PENDING` | `pending_settlement` | `payment_review` / `payment_review` | 无（等清算） |
| `COMPLETED` | `DECLINED` / `FAILED` | `failed` | `payment_review`（人工退款/重收） | 无 |
| `VOIDED` / `EXPIRED` / 404 | — | `abandoned` | `pending_payment`（交给 `sales/orders/delete_pending_after` 既有机制） | 无 |
| `COMPLETED` 且订单 `state ∈ {canceled, closed}` | `COMPLETED` | `orphan_captured` | **不改订单状态** | 无；`addCritical` 告警，人工退款 |
| `COMPLETED` 且订单 `state = complete` | `COMPLETED` | `captured` | 不变 | 无；只补录交易（异常场景，记 warning） |

**S6（孤儿已扣款）为什么是状态而不是处置**：`canceled` 在 Magento 里是终态，`complete` 意味着已发货。把订单从 `canceled` 掰回 `processing` 会与 `stock`、`invoice`、`shipment` 的既有记录冲突。正确动作是**人工退款**，代码只负责把事实摆到台面上（`orphan_captured` + critical 告警）。这是本设计里唯一"不自动修复"的分支，必须在运维交接里写明。

---

## 5. 契约级改动清单

> 本轮只定契约。以下"新增/修改"由后端在下一阶段执行，逐文件一句话职责。

### 5.1 新增

| 文件 | 职责 |
|---|---|
| `etc/db_schema.xml` | 声明 `mohan_paypalrest_order`（§3.1 全部列、2 个唯一约束、1 个索引，无外键） |
| `etc/crontab.xml` | 注册 `mohan_paypalrest_reconcile`，组 `default`，`*/5 * * * *`，`instance="Mohan\PaypalRest\Cron\Reconcile"`，`method="execute"` |
| `Model/PaypalOrderLink.php` | link 表 ORM 模型（`Magento\Framework\Model\AbstractModel`），承载字段 getter/setter 与状态常量 |
| `Model/ResourceModel/PaypalOrderLink.php` | 表访问层：`getByPaypalOrderId()`（唯一索引单行反查）、`claim()`（D3 条件 UPDATE + 行数返回）、`releaseClaim()`、`insertAttempt()`（D2 `INSERT ... ON DUPLICATE KEY`，`AdapterInterface::INSERT_ON_DUPLICATE`【源码】`framework/DB/Adapter/AdapterInterface.php:37`） |
| `Model/ResourceModel/PaypalOrderLink/Collection.php` | 集合类，供 D5 扫描与将来后台列表用 |
| `Model/PaypalOrderManager.php` | D2：create-or-reuse 编排（锁 → 查有效行 → 复用或建单 → 落 link 行 → 返回跳转 URL）；**唯一**持有 `LockManagerInterface` 与 `/v2/checkout/orders` POST 的地方 |
| `Model/CaptureService.php` | **唯一** capture 入口 `captureOnce(string $paypalOrderId): CaptureResult`：claim → 调 PayPal（带 `PayPal-Request-Id`）→ D4 校验 → D7 落账（交易/发票/状态） |
| `Model/Reconciler.php` | D5 扫描 + 逐条决策（委托 CaptureService 或读 PayPal 补齐）+ 退避 + `last_error` + 告警 |
| `Model/AmountValidator.php` | D4 纯函数：scale=4 字符串解析与比较、币种严格相等；无依赖、可单测 |
| `Cron/Reconcile.php` | cron 入口：读配置开关与阈值 → 调 `Reconciler::run()`；不含业务判断 |
| `docs/ARCH-paypal-hardening.md` | 本文档 |

### 5.2 修改

| 文件 | 改动 | 一句话职责 |
|---|---|---|
| `Controller/Express/Start.php` | 改 | 保留会话取单（唯一合法内跳入口）；删除内联的 create-order 与 `setAdditionalInformation` 逻辑，改为 `PaypalOrderManager->getOrCreate()` 后 302；`invoice_id` / `custom_id` 传纯 `incrementId`（见 §11）；**禁止**接受任何 URL 参数指定订单（防越权枚举）；create 阶段失败仍可 cancel（确定未收款） |
| `Controller/Express/ReturnAction.php` | 改 | 改为 token→link 反查（去 session 依赖）；加 D3 幂等短路；capture 委托 `CaptureService`；删掉内联开发票/建交易/邮件；按 D6 拆分异常分支；**删除"任何异常都 cancel"** |
| `Controller/Express/Cancel.php` | 改 | 改为 token→link 反查；只把 link 置 `abandoned`；仅当 link 未曾 `captured` 且订单 `canCancel()` 时取消订单（修"capture 成功后被 Cancel 链接取消"） |
| `Model/Client.php` | 改 | `postJson()` 增加可选 `?string $requestId = null` 参数，非空时在 `setHeaders()` 里追加 `PayPal-Request-Id`；不改其它方法签名与默认行为 |
| `etc/config.xml` | 改 | 在 `mohan_paypalrest/advanced` 下加默认值：`reconcile_enabled=1`、`reconcile_batch_size=100`、`reconcile_window_hours=24`、`reconcile_max_attempts=5`、`reuse_ttl_minutes=180`、`capture_claim_timeout_minutes=10` |
| `etc/adminhtml/system.xml` | 改 | 在既有 `advanced` 组加上述 6 个字段（字段 `id` 与 `config.xml` 的 key 同名即可，Magento 自动派生 `mohan_paypalrest/advanced/{id}`，现有 `debug_enabled` 已用此机制，无需 `<config_path>`） |
| `etc/module.xml` | 改 | `<sequence>` 增加 `<module name="Magento_Cron"/>`（新增了 `crontab.xml`，必须让 `Magento_Cron` 先加载） |
| `composer.json` | 改 | `require` 增加 `"magento/module-cron": "^100.4"`，与本实例已装版本对齐（**待核实具体约束值**，见 §7-6） |

### 5.3 明确**不**改

| 文件 | 理由 |
|---|---|
| `etc/di.xml` | **不加任何 `<preference>`**。本轮新增的全是本模块自有具体类，不存在"接口 → 实现"的替换需求；唯一要注入的接口 `Magento\Framework\Lock\LockManagerInterface` 已由 `app/etc/di.xml:38` 全局绑定到 `Magento\Framework\Lock\Proxy`，`NotifierInterface` 已由 `app/etc/di.xml:56` 绑定到 `NotifierPool`，直接构造注入即可。仅当新增类也需要独立日志通道时，追加 `<type>` 参数注入 `Mohan\PaypalRest\Model\Logger\PaypalRest`（沿用 `Start` 的既有写法）。 |
| `etc/payment.xml`、`etc/frontend/routes.xml` | 支付方式声明与路由均不变；本模块不新增任何前端路由 |
| `etc/module.xml` 的 `setup_version` | 2.4 起该属性已废弃，核心 `module.xml` 均无此属性【源码】各 `vendor/magento/module-*/etc/module.xml`；数据版本由 schema 自动管理 |
| `Model/PaymentMethod.php` | `capture()`/`refund()` 服务于后台开票与退款，语义不变；依赖 `additional_information['paypal_capture_id']`，由 D1 双写保证 |
| `Model/TransactionService.php` | 服务于后台"按交易号查状态"（三端点轮询），与 D5 的"按 PayPal order 查状态"语义不同，本轮不动 |
| `view/frontend/**` | 无 UI 变更需求 |

### 5.4 落地顺序（依赖关系，避免返工）

1. `etc/db_schema.xml` + link Model/ResourceModel/Collection → 运维 `setup:upgrade` → 表就位；
2. `Model/AmountValidator`（无依赖，先单测通过）；
3. `Model/PaypalOrderLink` 状态常量 + ResourceModel 的 `claim/insertAttempt`（并发用例先过）；
4. `Model/CaptureService`（依赖 2、3）；
5. `Model/PaypalOrderManager`（依赖 3、`Client` 改动）；
6. `Model/Client` 加 `PayPal-Request-Id`（被 4、5 依赖，可提前）；
7. 三个 Controller 改为调用 4、5；
8. `Model/Reconciler` + `Cron/Reconcile` + `etc/crontab.xml` + `etc/module.xml` + 配置项（最后做，因为它是唯一能"看到全局"的部件，前面不稳它就没意义）。

---

## 6. 明确不做什么（本轮范围外，写清是为了防止后端"顺手实现"）

| 不做 | 理由 | 归属 |
|---|---|---|
| **Webhook（`/v1/notifications/verify-webhook-signature` + 匿名 webapi 端点）** | 需公网可达端点 + 新增匿名信任边界；与 cron 功能重复（D5） | P1，需先解决公网可达性与验签 |
| **`intent=AUTHORIZE` / 多次 capture / `final_capture=false`** | 单次全额 capture 已满足当前业务；多 capture 会把 D4 的金额校验和 D5 的扫描矩阵复杂度翻倍 | P1，需产品确认是否有分批发货 |
| **后台手工补单/对账界面（admin grid + controller）** | 需新增 `etc/adminhtml/routes.xml`、ACL、UI component，工作量 ≥ 本轮全部 P0 | P1；P0 阶段运维用 `payment_review` 队列 + 人工开票代替 |
| **修改 `sales/orders/delete_pending_after`** | 这是**全局**配置（默认 480 分钟），改动会影响所有支付方式，属产品/运维决策，不是本模块能单方面定的 | 运维/产品；本模块只保证"窗口显著小于 8h 并在被自动取消前收敛" |
| **自动取消 `abandoned` 订单** | 与 Magento 内置 `CleanExpiredOrders` 双写会造成状态竞争；且取消的时机属业务规则 | 交给内置机制 |
| **自动退款 `orphan_captured`** | 退款金额/是否退款属业务判断，自动化风险高于人工 | 人工 |
| **清理 link 表历史行（保留期策略）** | P0 阶段数据量小；且清理脚本写错会销毁审计 | P1；先按"永久保留"，量起来后由运维定保留期 |
| **`Model/PaymentMethod.php` 的 `canRefundPartialPerInvoice` / credit memo 增强** | 与 P0 无关 | 现状已可部分退款 |
| **Vault / 卡直接支付 / PayPal Credit 等 funding source 定制** | 与本模块 server-side redirect 模型不兼容 | 不做 |
| **多币种换算** | 送出的就是 `order_currency_code`，PayPal 侧不做换算；引入换算会破坏 D4 | 不做 |
| **前端改动（`view/frontend/**`）** | 无需求；`afterPlaceOrder` 的 `window.location.replace` 本身无缺陷 | 不做 |
| **改 `vendor/magento/*`、`pub/static`、`generated`、`var`、其它第三方模块** | 硬边界 | 禁止 |

---

## 7. 待后端 / 运维确认项

> 每条给验证方法。**未闭环前不得进入实现**（尤其 7-1、7-2；7-3 已于 2026-12-09 sandbox 实测闭环，结论见 §11）。

| # | 待确认 | 影响 | 验证方法 |
|---|---|---|---|
| 7-1 | Orders v2 的 `POST /v2/checkout/orders/{id}/capture` 是否受 `PayPal-Request-Id` 幂等保护【外部】PayPal《API idempotency》明确"Not all APIs support this header"，需确认 capture-order 在支持清单内 | D3 的唯一兜底防线 | sandbox：同一 `paypal_order_id` 用**相同** `PayPal-Request-Id` 连发两次 capture，期望第二次返回 201/200 且**不产生第二笔 capture**；若第二次报错，则退化方案是"仅靠本地 claim + `ORDER_ALREADY_CAPTURED` 补齐"，需回来改 D3 措辞 |
| 7-2 | 422 响应体结构是否为 `{"name":"UNPROCESSABLE_ENTITY","details":[{"issue":"ORDER_ALREADY_CAPTURED"}]}`【外部】PayPal Help《Understanding Error: Unprocessable entity》 | D3 异常分支表的匹配条件 | sandbox：对已 capture 的单再发一次 capture（**不带** `PayPal-Request-Id`），抓取完整响应体 |
| 7-3 | ~~同一 Magento 订单第二次创建 PayPal order 时，`invoice_id` 重复是否真的被拒~~ **已闭环（2026-12-09 sandbox）** | 同 `invoice_id=DEV-000000004` 连建两张 order 均 201，GET 两单 invoice/custom/reference 全相同 → 不拒绝重复，无需 `-attemptSeq` | sandbox 实测：order `9TK8716473696103A`、`2WP64390X0463493D`，仅 CREATED，未 capture（见 §11） |
| 7-4 | `Magento\Framework\Lock\Proxy` 在本实例的锁后端是否为 `Database` 或 `Cache`，`lock($name, 5)` 是否可用（Redis/DB 均可用，但需确认后端未配成 `FileLock` 之类的低可用实现） | D2 的锁 | 读 `app/etc/env.php` 的 `lock` 段 + 在 `bin/magento` 上下文跑一次 `lockManager->lock('probe', 1)`（由运维执行） |
| 7-5 | cron 是否真的在跑：`bin/magento cron:install` 或系统 crontab 是否有 `cron:run` | **D5 全部失效**（P0-4 等于没修） | 运维执行 `crontab -l -u www` 与 `SELECT * FROM cron_schedule WHERE job_code='mohan_paypalrest_reconcile'` |
| 7-6 | `magento/module-cron` 在 2.4.9 的实际版本号（用于 `composer.json` 约束） | 5.2 的 composer 改动 | 读本实例 `composer.lock` 中 `magento/module-cron` 的 `version` |
| 7-7 | MySQL 8.4.10 上 `INSERT ... ON DUPLICATE KEY UPDATE` 的 `affected_rows` 语义（1=插入，2=更新，0=无变化） | D2 的 `insertAttempt()` 靠行数判胜负 | `SELECT ROW_COUNT()` 三态实测（可在业务库临时表外验证，**不得**在业务表试写） |
| 7-8 | PayPal 对**零小数币种（JPY 等）** 是否接受 `"10.00"` 形式的 `amount.value`；若不接受，`Start` 送值格式需按币种精度调整 | D4 严格相等会因此误判为 `amount_mismatch` | sandbox 建一张 JPY 单，观察 create-order 是否 422；**若确实是格式问题，修 `Start` 送值，不放宽 D4** |
| 7-9 | `capture.status = PENDING`（eCheck）在该 PayPal 商户账户下是否可能出现 | D5 是否需要 `pending_settlement` 分支 | 取决于商户账户国家/资金源；若确认不可能出现，可砍掉该分支（属收缩，不算违约） |
| 7-10 | `var/log/mohan_paypalrest.log` 的属主与可写性（`www`） | 告警通道 | 运维 `ls -l var/log/mohan_paypalrest.log` |
| 7-11 | `sales_order_status_state` 中 `payment_review` 是否已种子 | D4 的落状态动作 | 【已实测】本实例已存在：`payment_review / payment_review / is_default=1` ✓ 无需再确认 |
| 7-12 | `sales_order_payment.additional_information` 的实际列类型 | D1 的否决理由 | 【已实测】`text / Null=YES` ✓ 无需再确认 |

---

## 8. 风险登记（实现阶段需盯）

| 风险 | 触发条件 | 缓解 |
|---|---|---|
| 双 capture | claim 超时误判 + 原进程仍存活 | `PayPal-Request-Id` 幂等（7-1 未闭环前此防线不成立）；**若 7-1 实测不支持，D3 必须改为"claim 超时提高到 ≥ PayPal capture 超时(30s) 的 20 倍"，即 ≥10 分钟"** —— 当前默认值 10 分钟即按此设定 |
| link 表成为单点 | 表写失败 → 无法反查 → 丢单 | 建表与写行放在 capture 之前（create-order 成功即落行）；写失败则整个 Start 失败并回滚到购物车（宁可不让用户去 PayPal，也不要让他付了钱我们查不到） |
| `payment_review` 堆积无人处理 | D4 严格相等 + 币种差异 | 7-8 先验证；`addCritical` 通知；运维交接写明"每日巡检 `payment_review`" |
| cron 未启用 | `cron:run` 未配 | 7-5 列为 P0 阻塞项，运维未确认前 P0-4 视为未修复 |
| 并发 Start 双建单 | 锁后端不可用 | 唯一约束 `(order_id, attempt_seq)` 兜底：第二个插入失败 → 改走复用读路径 |

---

## 9. 与团队其它角色的交接

- **后端（magento24-dev-expert-backend）**：按 §5 清单实现；§5.4 顺序不得调整；§7 中 7-1/7-2/7-7 需先拿到 sandbox 实测结论再定 D3 分支的最终代码（7-3 已闭环，见 §11）；**不得**在 `Controller` 里直接写订单状态（D7）；**不得**恢复"任何异常都 cancel"（D6）。
- **QA（magento24-dev-expert-qa）**：至少覆盖 6 个用例 —— ① 会话丢失后从 PayPal 返回仍能成功入账（P0-1）；② 返回页刷新 5 次仍只有 1 笔 capture、1 张发票（P0-2）；③ 并发两个返回请求只产生 1 笔 capture（D3 claim）；④ 构造金额不符的 capture 只落 `payment_review` 且不开发票（P0-3）；⑤ 模拟"PayPal COMPLETED、Magento 仍 pending_payment"由 cron 收敛（P0-4）；⑥ 8 小时窗口前后订单被 `CleanExpiredOrders` 取消时落 `orphan_captured` 并 critical 告警（S6）。
- **运维（magento24-dev-expert-devops）**：`setup:upgrade` 建表；确认 7-5（cron 真的在跑）、7-10（日志可写）；不要动 `sales/orders/delete_pending_after` 全局值（除非产品另行决策）。

---

## 10. Amendment 1 — D4 精度口径与 D5 扫描谓词的裁定

| 项 | 值 |
|---|---|
| 追加时间 | 2026-12-09 |
| 签发人 | 陆承构（契约唯一签发人） |
| 效力 | **本节优先级高于 §2 / §3 / §4 / §5 中被修订的原文**；冲突处一律以本节为准 |
| 触发 | team-lead 指出三处内部不自洽：(C1) D4 的零容差与 `Start` 的 2 位小数输出矛盾；(C2) D5 的扫描谓词排除了 `canceled`，使 S6 永不可达；(C4) 退避阶梯 1760 min 超出 24 h 扫描窗口，`max_attempts=5` 不可达。C3（订单行物理消失）由 C2 的 `LEFT JOIN` 改造引出 |
| 复核结论 | 三处**均成立**。C1 会把 3–4 位小数的正常订单误判为 `amount_mismatch`；C2 使全设计风险最高、唯一不自动修复的分支成为唯一观测不到的分支；C4 不只是"上限不可达"，阶梯尾部还全部落在 480 min 自动取消之后，settle 能力白丢且稳定产出 orphan 工单（详见 10.6.1）。C3 需新增终态 |

### 10.1 C1 — 金额校验重新分层为三段，只有中段是零容差（修订 D4）

#### 10.1.1 冲突事实（复核成立）

- `Start.php:58` 取 `(float)$order->getGrandTotal()`，`:65` 用 `number_format($grandTotal, 2, '.', '')` 送出 → **恒定 2 位小数**。
- 开启 line items 时 `Start.php:74` 改走 `formatCents(toCents($grandTotal))`，`formatCents()` 是 `sprintf('%d.%02d', ...)`（`:305-308`）→ **仍是 2 位小数**。
- D4 原文要求 `capture.amount.value` 与 `order.grand_total` 在 scale=4 上**精确相等、容差 0**。
- `sales_order.grand_total` 是 `decimal(20,4)`。

**推论（缺陷）**：任何 `grand_total` 在 3–4 位小数上非零的订单（例：`10.0050`），送出值被四舍五入成 `10.01`，PayPal 回报 `10.01`，与 `grand_total` 在 scale=4 上不等（`100050 ≠ 100100`）→ 判 `amount_mismatch` → 正常订单被推进 `payment_review`。**这等于把"我们的格式化误差"记成"PayPal 收错钱"。**

#### 10.1.2 决策：三段式，比较对象按"时刻"分层

原文让 `grand_total` 与 `capture.amount.value` 直接对话，是错的 —— 二者之间隔了一次我们自己的格式化，属于**不同时刻的事实**。修订为：

| 段 | 比较双方 | 发生时刻 | 容差 | 不一致处置 |
|---|---|---|---|---|
| **第 1 段**（发送边界） | `order.grand_total` ↔ `Link.amount_requested` | `Start`，**用户离开站点之前** | 允许规整；守卫为 `abs(delta) < 1 个币种最小单位` | **拒绝发起 PayPal**，回购物车 + error 日志（大声失败） |
| **第 2 段**（capture 时刻） | `Link.amount_requested` ↔ `capture.amount.value` | `ReturnAction` / cron | **0** | `amount_mismatch`（`cause=capture_vs_requested`）→ `payment_review` |
| **第 3 段**（capture 时刻，只读审计） | `order.grand_total` ↔ `Link.amount_requested` | `ReturnAction` / cron | **0** | `amount_mismatch`（`cause=requested_vs_order_total`）→ `payment_review` |

**三者谁对谁比，写死如下：**

1. **`Link.amount_requested` 是唯一权威的"应付金额"**。它在 `Start` 时由 `grand_total` 规整一次后**持久化**，此后不再随订单变化。
2. **第 2 段是唯一的"零容差"判定**，也是 D4"容差 0"真正适用的地方：`amount_requested` 与 `capture.amount.value` 都是我们与 PayPal 之间真实流转过的金额，二者必须逐 1e-4 相等，不存在任何例外。
3. **`order.grand_total` 不再参与第 2 段**。它与 `amount_requested` 的关系在第 1 段一次性建立；第 3 段只是把它保留为**审计**：若建单后订单被改金额（后台改单、部分退款、重新计价），`requested` 与当前 `grand_total` 会分叉 —— 这是**订单被改动**，不是 PayPal 收错钱，必须与第 2 段区分 `cause`，处置落点相同（都是 `payment_review` + 不开发票），但运维 runbook 不同（一个查 PayPal、一个查改单记录）。
4. `cause` 的具体取值由 `AmountValidator::validateCapture()` 返回（见 10.1.4），**一个状态 `amount_mismatch` 承载两个 cause**，不因此新增终态 —— 两个 cause 的"可执行动作"相同（人工核对后手动开票或退款），不需要拆分状态。

#### 10.1.3 币种规整规则

- **精度来源**：`Magento\Framework\Locale\Format::getPriceFormat($localeCode, $currencyCode)` 返回数组的 `precision` 键【源码】`vendor/magento/framework/Locale/Format.php:127` / 返回值 `:173-182`（`'precision' => $totalPrecision`）。该实现用 `\NumberFormatter($locale . '@currency=' . $code, NumberFormatter::CURRENCY)` 解析 ICU 模式，精度由**币种**决定（`@currency=` 关键字），locale 只影响符号与分组 —— 这正是前台价格显示用的同一套来源，因此我们与客户看到的精度天然一致。
- **不建静态币种精度表**。手工枚举 ISO 小数位是重复外部字典，且必然与 ICU 漂移。
- **规整动作**：按 `precision` 对 `grand_total` 做 `round(…, precision)`，产出 `amount_requested`（例：USD `"10.01"`、JPY `"1000"`、KWD `"1.234"`）。零小数币种天然得到整数串，三位小数币种得到 3 位串 —— `Start` 不再硬编码 2 位。
- **是否需要"规整改变了金额就拒绝发起 PayPal"—— 需要，但门槛不是"任何改变"，而是"≥ 1 个币种最小单位"。**
  - `round()` 的数学上界是**半个最小单位**，所以正常规整必然落在守卫内，不会误伤任何正常订单；
  - 一旦 `abs(delta) ≥ 1 个最小单位`，只可能是两种原因：`grand_total` 数据被污染，或精度判定有 bug。两者都不该带着钱去 PayPal 试；
  - 因此在 `Start` 阶段**大声失败**（抛 `LocalizedException`，回购物车 + `error` 日志含 `grand_total`、`precision`、`delta`），而**不是**放到事后判 `payment_review` —— 此刻客户还没离开站点，拒绝的成本最低；一旦去了 PayPal，钱可能已经动了，我们只能事后收拾。
- **第 1 段允许的规整差额必须落库**：`Link` 行记录 `amount_requested`（规整后）与 `rounding_delta`（规整差额，1e-4 整数），使"我们少收/多收了几毫"这件事可审计，而不是被悄悄吞掉。

#### 10.1.4 `AmountValidator` 方法签名（后端照此实现）

```php
namespace Mohan\PaypalRest\Model;

final class AmountValidator
{
    /** 内部统一比较刻度：1e-4。所有币种精度（0..3）都能无损落在此刻度上。 */
    public const SCALE = 4;

    /**
     * 币种最小单位位数（0..3）。实现内按 currencyCode 做实例缓存。
     * 实现来源：Magento\Framework\Locale\Format::getPriceFormat($locale, $currencyCode)['precision']
     * 注入具体类 Magento\Framework\Locale\Format（不要注入 FormatInterface：
     *   接口方法 getPriceFormat() 无参，实现有 2 个可选参数，按接口类型调用会依赖实现细节）。
     */
    public function currencyPrecision(string $currencyCode): int;

    /**
     * 第 1 段：把订单金额规整为该币种的合法金额。
     *
     * @return array{value:string, scaled:int, delta_scaled:int}
     *   value        —— 规整后、小数位恰等于币种精度的字符串（USD "10.01" / JPY "1000" / KWD "1.234"）
     *   scaled       —— 规整后金额的 1e-4 整数
     *   delta_scaled —— (规整后 − 规整前) 的 1e-4 整数，供审计落库
     * @throws \Magento\Framework\Exception\LocalizedException
     *         条件：输入非合法十进制；或 abs(delta_scaled) >= 10^(4 - precision)（即 ≥ 1 个最小单位）
     */
    public function normalize(string $orderAmount, string $currencyCode): array;

    /**
     * 十进制字符串 → 1e-4 整数。
     * 拒绝：负号、科学计数法、> 4 位小数、空串、非数字。非法返回 null（调用方按 invalid_format 处理）。
     */
    public function toScaledInt(string $decimal): ?int;

    /** 币种严格相等：strtoupper(trim(a)) === strtoupper(trim(b))。 */
    public function isSameCurrency(string $a, string $b): bool;

    /**
     * 第 2 + 第 3 段校验。纯函数：无 IO、无 ObjectManager、可单测。
     *
     * @return array{ok:bool, cause:?string, diff_scaled:?int}
     *   cause ∈ {null, 'invalid_format', 'currency_mismatch',
     *            'capture_vs_requested', 'requested_vs_order_total'}
     *   判定顺序固定：invalid_format → currency_mismatch → capture_vs_requested → requested_vs_order_total
     */
    public function validateCapture(
        string $requestedValue,
        string $requestedCurrency,
        string $captureValue,
        string $captureCurrency,
        string $orderGrandTotal
    ): array;
}
```

**`normalize()` 的守卫公式写死**：`reject if abs($deltaScaled) >= 10 ** (self::SCALE - $precision)`。例：USD（precision 2）→ 阈值 100；JPY（0）→ 10000；KWD（3）→ 10。`round()` 永不触及阈值。

#### 10.1.5 对 `Start` 的连带修订

- `Start.php:57-58` 的 `(float)$order->getGrandTotal()` **删除**。浮点入参不进金额链路。
- `Start.php:65` 的 `number_format($grandTotal, 2, '.', '')` **删除**，改用 `AmountValidator::normalize()` 的 `value`。
- `Start.php:300-319` 的 `toCents()` / `formatCents()` / `money()` **不能继续用**：三者都以 ×100 / `%02d` 假设 2 位小数，在 JPY/KWD 上会静默产生错误分项。
- `Start::buildLineItems()`（`:152-218`）内的 `$sumCents !== $grandTotalCents` 等值判据必须改用 scale=4：否则三位小数币种下 line-items 的等式永远不成立，`buildLineItems()` 恒返回 `null`，`transfer_line_items` 开关**静默失效**（表面没报错，实际从未生效）。这是本轮一并修掉的隐性缺陷。
- `PaypalOrderManager` 必须**只算一次** `amount_requested`，并把同一个字符串同时写入 ① PayPal payload 的 `amount.value`、② `Link.amount_requested`。二者若有任何一条路径各自格式化，第 2 段的零容差就失去意义。

#### 10.1.6 代价

1. `AmountValidator` 注入 `Magento\Framework\Locale\Format`（非 `@api` 具体类），升级到 2.5/3.x 时需复核该方法签名 —— 列入版本矩阵关注项。
2. `Start` 改为"精度驱动"后，`grand_total` 存在 ≥1 个最小单位偏差的订单会在结账页被拒绝付款。这类订单本就是坏数据，但需要一条对后台可见的 error 日志与客服话术，否则会变成"某些订单莫名不能用 PayPal"。
3. 第 3 段审计会新增一类 `payment_review`（原因：建单后订单金额被改）。它不增加代码复杂度，但增加了运维要区分的原因。**这是刻意保留的**：不区分就会把"后台改单"误诊成"PayPal 收错钱"。
4. JPY/KWD 的实发金额字符串形态变了（`1000.00` → `1000`），需 sandbox 实测（见 10.5）。

### 10.2 C2 — 扫描谓词里不再出现订单状态，使 S6 可达（修订 D5）

#### 10.2.1 冲突事实（复核成立）

D5 原文谓词含 `o.state NOT IN ('canceled','closed','complete')`，而 §4.2 的 S6 定义正是"PayPal `COMPLETED` 且订单 `state ∈ {canceled, closed}`"。二者直接互斥 → **cron 永远取不到 S6**。

这不只是一处笔误，它暴露了原设计的一个概念错误：**把"是否该去看"和"看到了该做什么"混在同一个 WHERE 里**。订单状态不是"要不要查"的依据 —— 恰恰相反，**订单越是不正常，越需要去查 PayPal**。

#### 10.2.2 决策

> **扫描谓词只筛选 link 行自身的机器状态（state / 时间 / 退避 / 次数）。订单侧一律 `LEFT JOIN` 取信息，不参与过滤。订单状态只在拿到 PayPal 事实之后，用 `CASE` 决定动作。**

这条同时解决三件事：S6 可达、物理删除可观测（C3）、`payment_review` 与 `canceled` 不再需要各自开扫描分支。

#### 10.2.3 可直接翻成 SQL 的完整谓词

```sql
SELECT
    l.entity_id,
    l.order_id,
    l.paypal_order_id,
    l.paypal_capture_id,
    l.state,
    l.currency_code,
    l.amount_requested,
    l.amount_captured,
    l.attempt_seq,
    l.reconcile_count,
    o.entity_id            AS live_order_id,   -- NULL ⇒ 订单行已物理消失（C3）
    o.state                AS order_state,
    o.status               AS order_status,
    o.grand_total          AS order_grand_total,
    o.order_currency_code  AS order_currency
FROM mohan_paypalrest_order AS l
LEFT JOIN sales_order AS o ON o.entity_id = l.order_id
WHERE l.state IN ('created', 'capturing', 'pending_settlement')
  AND (l.next_attempt_at IS NULL OR l.next_attempt_at <= UTC_TIMESTAMP())
  AND l.reconcile_count < :max_attempts                      -- 默认 5
  AND (
        -- 分支 1：用户从未回来 / 回来了但没走成。锚 created_at，24h 有界回溯
        ( l.state = 'created'
              AND l.created_at >= UTC_TIMESTAMP() - INTERVAL :window_hours HOUR )
        -- 分支 2：某进程抢到 claim 后死掉。锚 claimed_at（独立心跳列，见 10.2.5）
     OR ( l.state = 'capturing'
              AND l.claimed_at <= UTC_TIMESTAMP() - INTERVAL :claim_timeout_minute MINUTE )
        -- 分支 3：eCheck 等资金待清算，可能跨天。锚 created_at，30d
     OR ( l.state = 'pending_settlement'
              AND l.created_at >= UTC_TIMESTAMP() - INTERVAL :settlement_window_days DAY )
      )
ORDER BY l.entity_id ASC
LIMIT :batch_size                                            -- 默认 100
```

**逐项对照 team-lead 的四问：**

| 问 | 裁定 |
|---|---|
| 状态集合（含 `closed`？） | **过滤条件里不出现任何订单状态**，`closed` 与 `canceled` 一样由 `LEFT JOIN` 带出后判定。`closed` 必含（它是"已完成/已关账"，S6 同样适用） |
| 时间窗锚点 | **三态三锚**：`created` → `created_at`；`capturing` → `claimed_at`；`pending_settlement` → `created_at`。**不用 `updated_at`**（原因见 10.2.5）。原 D5 的"下界 `created_at <= now - 5min`"改为**数据化**：插入时 `next_attempt_at = created_at + 5min`，把"给用户返回路径留 5 分钟"交给行数据表达，谓词不必再写死 |
| 单批上限 | `LIMIT 100`（`mohan_paypalrest/advanced/reconcile_batch_size`）。`ORDER BY l.entity_id ASC` 稳定分页；**不会饥饿**，因为失败行会写 `next_attempt_at` 退避、成功行会换 state，两者都自动离开本批 |
| 与 `sales_clean_orders` 的竞争 | 见 10.2.6 + 10.2.7。**先订正一个前提**：它不删行 |

**索引用法**：沿用 §3.1 的 `MOHAN_PAYPALREST_ORDER_STATE_CREATED (state, created_at)`。分支 1、3 走该索引全用；分支 2 以 `state` 前缀定位后过滤 `claimed_at`。**不为此新增 `(state, claimed_at)` 索引**：`capturing` 是本表最稀有的状态（只在毫秒级 capture 窗口内存在），为它单开索引是过度设计。

#### 10.2.4 拿到 PayPal 事实之后的分动作（这一步替代原来的 WHERE 过滤）

| `o.entity_id` | PayPal 事实 | Link 终态 | 订单处置 |
|---|---|---|---|
| 非 NULL，`state ∉ {canceled, closed, complete}` | `COMPLETED`（已有 capture） | `captured` | 补齐入账 → `processing`（幂等，见 D3） |
| 非 NULL，同上 | `APPROVED` | 走 D3 的 claim + capture | — |
| 非 NULL，同上 | `CREATED` / `PAYER_ACTION_REQUIRED` | 不变（退避重试）→ 第 6 档（905 min）收口 `abandoned`（见 10.6.3） | **不取消订单**（交给 Magento 内置 480 分钟机制） |
| 非 NULL，`state ∈ {canceled, closed}` | `COMPLETED` | **`orphan_captured`**（S6） | 不改订单状态；`addCritical`；人工 credit memo |
| **NULL**（订单行消失） | `COMPLETED` | **`orphan_deleted`**（C3） | 无单可改；`addCritical`；人工在 PayPal 后台退款 |
| **NULL** | 非 `COMPLETED` | `abandoned` | 无事可做 |
| 非 NULL，`state = complete` | `COMPLETED` | `captured` | 只补录交易，不改状态，记 warning |

#### 10.2.5 新增列 `claimed_at` —— `updated_at` 不能当 claim 心跳

`updated_at` 带 `on update CURRENT_TIMESTAMP`，而 reconciler 每次尝试都会 `reconcile_count + 1`（触发 `updated_at` 跳变）。若用 `updated_at` 判定"claim 是否已死"，那么 reconciler 自己的记账动作会**不断刷新心跳**，使真正卡死的 `capturing` 行永远判不成 stale —— S6 之外再产生一个沉默的活锁。

因此 `capturing` 的存活时间必须有**专用列** `claimed_at`（`timestamp NULL`，只在抢 claim 成功时写一次，任何记账动作都不触碰它）。这是本轮唯一的数据模型增量。

#### 10.2.6 订正前提：`sales_clean_orders` 只取消，不删除

原提问（以及 §1.3 的表述）假设该 cron 会**物理删除**订单。**该假设不成立**，已逐行复核：

- `Magento\Sales\Model\CronJob\CleanExpiredOrders::execute()` 全文只有一处写操作 —— `$this->orderManagement->cancel((int) $entityId);`【源码】`vendor/magento/module-sales/Model/CronJob/CleanExpiredOrders.php:69`；**无任何 `delete`**（同文件无 `delete`/`DELETE` 字样）。
- `Magento_SalesArchive`（真正的搬行式删除来源）在本实例**未安装**：`vendor/magento/module-sales-archive` 不存在、`app/etc/config.php` 无 `Magento_SalesArchive`【实测】。
- 因此本实例的订单物理消失途径只剩"管理员手工/第三方扩展"。**概率低但不是零，故仍需 C3 的 `orphan_deleted` 兜住**。

#### 10.2.7 与取消动作的竞争：靠"全量开票即不可取消"这条核心不变量

剩余的真实竞争不是删除，而是：`CleanExpiredOrders` 先 `SELECT` 出候选 id、再逐单 `cancel()`，我们可能在它两步之间完成落账。缓解来自 Magento 自身的语义，不需要我们造锁：

> `Magento\Sales\Model\Order::canCancel()` 在**全部订单项都已开票**时直接返回 `false`【源码】`vendor/magento/module-sales/Model/Order.php:645-655`（`$allInvoiced` 为真 → `return false`）。

因此落账路径必须满足两条**硬约束**，否则互斥失效：

1. **开发票与改状态必须在同一个 DB 事务内提交**（`Magento\Framework\DB\Transaction` 一次 `save()`）。现状 `ReturnAction.php:102-112` 是"先 `dbTransactionFactory` 提交发票、再 `orderRepository->save()`"**两次提交** —— 中间那个窗口里 `canCancel()` 仍为真，cron 的 `cancel()` 可以插进来，产出"已开票 + 已取消"这一非法组合。**这是本轮必须修掉的，不只是风格问题。**
2. **事务开头取 `sales_order` 行锁并复读状态**：`SELECT state, status FROM sales_order WHERE entity_id = ? FOR UPDATE`（走 `ResourceConnection`）。若复读到 `canceled`/`closed` → 回滚，转 `orphan_captured`。
 
> 定性结论：**开发票本身就是对取消的互斥保护**，前提是"开票 + 改状态"原子。两个方向都不产生坏态 —— 我们先提交则对方 `cancel()` 变成 no-op；对方先提交则我们复读到 `canceled` 转 `orphan_captured`。

#### 10.2.8 代价

1. 谓词不再按订单状态剪枝，被扫的 link 行数变多（包含 `canceled`/`closed` 订单的行）。量级可控：只有"进入过 PayPal 且未终结"的行会留在三个活跃 state 里，已终结的行（`captured`/`failed`/`abandoned`/`orphan_*`）不进扫描。
2. 多一个 `claimed_at` 列与一次 `FOR UPDATE`；后者在 `sales_clean_orders` 与落账并发时会短暂阻塞（毫秒级）。
3. 由于 30 天 `pending_settlement` 分支，扫描的最老数据边界从 24 小时拉到 30 天，需在运维交接中说明索引体积增长。
4. 10.2.7 的第 1 条会改掉现有"两次提交"的写法，属于对 `ReturnAction` 的结构性修改 —— 后端不得沿用原代码的事务边界。

### 10.3 C3 — 订单行物理消失：新增终态 `orphan_deleted`

**裁定：新增 `orphan_deleted`（终态，只告警，不自动修复）。不复用 `orphan_captured`。**

严格触发条件（三条全真才落入，避免变成垃圾桶态）：
1. `LEFT JOIN sales_order` 得 `o.entity_id IS NULL`（订单行不存在）；
2. `GET /v2/checkout/orders/{paypal_order_id}` 返回存在 capture 且 `status = COMPLETED`（**钱确实动了**）；
3. `Link.state ∈ {created, capturing, pending_settlement}`。

只满足 1 而 PayPal 无 capture → `abandoned`（无事可做，不值得留终态）。

**为什么不能复用 `orphan_captured`（三条，都是可执行动作的差异）：**

1. `orphan_captured` 的 runbook 是"打开订单 → 开 credit memo"。订单行不存在时该动作**物理上不可执行**，运维会卡在第一步。
2. `orphan_captured` 预设订单存在且 `state ∈ {canceled, closed}` —— 我们有订单号、有客户、有地址，可以主动联系客户退款。订单行消失则这些信息全部丢失，只能带着 `paypal_capture_id` 去 PayPal 后台退款，是**完全不同的操作界面**。
3. 审计要求：订单行消失意味着 `sales_order_*` 整组关系一起没了，我们必须**单独记账**"这笔钱对应过一张已被删除的订单"，否则财务对账会出现无法解释的入账。

**这条裁定同时修正 §3.1 的"不建外键"理由。** 原文引用 `Magento_SalesArchive` 的搬行行为，该模块在本实例**未安装**（10.2.6 实测），引用不成立。**正确的理由是更强的那个**：

> 若给 `mohan_paypalrest_order.order_id` 加 `ON DELETE CASCADE` 外键，订单行被删除时会**连带删除 link 行** —— 唯一能证明"钱动了、单没了"的证据会被数据库静默销毁，`orphan_deleted` 将永远不可被观测。**不建外键不是为了省事，是为了保住这份证据。** 保留期清理策略见 §6（本轮不做）。

**代价**：多一个终态 → 多一条运维 runbook、多一个 QA 用例；`last_error` 需记录 `paypal_capture_id` 以便无订单上下文时退款。

### 10.4 对 §5 改动清单的增量

#### 10.4.1 新增（§5.1 的追加）

| 文件 | 职责 |
|---|---|
| `Model/AmountValidator.php` | 已在 §5.1 列名；**签名以 §10.1.4 为定稿**，原文"scale=4 纯函数"的描述作废 |

**无新增类**：`orphan_deleted` 只是状态常量，不引入新文件。

#### 10.4.2 修改（§5.2 的增量，与原文并列而非替换）

| 文件 | 增量改动 |
|---|---|
| `etc/db_schema.xml` | **新增列** `claimed_at`（`timestamp`、`nullable`、无默认值）。索引不变（仍是 `(state, created_at)`）；**不加外键**（理由已按 10.3 修正） |
| `etc/config.xml` | **新增键** `mohan_paypalrest/advanced/settlement_window_days`（默认 30）。原 6 个键不变；原 `reconcile_window_hours` 语义收窄为"仅 `created` 态的回溯窗口" |
| `etc/adminhtml/system.xml` | 同步新增 `settlement_window_days` 字段（同在 `advanced` 组） |
| `Model/ResourceModel/PaypalOrderLink.php` | **新增方法**：`fetchReconcileBatch(int $batchSize, int $windowHours, int $claimTimeoutMinute, int $settlementWindowDays, int $maxAttempts): array`（§10.2.3 的完整谓词，`LEFT JOIN sales_order`，返回含 `live_order_id`/`order_state` 的行）；`markClaimed(int $linkId): bool`（写 `claimed_at`，与 D3 的 claim UPDATE 同一语句）；`bumpAttempt(int $linkId, ?string $nextAttemptAt, ?string $lastError): void`（只碰计数/退避/错误，**不碰 `claimed_at`**） |
| `Model/PaypalOrderManager.php` | 必须调用 `AmountValidator::normalize()`，把同一个 `amount_requested` 同时写入 PayPal payload 与 link 行；插入时按 §10.1.3 写 `rounding_delta`；`next_attempt_at` 初始化为 `created_at + 5min` |
| `Model/CaptureService.php` | 第 2/3 段改调 `AmountValidator::validateCapture()`，按 `cause` 分流；落账改为 **单事务**（`FOR UPDATE` 复读 `sales_order` → 开票 → 改状态 → 一次 `save()`），已开票即 `canCancel()` 为 false 的互斥不变量见 10.2.7；`o.entity_id IS NULL` 时按 10.3 落 `orphan_deleted` |
| `Model/Reconciler.php` | 改为调用 `fetchReconcileBatch()`；删除原"按订单状态过滤"的分支；新增 `orphan_deleted` 与 `orphan_captured` 两条告警分支（同 10.2.4 表） |
| `Controller/Express/Start.php` | 除 §5.2 已列改动外：删除 `number_format(..., 2, ...)`（`:65`）与 `formatCents(toCents(...))`（`:74`）、废弃 `toCents/formatCents/money`（`:300-319`）；`buildLineItems()` 的等式判据改 scale=4（见 10.1.5，否则 `transfer_line_items` 在三位小数币种下静默失效） |
| `Controller/Express/ReturnAction.php` | 除 §5.2 已列改动外：落账事务边界按 10.2.7 合并为单事务，**不得沿用现有"两次提交"结构** |

#### 10.4.3 状态机增量（§4.1 的追加）

`Link.state` 取值从 8 个增至 **9 个**，新增 `orphan_deleted`（终态）。§4.1 图中 `orphan_captured` 处并列一条：

```
      ┌──────────────────┐        ┌──────────────────┐
      │ orphan_captured  │        │ orphan_deleted   │
      └──────────────────┘        └──────────────────┘
       订单存在但已 canceled/closed   订单行已物理消失
       runbook：开 credit memo        runbook：凭 capture_id 去 PayPal 后台退款
```

两者均为终态、均只告警、均不自动修复。

#### 10.4.4 落地顺序补充（插在 §5.4 的第 2 与第 3 步之间）

- 第 2.5 步：`AmountValidator` 先补 JPY / USD / KWD 三种币种的 `currencyPrecision()` 单测，**再**让 `PaypalOrderManager` 依赖它（否则精度判定错会污染所有下游）。
- 第 3.5 步：`claimed_at` 列随 `db_schema.xml` 一次性建出，**不要**留到后面追加列（本模块未安装，现在加列零成本）。

### 10.5 本 Amendment 派生的待确认项（§7 的追加）

| # | 待确认 | 影响 | 验证方法 |
|---|---|---|---|
| 10-A | `Magento\Framework\Locale\Format::getPriceFormat($locale, $code)['precision']` 对 USD / JPY / KWD 分别返回 2 / 0 / 3，且在 **cron 上下文（无前台 store scope）** 下同样正确 | 10.1.3 全部 | `php -r` 直接实例化 Format 逐一取值；再在 cron 脚本上下文复取一次（locale 解析路径不同） |
| 10-B | PayPal 对 JPY 是否接受 `"1000"`（0 位）而非 `"1000.00"`；对 KWD 是否接受 `"1.234"` | 7-8 的收敛 | sandbox 各建一张单 |
| 10-C | `SELECT ... FOR UPDATE` 在 `sales_order` 行上，与 `CleanExpiredOrders` 的 `cancel()`（其内部 `order->save()`）是否按预期串行化（MySQL 8.4.10，隔离级别以 `env.php`/默认 REPEATABLE READ 为准） | 10.2.7 缓解强度 | 并发脚本：一边跑 reconciler、一边手工触发 `sales_clean_orders`，断言不出现"已开票 + 已取消" |
| 10-D | 「全量开票后 `canCancel()` 为 false」在**本实例真实数据**上成立（代码已核实，但需实证 `cancel()` 变 no-op 而非抛异常） | 10.2.7 不变量 | QA 用例：开票后对同一订单调 `OrderManagementInterface::cancel()`，断言抛 `LocalizedException` 且订单状态未变 |
| 10-E | `grand_total` 在 3–4 位小数上非零的订单在本实例是否真实存在（决定 10.1.5 的 Start 拒绝分支会不会误伤） | 10.1.3 守卫的影响面 | `SELECT COUNT(*) FROM sales_order WHERE ROUND(grand_total,2) <> grand_total AND status <> 'canceled'` |

### 10.6 C4 — 退避阶梯、扫描窗口、自动取消窗口的三角不自洽（修订 D5 默认值）

#### 10.6.1 冲突事实（复核成立，且比提问所述更严重一层）

三个数字分别活着，互不知情：

| 约束 | 值 | 来源 |
|---|---|---|
| 扫描窗口 `reconcile_window_hours` | 24 h = **1440 min** | `etc/config.xml` 默认值（D5） |
| 退避阶梯（原） | 5 / 15 / 60 / 240 / 1440 min，累计 5 / 20 / 80 / 320 / **1760** min | D5 正文 |
| 自动取消 `sales/orders/delete_pending_after` | **480 min**【源码】`vendor/magento/module-sales/etc/config.xml:33` | `CleanExpiredOrders` 消费它 |

**第一层（提问所述，成立）**：Σ阶梯 1760 min > 窗口 1440 min ⇒ 第 5 档落在窗口外，`max_attempts = 5` **实际不可达**，有效尝试只有 4 次。配置成了摆设——有旋钮、没有效果。

**第二层（提问未及，更严重）**：即使把窗口放大到 1760 min 以上让第 5 档可达，**第 5 档在 1760 min ≈ 29.3 h，比 480 min 的自动取消晚了 11.5 小时**。届时候选订单早已被 `CleanExpiredOrders` 置为 `canceled`，这次尝试**在物理上不可能 settle**——它只能产出 `orphan_captured` 人工工单。

也就是说：阶梯的尾部对"能不能救回订单"是**纯浪费**，却会**稳定制造人工工单**。把窗口调大能让第 5 档"跑起来"，但跑起来只意味着"更努力地产出孤儿单"。

**因此真正的约束不是 `Σ阶梯 < 窗口`，而是「可用于 settle 的尝试必须全部落在 480 分钟以内」；窗口只是次要的性能约束。** 提问抓住了表象（阶梯 vs 窗口），根因是三角关系，而其中最短的那条边是 480 min，不是 1440 min。

#### 10.6.2 决策：解耦 + 按 480 重标（两个动作，一个决策）

> **动作一（解耦）**：`reconcile_window_hours` 语义收窄为「**初始纳管上界（backstop）**」，不再是行的存活上限。行一旦纳管，其生命周期完全由 `next_attempt_at` + `reconcile_count` 决定，**不受窗口约束**。
>
> **动作二（重标阶梯）**：阶梯改为 6 档 `5 / 15 / 45 / 120 / 240 / 480`，累计 `5 / 20 / 65 / 185 / 425 / 905`；`max_attempts = 6`；新增常量 `settle_attempts = 5`。

**为什么不只压阶梯。** 只改数值修的是这一处实例。窗口与阶梯仍是两个互不知道对方存在的数字，下一个人调阶梯就再坏一次——而这次坏掉的方式是**静默的**（行在边界上被丢弃，没有任何报错）。解耦修的是整类问题。

**为什么不只解耦。** 只解耦则第 5 档仍会落在 480 min 之后，被自动取消的订单只会产出 orphan 工单，settle 能力白丢。两个动作必须一起做，缺一不可。

#### 10.6.3 改后的默认值与逐档作用

| 参数 | 旧 | **新** | 约束依据 |
|---|---|---|---|
| `reconcile_window_hours` | 24 | **24**（语义改为"纳管上界"） | 必须 ≥ Σ阶梯 905 min = 15.1 h ✓ |
| `reconcile_max_attempts` | 5 | **6** | 与阶梯档数一致 |
| 退避阶梯（min） | 5/15/60/240/1440 | **5/15/45/120/240/480** | 前 5 档累计 **425 < 480** ✓ |
| 累计时刻（min） | 5/20/80/320/1760 | **5/20/65/185/425/905** | 905 < 1440 ✓ |
| `settle_attempts`（新增常量） | — | **5** | 前 5 档落在 480 min 内，可 settle |

| # | 时刻 | 能否 settle | 作用 |
|---|---|---|---|
| 1 | 5 min | ✅ | 用户返回路径失败（P0-1）的常规补齐 |
| 2 | 20 min | ✅ | 5xx / 超时重试 |
| 3 | 65 min | ✅ | — |
| 4 | 185 min | ✅ | — |
| 5 | 425 min | ✅（距 480 min 余 55 min） | **最后一个能真正救回订单的机会** |
| 6 | 905 min（15 h 05 m） | ❌（订单已在 480 min 被 cancel） | **只做 orphan 检测**：PayPal `COMPLETED` ⇒ `orphan_captured` / `orphan_deleted`；否则 ⇒ `abandoned` |

#### 10.6.4 谓词变化

§10.2.3 的 SQL **结构不变**，只改三处语义/默认值：

1. `:window_hours` 的注释必须从"行的存活上限"改为"**纳管上界（backstop）**"。它现在只拦一类行：因模块停用、配置重置等原因在 `created_at` 已过期时才被写入的行。日常行的退出靠 `next_attempt_at` + `reconcile_count`，不靠窗口。
2. `:max_attempts` 默认 5 → **6**。
3. 新增两条必须同时成立的不变量（写死，并由 10.6.5 的断言守住）：

```
(I1)  Σ(LADDER)                        <  window_hours * 60
(I2)  Σ(LADDER[0 .. settle_attempts-1]) <  min(sales/orders/delete_pending_after)
```

代入新默认值：`(I1) 905 < 1440` ✓；`(I2) 425 < 480` ✓。

#### 10.6.5 防复发：一条配置一致性断言（本轮唯一的"防御性代码"）

把不变量变成机器可校验的，否则下次还会静默失配。

**新增 `Model/ReconcilePlan.php`**（纯计算 + 一次配置读取，不含业务判断）：

```php
namespace Mohan\PaypalRest\Model;

final class ReconcilePlan
{
    /** 退避阶梯（分钟）。累计 5/20/65/185/425/905。 */
    public const LADDER = [5, 15, 45, 120, 240, 480];

    /** 前 N 档可 settle（落在自动取消窗口内），其后仅观测。 */
    public const SETTLE_ATTEMPTS = 5;

    /** @return int[] 每档的累计分钟数 */
    public function cumulativeMinutes(): array;

    /** 第 n 次尝试的绝对时刻（相对 created_at，分钟）。 */
    public function attemptOffsetMinutes(int $attemptNo): ?int;

    /**
     * 校验 (I1)(I2)。取各 store 的 delete_pending_after 最小值。
     * @throws \Magento\Framework\Exception\LocalizedException 任一条不成立
     */
    public function assertConsistent(int $windowHours): void;
}
```

- `delete_pending_after` 通过 `Magento\Store\Model\StoresConfig::getStoresConfigByPath('sales/orders/delete_pending_after')` 读取【源码】`vendor/magento/module-store/Model/StoresConfig.php:43` —— **与 `CleanExpiredOrders` 完全同源**，保证我们看到的就是它看到的（这是本条断言成立的前提，换成读 `ScopeConfigInterface` 会因为 store 维度不同而失真）。
- 调用点：`Cron/Reconcile::execute()` 开头跑一次。断言失败 ⇒ `NotifierInterface::addCritical()` + error 日志 + **整批跳过**（宁可不动，不可乱动）。
- 另配一条 PHPUnit 断言 `(I1)(I2)`，防止有人只改 `LADDER` 而忘了 `config.xml` 默认值（或反之）。
- 职责切分（避免与后端已写的 `Reconciler` 打架）：`ReconcilePlan` 只做**常量与算术**；`Reconciler` 只做 **IO 与决策**。

**这一条是本轮唯一主动增加的防御性代码，理由具体**：C4 这类缺陷的形状是"两个正确实现的数字互相矛盾"，单测和集成测试都发现不了，只有在线上跑到第 N 小时才表现为"某类订单没人管"。一条 20 行的算术断言把它的发现成本从"事故复盘"降到"启动即告警"。

#### 10.6.6 为什么保留第 6 档，而不在第 5 档直接 `abandoned`

- 若在第 5 档（425 min）就收口 `abandoned`，那么 480 min 订单被自动 cancel 之后若发生"钱已动但没记"，**再没有任何扫描会看它**——正好落在 S6 的定义域里，却无人观测。
- 第 6 档（905 min）刻意落在"订单已被自动 cancel（480 min）"与"纳管窗口收口（1440 min）"之间，是唯一能覆盖 orphan 的观测点。
- 它同时完成 `abandoned` 收口，使**每一行必然在 905 min 内到达终态或进入"非终态 + critical 告警"**，不留悬挂。这也是 `max_attempts = 6` 而非常见的 5 的原因：第 6 档不是"再试一次"，是**收口动作**。

#### 10.6.7 附带确认：订单行被物理删除的情形

已在 §10.3 裁定并写入文档：**新增终态 `orphan_deleted`**；触发需三条全真 —— ① `LEFT JOIN` 得订单行不存在；② `GET /v2/checkout/orders/{id}` 返回存在 `COMPLETED` capture；③ 当前 state ∈ {`created`,`capturing`,`pending_settlement`}。仅满足 ① 而 PayPal 无 capture ⇒ `abandoned`。

**并订正该提问中的一个前提**：`sales_clean_orders` **不删除订单，只取消**。`Magento\Sales\Model\CronJob\CleanExpiredOrders::execute()` 全文唯一写操作是 `$this->orderManagement->cancel((int) $entityId);`【源码】`:69`，无任何 `delete`；`Magento_SalesArchive`（真正的搬行式删除来源）在本实例**未安装**【实测】。故物理删除是低概率路径，`orphan_deleted` 是兜底而非主线。

**本节不重复展开，以 §10.3 为准。**（若此结论在你上一条消息送达前提出，属消息交叉，非遗漏。）

#### 10.6.8 本次修订的连带影响，一处必须改口径

§4.2 映射表中"`CREATED` / `PAYER_ACTION_REQUIRED` → 未付款且超 24 h ⇒ `abandoned`"的表述**以本节为准改为"超 905 min（第 6 档）⇒ `abandoned`"**。否则文档里 `abandoned` 的时点（24 h）与阶梯收口时点（15.1 h）又成一对新矛盾——这类"改了默认值忘了改正文"正是 C4 的成因，此处一并收掉。

#### 10.6.9 派生的待确认项（§7 / §10.5 的追加）

| # | 待确认 | 影响 | 验证方法 |
|---|---|---|---|
| 10-F | PayPal order 批准链接的真实有效期（业界常见数小时，**未核实**） | 决定第 6 档（15 h）是否还有观测价值。若有效期远短于 15 h，第 6 档的 `created` 分支将永远是 `abandoned`，orphan 检测退化为"仅覆盖 `capturing`/`pending_settlement`" | sandbox 建单后放置，每隔 1 h `GET /v2/checkout/orders/{id}` 观察何时转 `EXPIRED` |
| 10-G | `StoresConfig::getStoresConfigByPath('sales/orders/delete_pending_after')` 在本实例返回 480（多 store 时各 store 是否一致） | `(I2)` 断言的基准值 | `bin/magento` 上下文或临时脚本读一次，打印各 store 值 |
| 10-H | 断言 `(I1)(I2)` 的 PHPUnit 是否能在不启动 application 的情况下跑（`ReconcilePlan::assertConsistent()` 依赖 `StoresConfig`） | 单测可行性 | 若不可行，拆为 `assertArithmetic(int $deletePendingAfter)` 纯函数 + 一次 IO 包装，单测只测前者 |

#### 10.6.10 对 §10.4 改动清单的增量

| 文件 | 变更 |
|---|---|
| `Model/ReconcilePlan.php` | **新增**：`LADDER` / `SETTLE_ATTEMPTS` 常量、`cumulativeMinutes()`、`attemptOffsetMinutes()`、`assertConsistent(int $windowHours): void` |
| `Cron/Reconcile.php` | **修改**：`execute()` 开头调用 `ReconcilePlan::assertConsistent()`；失败则 `addCritical` + 整批跳过 |
| `Model/Reconciler.php` | **修改**：退避改用 `ReconcilePlan::attemptOffsetMinutes()`，不再内联阶梯数组；第 `SETTLE_ATTEMPTS` 档之后只做 orphan 判定不做 settle；第 `max_attempts` 档必须收口到终态（或"非终态 + critical"） |
| `etc/config.xml` / `etc/adminhtml/system.xml` | **修改**：`reconcile_max_attempts` 默认 5 → **6**；`reconcile_window_hours` 的 label/comment 改为"纳管上界（小时）"，避免运维按"行存活上限"理解 |
| `Model/PaypalOrderLink.php` | **不改**（阶梯不进 DB，只在代码常量里） |

#### 10.6.11 代价

1. `max_attempts` 5 → 6：单笔未付款订单最坏 6 次 PayPal GET（原设计 5 次）。量级可忽略。
2. 前段变密（15 → 45/120 取代 60/240）：前 3 小时多一次 GET，换的是更早发现 `APPROVED`。按批次 100 计无明显压力。
3. `abandoned` 的收口时点从"≤24 h"变为"≤905 min"，语义变严：一笔既未付款、PayPal 也未过期的订单会更早被判 `abandoned`。**这是安全方向**（此时确实没有任何资金移动，见 10.6.12）。
4. 断言在运维调小 `delete_pending_after` 时会告警。这是**预期噪音**，须写入运维交接（我们要的正是"调小就立刻有人知道"）。
5. 新增 `Model/ReconcilePlan.php`，与 `Reconciler` 职责相邻。已在 10.6.5 写死切分：算术 vs IO。

#### 10.6.12 一条支撑性事实（为什么把 `abandoned` 提前是安全的）

> 本模块用 `intent=CAPTURE` + `checkoutnow?token=...&useraction=commit` 的**服务端重定向**模型：用户在 PayPal 侧批准只是 `APPROVED`，**资金只有在我们的 `POST /v2/checkout/orders/{id}/capture` 成功时才移动**。
>
> 因此 `state='abandoned'` 的行（我们从未 capture 成功）**必然对应零资金移动**。提前收口不会掩盖任何已发生的扣款——已扣款的单一定会被 PayPal 报为 `COMPLETED`，从而走 `captured` / `orphan_captured` / `orphan_deleted` 三条路之一，绝不会落到 `abandoned`。

这条也是 §10.3 里"仅订单行不存在而 PayPal 无 capture ⇒ `abandoned`"成立的前提，一并记录在此以免将来被误改。
### 10.7 本次修订未触及的部分（明确边界）

- D1（反查表）、D3（claim 机制与幂等短路）、D6（失败处置）、D7（单一写入点）**结论全部不变**；D2 的 Start 幂等结论不变，但其 `invoice_id` 子项已按 §11 修订为纯订单号。
- §4.2 的 PayPal↔订单映射表除新增 `orphan_deleted` 一行外不变。
- §6「明确不做什么」、§8「风险登记」的既有条目不变；§8 的"双 capture"一条的缓解条件按 10.2.7 更新为"单事务 + `FOR UPDATE` 复读"。
- §7 原有 12 条待确认项全部保留，10.5 为**追加**而非替换。
- 已就地收口两处正文，避免新口径与旧正文形成新的 C4 型矛盾：D5 正文的"超 24 h ⇒ `abandoned`"改为"第 6 档 905 min 收口"；§4.1 状态图中 `abandoned` 的注记同步更新。§10.2.4 分动作表同一行亦已同步。

---

## 11. Post-install amendment：invoice_id 对齐 Magento 核心（2026-12-09，用户拍板 A）

**背景。** 用户在 PayPal 后台看到 `DEV-000000001` 显示为 `DEV-000000001-1`。实测 PayPal `GET /v2/checkout/orders/{id}`：三笔订单 `invoice_id` 均带 `-1`，`reference_id` 为纯订单号，`custom_id` 为空。

**纠错。** 原 D2「代价 3」把「重复 invoice_id 必被 PayPal 拒绝」当成既定事实，但 §7-3 从未实测；且 Magento 核心 `module-paypal` 明确传纯订单号（`Model/Express.php:689 setInvNum($order->getIncrementId())`、`Model/Express/Checkout.php:505`、`Model/Pro.php:269`；NVP `INVNUM` 即 Orders v2 `invoice_id`）。此前的后缀方案错误。

**实测（A 级，当前环境 sandbox）。** 以同一 `invoice_id=DEV-000000004` 连建两张 PayPal order，均返回 HTTP 201；反查 `9TK8716473696103A` 与 `2WP64390X0463493D`，`invoice_id` / `custom_id` / `reference_id` 全部相同。结论：本 sandbox 账户不拒绝重复 `invoice_id`，`-attemptSeq` 后缀没有必要。两张订单仅 `CREATED`，未 capture。

**裁定。**
- `invoice_id` = 纯 Magento `incrementId`；`custom_id` = 纯 Magento `incrementId`；`reference_id` 保持纯 `incrementId`。
- `attempt_seq` 只留在本地 link 表，用于并发去重与审计，**不得进入发往 PayPal 的订单号**。
- 若线上账户启用 invoice_id 唯一性校验而返回 `DUPLICATE_INVOICE_ID`：按 D6 作为确定的 4xx 拒绝处理，明确提示「已提交过 PayPal，请勿重复支付」，写 error 日志，不扣款、不自动取消订单。
- 历史三笔 `DEV-000000001`~`003` 已 CAPTURED，PayPal 侧无法回改；新订单才生效。

**落盘。** `Model/PaypalOrderManager.php`（备份 `/tmp/PaypalOrderManager.php.bak-invoice-20261209`），php -l 通过；反射验证 payload 三字段相等；`cache:flush` 完成。§7-3 由 NOT RUN 改为 DONE。

## 12. PayPal webhook notifications (2026-12-09 22:30 CST, A-level verified)

### 12.1 Scope and trust boundary
A verified webhook is an additional, server-to-server payment entry point. It is
NOT a replacement for the ReturnAction: both converge on the same CaptureService
state machine (D3/D6/D7). `Controller/Webhooks/Index.php` only reads the raw
body, verifies, claims an event and delegates; it never writes order state.

### 12.2 Signature verification and the sandbox opt-out
- POST `/v1/notifications/verify-webhook-signature` with all five PayPal headers,
  `webhook_id`, and the **original JSON object** (`json_decode($raw, false)`), so
  field order is preserved for PayPal's re-serialisation.
- LIVE ALWAYS VERIFIES. This is hard-coded, not configuration.
- Skip is possible only when `mohan_paypalrest/api/sandbox = 1` **and**
  `mohan_paypalrest/api/skip_verification_sandbox = 1` (default **0 / No**).
  The skip is logged as a WARNING on every event, with the event id.
- Even on the skip path the event must have a non-empty `id`, `event_type` and an
  object `resource`. Missing / tampered signature headers, missing webhook_id or
  a non-SUCCESS `verification_status` all fail closed with HTTP 400.

### 12.3 Event mapping
| Event | Action |
|---|---|
| `CHECKOUT.ORDER.APPROVED` | `captureOnce(paypal_order_id)` — ReturnAction fallback; D3 claim prevents double capture |
| `PAYMENT.CAPTURE.COMPLETED` | resolve order id from `supplementary_data.related_ids.order_id` (fallback: `GET /v2/payments/captures/{id}`) → `settleAlreadyCaptured()` |
| `PAYMENT.CAPTURE.REFUNDED` / `REVERSED` | log + audit only; no credit memo in this release |
| others | log + audit only, return 200 |

### 12.4 Idempotency and retry
`mohan_paypalrest_webhook_event.event_id` is a UNIQUE key. One event is claimed
once; a successful row is final and a replay returns HTTP 200 `duplicate`. A
handler failure stores `status=failed` and returns 503, and the next PayPal retry
re-claims that row. No money write happens outside CaptureService.

### 12.5 Rate limiting
`Model/Throttle/RouteLimiter.php` gained a `webhook` route code and a separate
`mohan_paypalrest/advanced/webhook_rate_limit_per_minute` (default 60). It stays
independent of the buyer-facing 10/min limit so PayPal retries are not throttled.
Still fail-open on cache errors, by design.

### 12.6 Configuration
| Path | Default | Purpose |
|---|---|---|
| `mohan_paypalrest/api/webhook_id` | empty | PayPal Dashboard webhook id |
| `mohan_paypalrest/api/skip_verification_sandbox` | **0** | sandbox-only verification opt-out |
| `mohan_paypalrest/advanced/webhook_rate_limit_per_minute` | 60 | webhook-only burst budget |

Webhook URL is generated at render time by the read-only admin field `webhook_url_hint` (see §13.1), based on the current Store View base URL. A-level observed value in this environment: `http://local.mg.com:249/mohanpaypalrest/webhooks/index/` — kept as a historical example only, **not a fixed constant**. The path `/mohanpaypalrest/webhooks/index/` is fixed by code (routes.xml); scheme, host and port follow `web/{secure,unsecure}/base_url`.

### 12.7 Verification evidence (A-level)
- `setup:upgrade` / `di:compile` / `cache:flush` exit 0; table created with 1
  unique key + 1 composite index, no FKs.
- Empty body → 400 `invalid_body`; malformed JSON → 400 `invalid_json`.
- No signature headers, switch off → 400 `verification_failed / missing_header:auth_algo`.
- Switch on, synthetic event → 200 `processed`; same event again → 200 `duplicate`;
  audit row `processed`, warning logged.
- Switch restored to 0 → same request again → 400 again (verification re-enforced).
- Synthetic rows deleted after verification.

## 13. Post-install additions (2026-12-09 23:17 CST, A-level verified)

### 13.1 Contract: admin-side dynamic Webhook URL hint
**Decision.** The admin configuration page generates the Webhook URL at render
time; it does not display a static placeholder. The URL is not a constant: the
path segment is fixed by `etc/frontend/routes.xml`, but scheme/host/port come
from the Store View's `web/{secure,unsecure}/base_url`, which differs per
environment. A static `https://<your-domain>/...` placeholder left the operator
unable to know what to paste into the PayPal Dashboard; the hint makes the
plugin self-documenting on every install.

**Implementation shape.** A read-only Magento-native `type="label"` field
`webhook_url_hint` sits directly below `webhook_id` in `etc/adminhtml/system.xml`
(sortOrder 45), rendered by
`Block/Adminhtml/System/Config/WebhookUrlHint.php`. `type="label"` never writes
`core_config_data`; no DB schema change and no `setup:upgrade` are required.

**Rendered contract.**
- Full URL = `rtrim(baseUrl, '/') . '/mohanpaypalrest/webhooks/index/'`;
  secure base URL when `web/secure/use_in_frontend = 1`, otherwise unsecure.
- Mode badge = Sandbox / Live, read from `mohan_paypalrest/api/sandbox`.
- Red status: `webhook_id` empty → real signed notifications are rejected 400.
- Amber status: host is internal (localhost / `.local` / private IP) → PayPal's
  servers cannot reach it; a public HTTPS endpoint or tunnel is required.
- Green status: sandbox + skip switch on → local self-test works without an ID.
- All-ready status: lists the four event types to subscribe.
- Copy-to-clipboard button must be rendered through `SecureHtmlRenderer`
  (CSP-safe); no inline `<script>` is emitted.

### 13.2 File and config delta
| File | Change |
|---|---|
| `Block/Adminhtml/System/Config/WebhookUrlHint.php` | NEW. read-only admin field renderer |
| `etc/adminhtml/system.xml` | `webhook_url_hint` field added; misleading static comment replaced |

No new config path, no payment / verification / event-processing logic touched.
The hint is display-only and derives everything from existing config values.

### 13.3 Verification evidence (A-level) and correction to §12.6
- `php -l` on the new block OK; `system.xml` parses; field registered with
  `type=label` and the correct `frontend_model` (checked via
  `Magento\Config\Model\Config\Structure::getElement()`).
- Block instantiated under `adminhtml` area: URL, copy button, Sandbox badge,
  internal-host warning and empty-ID warning all present in rendered HTML.
  `&#x3A;` / `&#x2F;` are `escapeHtmlAttr` encoding of `:` / `/` and display
  correctly in a browser.
- `SELECT COUNT(*) FROM core_config_data WHERE path='mohan_paypalrest/api/webhook_url_hint'`
  → **0** (read-only by design).
- `cache:flush` executed after the change.
- §12.6's literal URL is retained as an A-level example of this environment;
  the authoritative value for any install is the one generated by §13.1.
