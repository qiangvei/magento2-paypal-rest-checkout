# DEVELOPMENT.md — 开发交接：目标 / 任务 / 要求 / 边界

> 给**接手本模块的下一个开发者**。读完这一份，再加「§7 文档索引」指定的三份，你就知道：项目在做什么、做到哪、接下来干什么、什么不能碰。
>
> 状态快照：**2026-12-09 19:10 (+08:00)**，来源为远程只读实测（证据等级 A）。
> **重要口径**：本文所有「已完成」只表示**代码已落盘并通过静态检查**，不等于模块已启用、不等于真实收款已验证。真正的验收缺口见 §4.3。

---

## 1. 目标（Goal）

### 1.1 产品目标（项目原始表述，勿改写）

> A standalone PayPal REST Orders v2 payment module for Magento 2. Uses only the modern REST API — no dependency on `Magento_Paypal`, SOAP, or the deprecated NVP/SOAP stack that PayPal is retiring.

即：Magento 2 上**独立**的 PayPal REST Orders v2 支付模块，只用现代 REST API。

### 1.2 非目标（明确不做）

- 不依赖 `Magento_Paypal`、SOAP、NVP（这是立项理由，不是可选项）
- 不做 webhook（本轮判定 P1，理由：需公网可达端点 + 验签，与 cron 对账功能重复）
- 不做 authorize / partial capture（intent 固定 `CAPTURE`）
- 不引入 PayPal JS SDK（server-side redirect 流程）
- 不改 Magento 核心、不改第三方模块

### 1.3 交付形态与标识

| 项 | 值 |
|---|---|
| 模块根（当前环境） | `/www/wwwroot/local.mg.com_249/app/code/Mohan/PaypalRest/` |
| 模块名 | `Mohan_PaypalRest`（历史沿用，与目录名不一致；已记 P1，勿擅自改名） |
| 支付方式 code | `mohan_paypalrest` |
| 路由 | `mohanpaypalrest/express/{start,returnaction,cancel}` |
| 版本库 remote | `git@github.com:qiangvei/magento2-paypal-rest-checkout.git` |
| 基线 HEAD | `fe6fca6`（本轮所有改动**尚未提交**） |

---

## 2. 环境（新人第一天）

### 2.1 连接方式（唯一合法通道）

```bash
ssh ubuntu26
sudo su - www -s /bin/bash
cd /www/wwwroot/mg_249_1
```

禁止用 `wsl.exe`、密码登录、askpass、paramiko 等其他方式连本机子系统。

### 2.2 版本事实（实测，勿凭记忆改）

| 组件 | 版本 |
|---|---|
| Magento | CLI 2.4.9（Open Source） |
| PHP CLI | 8.5.9 — 用 `/www/server/php/85/bin/php` |
| MySQL | 8.4.10 |
| 站点 | `local.mg.com` → `enable-php-85.conf` |

**PHP 版本陷阱**：原来 `www` 的 crontab 用 `/www/server/php/84/bin/php`，而 `vendor/composer` 要求 PHP >= 8.5，导致 Magento 全局 cron 每分钟 autoload 失败、索引器/邮件/对账全部停摆。已于 2026-12-09 修为 85；备份在 `/root/crontab-www.bak-20261209-1755.txt`。**改 crontab 前先看它**。

### 2.3 写文件权属

远端写文件必须以 `www` 落盘，否则留下 root 属主：

```bash
sudo su - www -s /bin/bash -c 'cat > <绝对路径>' <<'EOF'
...内容...
EOF
```

---

## 3. 版本库当前状态

```
M  Controller/Express/{Cancel,ReturnAction,Start}.php
M  Model/Client.php
M  composer.json
M  etc/{adminhtml/system.xml,config.xml,di.xml,module.xml}
新增 Cron/ DECISIONS.md DEVELOPMENT.md PROJECT_STATE.md
    Model/{AmountValidator,CaptureResult,CaptureService,PaypalOrderLink,
           PaypalOrderManager,ReconcilePlan,Reconciler}.php
    Model/ResourceModel/  Model/Throttle/
    docs/{ARCH,IMPL}-paypal-hardening.md
    etc/{crontab.xml,db_schema.xml,db_schema_whitelist.json}
```

