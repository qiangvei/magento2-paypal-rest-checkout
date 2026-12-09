# DECISIONS

| 日期 | 问题 | 选择 | 我的解读 | 影响 |
|---|---|---|---|---|
| 2026-12-09 | 是否在本实例启用模块并 setup:upgrade | 允许（用户授权） | 骨架已落盘但从未注册，不启用则所有结论封顶为未实测 | 运维阶段执行 enable/upgrade/deploy |
| 2026-12-09 | 修复顺序 | 先修 4 个 P0 再启用（用户选择） | 避免带着已知丢钱缺陷上线再返工 | Phase 3 先于 Phase 5 |
| 2026-12-09 | Magento cron 停摆（crontab 用 PHP 8.4，vendor 要求 ≥8.5） | 授权修全局 crontab（用户选择） | 索引器/邮件/对账 cron 全部无效，P0-4 无从谈起 | www crontab 第 3 行 84→85；备份 /root/crontab-www.bak-20261209-1755.txt |
| 2026-12-09 | 新类日志是否走模块独立通道 | 批准追加 3 个 `<type>`（CaptureService/Reconciler/PaypalOrderManager → mohan_paypalrest.log） | 支付审计必须可独立过滤；ARCH §5.3 末句允许 `<type>`，不涉及 `<preference>` | 改 etc/di.xml，由后端执行 |
| 2026-12-09 | Start 5xx 分支是否保留 restoreQuote | 保留 restoreQuote | 无资金移动，旧单 8h 后被 sales_clean_orders 自动取消；让用户重试优于让用户找客服 | 可能出现一笔 pending_payment 旧单，属可接受副作用 |
| 2026-12-09 | MG-M03 [P1] 模块名 Mohan_PaypalRest 与目录 Qiangvei/... 不一致 | 本轮不处理 | 目录名不参与加载；改名会连带改 namespace、支付方式 code、全部配置键，风险远大于收益 | 记 P1；对外发布前再统一 |
| 2026-12-09 | E29 命中（"payment" 文案触发串） | 不在模块内加限流 | Magento 标准做法在 nginx/反代层；模块内限流会与 CDN/WAF 重复且难调 | 记 P1，交运维在反代配 |
| 2026-12-09 | 契约冲突 1/2/3（D4 精度、D5 扫描使 S6 不可达、退避阶梯超窗口） | 交架构师以 §10 Amendment 裁定 | 契约唯一签发人不得由实现方或交付总监就地抹平 | 后端按修订实现增量 |
| 2026-12-09 | E29（敏感端点无限流）口径 | 由「P1 转反代」改判为「P0，模块内轻量限流 + 反代层补充」 | 规则真身 templates/gates/gates_engineering.py:1135 已注册，owner=后端，且本模块有 3 条匿名支付路由，属规则适用对象而非误报 | 新增 Model/Throttle/RouteLimiter + 配置 rate_limit_per_minute；运维仍建议在 nginx 加 limit_req |
| 2026-12-09 | 环境口径统一（docs/ARCH、docs/IMPL、PROJECT_STATE、DECISIONS） | 两份 docs 的【源码】【实测】证据标记为签署时另一环境 mg_249_1 的历史记录，当前环境 local.mg.com_249 事实以 PROJECT_STATE 为准 | 跨环境的授权、配置、版本事实不自动沿用；第 3 步环境操作须重新授权 | 已改 4 份文档，未改代码与环境 |
| 2026-12-09 | 模块安装路径（用户拍板 A） | 由 `app/code/qiangvei/magento2-paypal-rest-checkout` 移到官方手工路径 `app/code/Mohan/PaypalRest/` | 模块名 / 命名空间 / 目录三者一致，psr-0 空前缀正常解析；软链与改根 composer.json 两个 hack 方案作废 | MG-M03 消解；类加载 bootstrap 实测 4/4 OK；项目 MEMORY.md 旧路径同步更新 |
| 2026-12-09 | PayPal 后台订单号带 `-1`（用户拍板 A） | `invoice_id` / `custom_id` 改为纯 Magento `incrementId`，删除 `-attemptSeq` 后缀 | Magento 核心 `module-paypal` 即传纯订单号；ARCH §7-3 只是未验证假设，sandbox 实测同 invoice 连建两单均 201 | 改 `Model/PaypalOrderManager.php`；§7-3 由 NOT RUN 改为 DONE；历史三笔不可回改 |
| 2026-12-09 | 文档与项目 MEMORY.md 同步 | 修正 ARCH D2/§7-3/§10.7、IMPL 对应条目、PROJECT_STATE、DEVELOPMENT 路径与 MEMORY.md | 避免代码与文档口径再次分叉 | 追加 ARCH §11 / IMPL §11，PROJECT_STATE 重写为当前环境事实 |

| 2026-12-09 22:30 | Webhook 通知入口 | 新增 webhook 控制器 + 验签 + 事件审计/幂等表；LIVE 强制验签，sandbox 跳过验签做成开关 `skip_verification_sandbox`（默认 No，每次跳过写 warning）；`webhook_rate_limit_per_minute=60` 独立于买家限流。事件审计表已建，实测 400/200/duplicate/恢复 400 全通过。Webhook ID 待后台配置，退款事件本轮只审计不开 credit memo。 |

| 2026-12-09 23:17 | 后台 Webhook URL 从静态占位符改为按环境动态生成（用户要求） | 新增只读字段 `webhook_url_hint`，按当前 base URL + 环境实时生成完整 URL 并附一键复制；不再显示 `https://<your-domain>/...` 占位符 | 路径由代码固定、域名端口由 base URL 决定，静态占位符没人知道该填什么；`type="label"` 原生不写库，CSP-safe 渲染 | 新增 `Block/Adminhtml/System/Config/WebhookUrlHint.php` + 改 `etc/adminhtml/system.xml`；无需 setup:upgrade；实测 URL 与各状态提示命中，`core_config_data` 无污染 |