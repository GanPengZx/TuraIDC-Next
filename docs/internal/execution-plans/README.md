# 执行计划

执行计划是版本控制的一等工件。任何跨模块、迁移、上线或存在回滚风险的工作，先在这里建立计划，再修改实现。

每个计划必须有 YAML 元数据（`status`、`updated`、`owner`）、`## 进度` 和 `## 决策日志`。完成后移入 `completed/`；未完成但不再排期的工作移入 `tech-debt/`，不要删除决策依据。

计划 frontmatter 的 `status` 可使用中文值 `进行中`；`docs/catalog.json` 继续使用机器状态 `active` 登记。

## 进行中（active/）

- [雨云 RCS 插件移植](active/rainyun-rcs-plugin-2026-10-21.md)：实现与安装包已交付，自动重装、官方终端直连已验证；真实收费联调等待套餐、销售价格与消费预算。

| 计划                                                                                           | 状态   | 简介                                                                                                 |
| ---------------------------------------------------------------------------------------------- | ------ | ---------------------------------------------------------------------------------------------------- |
| [演示站（demo site）](active/demo-site-2026-11-09.md)                                          | 进行中 | 纯静态演示站已落地；剩余 TDesign 图标 webfont 外链本地化与 EdgeOne Pages 首次部署验证。              |
| [企业客户与 SaaS 化能力建设](active/enterprise-and-saas-2026-12-15.md)                         | active | 税务发票、企业实名、子账号、对公转账、告警通道与租户管理；发票与告警后端已交付，其余待做。           |
| [专家团审查问题修复计划](active/expert-review-remediation-2026-08-12.md)                       | 进行中 | 换绑安全、密码策略、履约锁、升级锁、共享状态常量、回调 URL 与文档索引修复；履约锁 Fail-Closed 待核。 |
| [日志与归档系统协同重构计划](active/log-archive-reliability-refactor-2026-08-01.md)            | active | 日志写入、检索、归档、存储、运维与恢复；四个 Phase 均等待产品确认与演练授权。                        |
| [支付方式展示改造（第一期）](active/payment-method-rebrand-2026-12-14.md)                      | active | 支付方式展示目录表与管理端配置已交付；自定义 slug 生效、渠道 × 方式关联留第二期。                    |
| [雨云 RCS 插件移植计划](active/rainyun-rcs-plugin-2026-10-21.md)                               | active | 插件与安装包已交付；真实新购、续费及付费扩展联调等待套餐与预算。                                     |
| [定时任务体系重构方案](active/scheduler-refactor-2026-08-09.md)                                | 进行中 | ZJMF 调度机制差距审计与分阶段重构；Phase 0/1/4/5 依赖产品确认与生产基线。                            |
| [调度、VNC 与插件链路审查修复](active/scheduler-vnc-provisioning-renewal-review-2026-08-13.md) | 进行中 | 定时任务、VNC、上游开通、续费与插件链路专项审查；遗留中低危项待产品与运维确认。                      |
| [项目官网首页（site-web）](active/site-web-landing-2026-10-24.md)                              | 进行中 | 单页产品首页已落地；剩余 EdgeOne Pages 项目创建、域名绑定与搜索平台提交。                            |
| [系统性能与重复实现治理](active/system-performance-and-reuse-2026-12-13.md)                    | 进行中 | 热点与重复实现调用链审计、按行为契约分批优化与复测；审计与端到端测量仍在进行。                       |

## 已完成（completed/）