**全部未提交、未启用。** 提交前先跑 §5.3 的验收清单。

---

## 4. 任务与当前状态

### 4.1 已完成（代码层，静态检查通过）

原 v1.0.0 骨架是一份能下单的 server-side redirect 流程，但存在 4 个会真实丢钱的 P0。本轮针对它们做了完整加固：

| P0 | 缺陷 | 已落地的修复 |
|---|---|---|
| P0-1 | 会话丢失即丢单：返回页只用 `checkoutSession->getLastRealOrder()`，PayPal 已扣款而 Magento 订单永久 `pending_payment` | 新增 link 表 `mohan_paypalrest_order`，`paypal_order_id` 唯一键；`ReturnAction`/`Cancel` 按 `token` 反查订单，不再依赖会话 |
| P0-2 | 重复触发无幂等：Start 覆盖写 `paypal_order_id`；Return 可二次 capture | `PaypalOrderManager` create-or-reuse（180 分钟 TTL + 锁），`invoice_id` / `custom_id` 传纯 `incrementId`（对齐 Magento 核心，见 ARCH §11）；`CaptureService::captureOnce()` 用条件 UPDATE 的 `rowCount()` 抢 claim |
| P0-3 | capture 后未校验金额/币种 | `AmountValidator` 三段式：按币种精度规整 → `amount_requested` 落库 → capture 时零容差比对，按 `cause` 分流 `payment_review` |
| P0-4 | 无兜底对账，孤儿单无人处理 | `etc/crontab.xml` + `Cron/Reconcile` + `Reconciler`，6 档退避、9 状态机、`orphan_captured` / `orphan_deleted` 终态 + critical 告警 |

另已修：D6「只有确定未收款才 cancel」（超时/5xx 一律保留订单）、D7 单一写入者（开票+改状态单事务 + `FOR UPDATE` 复读）、`claimed_at` 专用心跳列（避免 `updated_at` 被记账动作刷新造成活锁）。

### 4.2 状态陷阱：当前是「半套状态」

后端 worker 在 429 限流中断前完成了 C4 和 E29 的**部分**实现，但没来得及回传、也没更新文档。接手后**先读这一节**：

| 项 | 真实状态 | 证据 |
|---|---|---|
| C4 退避重标 | **已落地** | `Model/ReconcilePlan.php` 有 `LADDER=[5,15,45,120,240,480]`、`SETTLE_ATTEMPTS=5`、`assertConsistent()`；`Cron/Reconcile.php:61` 调用断言；`config.xml` 的 `reconcile_max_attempts=6` |
| E29 限流类 | **已落地** | `Model/Throttle/RouteLimiter.php` 有 `attempt()`、双维度缓存计数、fail-open；`config.xml` 有 `rate_limit_per_minute=10` |
| E29 限流接入 | **只做了一半** | 全模块 grep 只有 `Controller/Express/Start.php` 接入了 `RouteLimiter`；**`ReturnAction.php` 和 `Cancel.php` 未接入** |
| `docs/IMPL-paypal-hardening.md` | **已过时** | 停在 §9（18:35），其中仍写「C4 未做」「E29 代码内不加限流」，与当前代码和 `DECISIONS.md` 冲突 |
| 回传/门禁复跑 | **未发生** | 429 中断，没有 E29 转 PASS 的证据 |

### 4.3 待办清单（按优先级）

