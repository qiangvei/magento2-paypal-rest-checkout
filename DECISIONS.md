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