| 计划                                                                                                                      | 状态      | 简介                                                                                                         |
| ------------------------------------------------------------------------------------------------------------------------- | --------- | ------------------------------------------------------------------------------------------------------------ |
| [三端质量深化批次](completed/frontend-quality-round2-2026-12-04.md)                                                       | completed | admin/console 走查修复、无障碍两轮审计归零、字包按需与静态缓存优化、构建模块统一、备份可恢复演练与保留策略。 |
| [管理员代登录可靠性修复](completed/admin-impersonation-reliability-fix-2026-08-01.md)                                     | completed | 管理端代登录弹窗可靠性、消息交接与 E2E 契约修复。                                                            |
| [官网体验收口、术语统一与双许可落地](completed/brand-terms-skeleton-license-2026-10-20.md)                                | completed | 同步信息 42200 解耦、商品/实例术语统一、官网骨架、侧栏动画、图标库收口、CLA 与双许可。                       |
| [文档路径英文化迁移](completed/documentation-path-migration-2026-08-20.md)                                                | completed | 将 `docs/` 下中文目录和文件名迁移为英文路径，并同步 VitePress URL 与全仓引用。                               |
| [易支付网关标识统一为 epay](completed/epay-gateway-identifier-rename-2026-09-13.md)                                       | completed | 易支付插件包/命名空间/网关编码全量改名 epay，存量落库值迁移与回调别名兼容。                                  |
| [财务账务一致性与回归修复](completed/financial-ledger-consistency-regression-fix-2026-08-04.md)                           | completed | 账务金额、收入统计、单据投影与管理端财务回归修复。                                                           |
| [本地 IDC 异构数据映射迁移](completed/local-idc-heterogeneous-data-migration-20260722.md)                                 | completed | 异构数据中转恢复、受控 DML 导入与结构与数据验收。                                                            |
| [商品分类结构修复](completed/product-category-structure-fix-2026-08-01.md)                                                | completed | 恢复三层商品分类实体表、重建外键并修复异常商品归属。                                                         |
| [生产备份本地恢复修复](completed/production-backup-local-restore-20260726.md)                                             | completed | 生产备份已映射并完整恢复到本地 `idc`。                                                                       |
| [官网 SEO 可抓取性修复](completed/seo-crawlability-fix-2026-10-22.md)                                                     | completed | 官网 SEO 链路修复：nginx 补齐 SEO 转发、源码部署前端壳走 file://、商品详情页纳入 sitemap。                   |
| [TuraIDC 开放接口上游驱动插件](completed/tura-open-api-driver-2026-09-12.md)                                              | completed | tura_open_api 插件打通纯自有协议无限级转售链：目录/开通/续费/状态同步/余额。                                 |
| [上游绑定切换提速与状态同步降级](completed/upstream-binding-switch-and-sync-degradation-2026-10-21.md)                    | completed | 切换上游绑定改为本地写立即返回、回源提速、电源状态失败降级为仅同步实例详情。                                 |
| [上游开通去重与管理端一键开通](completed/upstream-provision-dedup-2026-10-27.md)                                          | completed | 上游开通失败不再自动重试、按主机名回查复用，管理端一键开通取代手填上游实例 ID。                              |
| [上下游对接链路加固](completed/upstream-openapi-hardening-2026-09-12.md)                                                  | completed | 开放 API 写端点与审计加固、能力契约分层、开通失败退款标记、幂等 DB 兜底。                                    |
| [VNC 与业务调度隔离方案](completed/vnc-and-business-scheduling-isolation-2026-08-04.md)                                   | completed | VNC Relay、业务队列与定时队列隔离实施计划。                                                                  |
| [ZJMF 统一迁移方案](completed/zjmf-unified-migration.md)                                                                  | completed | ZJMF 实时绑定已切换、实例控制已验证，旧插件已卸载且历史已保留。                                              |
| [代理折扣实施计划](completed/2026-08-20-agent-discount.md)                                                                | completed | 代理折扣体系：矩阵折扣 + 成本价保护，新购/续费计价与三端展示，含后端与 E2E 测试。                            |
| [管理端对照魔方财务的能力补齐](completed/admin-capability-gap-2026-12-09.md)                                              | completed | 财务台账页、产品收入/年度收入/收入排名三张报表、代客下单与 order.manage 独立权限。                           |
| [管理端与用户端体验整改](completed/admin-console-and-user-experience-batch-2026-10-15.md)                                 | completed | 语言基建收敛到 shared/locale、三端硬编码中文清理、可点击链接与验证码时序修复。                               |
| [管理端设置信息架构与字段排版整改](completed/admin-settings-ux-audit-2026-10-26.md)                                       | completed | 设置页分组重组、死 tab 清理、字段「标签/说明/控件」三行排版与保存位置统一。                                  |
| [自助退款插件](completed/auto-refund-plugin-2026-11-01.md)                                                                | completed | `addons/auto_refund`：控制台自助申请、上游 query/submit/cancel 串联、本地台账与管理端结算。                  |
| [自助退款原路退款与上游回流](completed/auto-refund-original-and-upstream-sync-2026-12-11.md)                              | completed | 原路退款优先（网关不支持回退余额）与上游可见性复查（hostid 消失推断，只标记不动钱）。                        |
| [后端专家团审查修复计划](completed/backend-expert-review-remediation-2026-08-13.md)                                       | completed | 6 功能域 × 5 视角审查结论分批修复，P0 资金与账号安全优先。                                                   |
| [绑定表写入放大治理](completed/binding-table-write-amplification-2026-09-16.md)                                           | completed | 绑定表与快照表改为变更感知写入，密文未变时复用原值，收敛生产 binlog 写入放大。                               |
| [工单上游 CodeRabbit 安全修复](completed/coderabbit-security-remediation-ticket-upstream-2026-08-21.md)                   | completed | 按 PR #20 审查修复工单上游传递安全与一致性问题，含上游配套改动。                                             |
| [备案号字段补全与页脚合规链接](completed/compliance-filing-links-2026-11-27.md)                                           | completed | 公安备案号字段、ICP 与公安备案号官方查询链接及自定义覆盖，四语语言包齐全。                                   |
| [客户组折扣](completed/customer-group-discount-2026-12-12.md)                                                             | completed | 让非代理用户与未登录访客也能享受并看到折扣，补客户组维度。                                                   |
| [数据库专家团审查修复计划](completed/database-expert-review-remediation-2026-08-13.md)                                    | completed | 加密回填、资金对账回填、冗余索引清理、软删释放唯一键与日志安全批。                                           |
| [易支付退款与渠道多实例](completed/epay-refund-and-multi-instance-2026-12-09.md)                                          | completed | 易支付/GorixPay 原路退款 V1+V2、泛化网关分发、按 binding 支持多套上游配置。                                  |
| [支付渠道对账与手续费净收入](completed/finance-channel-reconciliation-2026-12-11.md)                                      | completed | 渠道结算单导入、三向比对、手续费解析与净收入报表、资金流水不可改删拦截。                                     |
| [开放 API（Open API v2）](completed/open-api-2026-08-24.md)                                                               | completed | API Key 认证、open 网关中间件、Open 控制器与三端配置管理界面。                                               |
| [购物车展示方式与商品描述](completed/product-cart-display-mode-and-description-2026-10-15.md)                             | completed | 选购页列表式/卡片式切换与商品描述自动生成，管理端双模式编辑。                                                |
| [商品分类层级与登录注册导向修复](completed/product-category-hierarchy-and-console-routing-fix-2026-10-05.md)              | completed | 一/二/三级分类显式分层、同类型一级菜单不再并项、官网登录注册导向修复。                                       |
| [商品描述同步上游](completed/product-description-upstream-sync-2026-10-22.md)                                             | completed | 单商品同步、二级/三级分组批量同步与定时自动同步，含同步设置弹窗。                                            |
| [官网 SEO 正文快照加厚与结构精简](completed/seo-content-snapshot-2026-12-11.md)                                           | completed | 正文快照补全商品描述 HTML 与目录页内链，爬虫与无 JS 用户可直接读取完整内容。                                 |
| [服务列表多 IP 展示](completed/service-list-multi-ip-2026-12-12.md)                                                       | completed | 列表层补 assigned_ips 与主 IP 旁 +N 入口，过滤非 IP 备注并去重。                                             |
| [第三方登录与 GorixPay 提示](completed/social-login-and-gorixpay-notice-2026-12-10.md)                                    | completed | 配置驱动的第三方登录（OIDC 与任意 OAuth2）、social 插件域与用户社交绑定。                                    |
| [工单预回复](completed/ticket-pre-reply-2026-08-23.md)                                                                    | completed | 用户建单后以配置管理员名义自动回复，管理端预回复设置页与独立权限。                                           |
| [工单上游传递日志与自动转发排查](completed/ticket-upstream-delivery-logs-and-auto-delivery-troubleshooting-2026-08-20.md) | completed | 工单上游转发事件日志、管理端状态展示与自动转发未触发原因排查。                                               |
| [代码注释与 code-group 标签翻译](completed/translated-code-comments-and-code-group-labels-2026-11-28.md)                  | completed | 注释与 code-group 标签可翻译，命令/路径/配置键逐字保留，门禁与 verify 口径统一。                             |
| [魔方财务对接链路打通](completed/zjmf-upstream-integration-2026-09-15.md)                                                 | completed | 上游 API 自助凭据入口、provision/default 全 func 分发、ZJMF 协议固定 200 兜底。                              |

## 技术债（tech-debt/）

| 计划                                                                                   | 状态      | 简介                                                                                          |
| -------------------------------------------------------------------------------------- | --------- | --------------------------------------------------------------------------------------------- |
| [AI 助手与 AI 导购](tech-debt/ai-assistant-2026-10-26.md)                              | tech-debt | 网页端 AI 助手已整体退役，改由用户自有 harness + AI Skill 说明书 + 开放接口密钥承接；表保留。 |
| [日志归档系统可靠性重构方案](tech-debt/log-archive-reliability-refactor-2026-08-01.md) | tech-debt | 日志真源收敛、两阶段归档、冷热检索与上线验收；不在当前迭代排期，保留决策依据。                |
| [上游目录库存字段不可信](tech-debt/upstream-catalog-stock-unreliable-2026-08-26.md)    | tech-debt | 上游目录接口库存字段不可信的实测记录；属开源初始提交遗留，只记录未修复。                      |

## 模板

新计划必须采用 [执行计划模板](../templates/exec-plan.md) 的最小结构。