| # | 事项 | 完成判据 |
|---|---|---|
| 1 | 把 `RouteLimiter` 接入 `Controller/Express/ReturnAction.php` 与 `Cancel.php`（在业务逻辑之前判断；被限则报错回购物车，不 cancel 订单、不动 link） | 三个控制器都能 grep 到 `routeLimiter`；重跑 `gates_engineering.py --min-sev P0`，**E29 转 PASS** |
| 2 | 更新 `docs/IMPL-paypal-hardening.md`，追加 §10 记录 C4 + E29 + 偏差 18 的最终实现，并修正 §9 里「C4 未做 / E29 不加限流」的旧口径 | 文档与代码、`DECISIONS.md` 三处口径一致 |
| 3 | 运行 `setup:upgrade`（建 link 表）、`setup:di:compile`、启用模块、部署静态资源 | `bin/magento module:status Mohan_PaypalRest` = Enabled；结账页出现支付方式 |
| 4 | QA 独立验证 4 个 P0（并发 claim、会话丢失、金额不符、孤儿单对账）+ 冷缓存访客/登录双主路径 | QA 给出三态裁决（PASS / FAIL / BLOCKED），P0 清零 |
| 5 | 用 PayPal **Sandbox** 凭据做真实 create-order → capture → refund 全链路 | 用户尚未提供 Client ID/Secret；未提供前 QA 裁决封顶 `CONDITIONAL`，不得说成「测试通过」 |
| 6 | 验证 cron 真在跑（修复后） | `var/log/magento.cron.log` 不再有 autoload 错误；`cron_schedule` 有新记录；link 表被实际扫描 |
| 7 | P1：E29 反代层补充 `limit_req`（模块内限流之外的第二层） | 运维在 nginx 配置 |
| 8 | P1：MG-M03 模块名 `Mohan_PaypalRest` 与目录名 `Qiangvei/...` 不一致 | 对外发布前统一；改名会连带改 namespace、支付方式 code、全部配置键，勿在本轮做 |

---

## 5. 要求（Requirements）

### 5.1 技术约束（不可协商）

1. **不改核心**：禁止改 `vendor/magento/*`。定制一律走 `app/code/Vendor/Module`、Plugin、Observer、布局 XML、主题继承、DI preference。
2. **只用 REST Orders v2**：不得引入 `Magento_Paypal`、SOAP、NVP 依赖。
3. **标识符必须可验证**：配置键、CLI、表列、GraphQL 字段、类名方法、版本归属，要么附验证方式，要么显式标「待核实」。
4. **无证据不算完成**：每条结论指向命令输出、文件路径与行号、后台配置路径或实测数据；未跑的项显式写 `NOT RUN` / `BLOCKED`。
5. **安全补丁是上线门禁**：涉及支付/API 的上线，先确认补丁级别与在野 CVE，未确认不得输出「可以上线」。

### 5.2 编码规范

- `declare(strict_types=1)`；保持 PHP 8.1 语法兼容（不用 8.2+ 只读类/纯枚举）
- 金额链路一律走 `AmountValidator` 的 scale=4 整数比较，**禁止** `number_format(...,2)` / `toCents` / `formatCents` / 浮点入参
- 订单状态与发票**只有** `CaptureService` / `Reconciler` 可写；控制器不得出现 `setState` / `prepareInvoice` / `transactionBuilder`
- claim 仲裁必须用条件 UPDATE 的 `rowCount()` / `affectedRows`，抢不到就只读本地、不重试
- 落账必须单事务：`FOR UPDATE` 复读 → 开票 → 改状态 → **一次** `save()`
- 新增配置键必须同时改 `etc/config.xml` 与 `etc/adminhtml/system.xml`

### 5.3 验收清单（怎么算完成）

```bash
cd /www/wwwroot/local.mg.com_249/app/code/Mohan/PaypalRest

# 门禁脚本来自本机 Magento2.4 开发专家包（Windows 侧 Git Bash 执行）；没有该包时跳过门禁三行
PKG="$(ls -d ~/.workbuddy/plugins/marketplaces/*/plugins/magento24-dev-expert 2>/dev/null | head -1)"
PKG="${PKG%/}"

# 语法
find . -name '*.php' -not -path './.git/*' -print0 | xargs -0 -n1 /www/server/php/85/bin/php -l

# 判定式 grep（必须无输出 / 必须命中）
grep -n "o.state NOT IN" Model/ResourceModel/PaypalOrderLink.php   # 无输出
grep -n "number_format\|toCents\|formatCents" Model/PaypalOrderManager.php Controller/Express/Start.php  # 无输出
grep -c "claimed_at" etc/db_schema.xml                            # >= 1
grep -n "LADDER = \[5, 15, 45, 120, 240, 480\]" Model/ReconcilePlan.php
grep -rn "routeLimiter" Controller/Express/                       # 三个控制器都要有

# 门禁（各自命令 + 退出码 + 一行结论，明细写 .gates/）
python3 "$PKG/scripts/gates/stage_verify.py" --root "<项目>" --phase 3
python3 "$PKG/scripts/gates/magento_p0_check.py" --root "<项目>" --min-sev P0
python3 "$PKG/scripts/gates/gates_engineering.py" --root "<项目>" --min-sev P0
```

**退出码语义**：0 PASS，1 FAIL（必须修），3 SKIP（不适用，不等于通过）。

### 5.4 证据纪律

- 验证权归 QA 与门禁，不推给不懂代码的用户
- 门禁输出只回灌结论：命令 + 退出码 + 一行结论 + 编号；明细落 `.gates/`
- 不比历史最好版本更差；每轮存基线（`checkpoint.py save`）
- 同一问题连续 3 次没进展就停手，报「卡在哪 + 三个选项」，不原地磨

---

## 6. 边界（Boundaries）

### 6.1 绝对不碰

- `vendor/magento/*`
- `pub/static/*`、`generated/*`、`var/*`（`var/log` 只读）
- `app/code/Qiangvei/SeoAi`、`app/code/Qiangvei/ScrollTop`
- 其他第三方模块、其他 Magento 实例
- 生产环境任何业务数据

### 6.2 需要用户明确授权才能做

- 数据库 **INSERT / UPDATE / DELETE**（包括测试性、可回滚的）
- Magento 后台数据写入、站点配置变更、crontab 变更
- 启用模块、`setup:upgrade`（会写 `setup_module` 与 config 表）
- 对外发送、删除数据、改结构

> 已有的护栏配置或开关**不能替代授权**。已获得的授权见 `DECISIONS.md`（2026-12-09：允许启用 + setup:upgrade；允许修全局 crontab）。

### 6.3 本轮范围外

- webhook（P1）
- 前端 UI 变更（`view/frontend/**` 不动）
- `Model/PaymentMethod.php` 与 `Model/TransactionService.php` 的语义（`capture()`/`refund()` 服务于后台开票退款，靠 `additional_information` 双写兼容）
- `etc/di.xml` 不加 `<preference>`（只允许 `<type>` 注入独立日志通道）

---

## 7. 文档索引与阅读顺序

| 顺序 | 文件 | 作用 |
|---|---|---|
| 1 | 本文 `DEVELOPMENT.md` | 全局导航：目标、环境、任务、要求、边界 |
| 2 | `PROJECT_STATE.md` | 现场状态快照与交接五字段（当前文件状态 / 已验证 / 未验证 / 下一步 / 不能碰的东西） |
| 3 | `DECISIONS.md` | 所有替用户做的技术决定：日期 / 问题 / 选择 / 解读 / 影响 |
| 4 | `docs/ARCH-paypal-hardening.md` | **契约唯一签发人**（架构师）的规格；§10 Amendment 优先级高于 §2–§5 被修订处；数据模型、状态机、扫描谓词、签名都在这里 |
| 5 | `docs/IMPL-paypal-hardening.md` | 实现注记、偏差表、待核实项闭环、QA 用例。⚠️ **当前停在 §9，需补 §10** |
| 6 | `README.md` | 面向使用者的安装与配置说明（原始 v1.0.0，未反映本轮加固） |

**先读状态，再动手**：`PROJECT_STATE.md` 若显示 `STALE`，所有事实先复验，不许当现状引用。

---

## 8. 命令速查

```bash
# 连接
ssh ubuntu26
sudo su - www -s /bin/bash
cd /www/wwwroot/mg_249_1

#  Magento CLI（务必用 8.5）
/www/server/php/85/bin/php bin/magento module:status Mohan_PaypalRest
/www/server/php/85/bin/php bin/magento config:show payment/mohan_paypalrest/active

#  模块内 git（root 下要带 safe.directory）
git -c safe.directory='*' status --short
git -c safe.directory='*' log --oneline -5

#  日志（只读）
tail -50 var/log/magento.cron.log
grep -i paypalrest var/log/system.log | tail -20
```

---

## 9. 一句话交接

**代码加固已完成大半，但模块从未启用、从未真实验证；E29 限流只接了一个控制器、IMPL 文档过时。接手第一件事是补齐 §4.3 的第 1、2 项，然后再谈启用和验收。**
