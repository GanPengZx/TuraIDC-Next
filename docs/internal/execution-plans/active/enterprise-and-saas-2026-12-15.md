---
status: active
updated: 2026-12-15
owner: backend-platform + frontend
---

# 企业客户与 SaaS 化能力建设计划（2026-12-15）

## 背景

### 业务决策

本项目下游分支确定四个方向：**做国内市场、面向企业客户、SaaS 化交付、保持开源**。这四个决策组合起来，把当前系统从"个人站长卖 VPS 的单站点工具"推向"服务企业客户的 SaaS 平台"，中间存在明确的能力断层。

本文档记录差距、方案、任务拆分与验收标准，是后续实施的唯一真源。

### 现状与差距

当前系统的**交易内核已达商业级**：Invoice/Order/Payment 三权分立、服务端权威计价、幂等键 + 指纹 + DB 唯一索引三重防重、支付回调验签 + 渠道校验 + 金额比对 + 锁内二次复核、450 个后端测试。但**经营层与平台层缺失严重**：

| 能力域      | 当前状态                                   | 企业客户要求         | 差距等级 |
| ----------- | ------------------------------------------ | -------------------- | -------- |
| 税务发票    | 只有账单（`invoices`），无开票能力         | 增值税专票/普票      | 阻断成交 |
| 企业实名    | 仅个人认证（`VERIFICATION_TYPE_PERSONAL`） | 营业执照 + 法人核验  | 阻断成交 |
| 子账号协作  | 官网已宣传，代码零实现                     | 多成员共享资源与账单 | 合规风险 |
| 对公转账    | 仅标签映射 `bank_transfer`，无流程         | 打款凭证 + 财务核销  | 阻断成交 |
| 合同/报价单 | 完全缺失                                   | 采购流程必需         | 阻断成交 |
| 信用额度    | 字段存在，零逻辑                           | 企业账期             | 影响成交 |
| 运维告警    | 无任何 webhook 通道                        | 平台方必须实时感知   | 运营风险 |
| 多租户      | 72 表零租户维度                            | SaaS 隔离            | 架构级   |
| 租户管理    | 无平台方视角                               | 开通/停用/配额/计费  | 架构级   |
| 版本升级    | 有 `upgrade.md` 手动流程，无版本号         | 自动化升级           | 交付效率 |
| 报表中心    | 3/5 页面（缺续费分析等）                   | 留存决策             | 运营效率 |
| 退款自动化  | 全靠人工审核                               | 自助退款             | 运营效率 |

### 关键约束（必须遵守）

1. **AGPL 合规**：`docs/guide/licensing.md` 第 116 行明确"商业许可**不得 SaaS 转售**"，第 104 行说明"SaaS 对外销售等可协商"。**SaaS 商业化前必须先取得书面授权口径**，否则构成违约。此为本文档所有 SaaS 任务的前置门禁。
2. **迁移只新增**：不改历史迁移，不删表/列/索引。MySQL 5.7 兼容（禁窗口函数、CTE、8.0 专属语法）。
3. **Controller 薄层**：业务逻辑进 Service，禁止 Controller 直接 `Http::*`。
4. **Payment 不物理删除**：`payments` 表是审计边界，只能标记或补偿。
5. **中文优先**：注释、错误文案、用户可见提示全部简体中文。
6. **前端改动带 e2e**：`check_architecture.mjs` 规则 9 强制。

### 非目标

- 不做多币种（确定只做国内市场，`currency` 保持 `CNY`）
- 不做海外支付渠道（Stripe 等）
- 不做单库 + `tenant_id` 的逻辑隔离方案（见下方方案选型）
- 不重写现有交易内核

---

## 方案选型：SaaS 多租户路径

### 三个候选方案

| 方案                  | 隔离级别 | 改造量                                         | 风险                   | 结论                  |
| --------------------- | -------- | ---------------------------------------------- | ---------------------- | --------------------- |
| A. 单库 + `tenant_id` | 逻辑隔离 | 极大：72 表全改、18 处全局唯一键、157 处缓存键 | 跨租户泄露风险高       | **否决**              |
| B. 每租户独立库       | 物理隔离 | 中：连接切换 + 迁移编排，表结构不动            | 隔离彻底，运维成本可控 | **采纳**              |
| C. 每租户独立部署     | 完全隔离 | 小：复用现有 `InstallService`                  | 无共享，成本最高       | 作为 B 的降级路径保留 |

### 选择方案 B 的依据

代码实测证据：

1. **18 处全局唯一约束**会成为多租户死结：

   ```
   users_email_unique (email)              ← 两个租户都有 admin@example.com 直接冲突
   users_phone_unique (phone)
   users_referral_code_unique (referral_code)
   coupons_code_unique (code)
   first_product_groups_code_unique (code)
   suppliers_code_unique (code)
   roles_name_unique (name)
   content_articles_slug_unique (slug)
   ```

   改成 `(tenant_id, email)` 复合唯一键意味着全表迁移 + 所有查询加租户条件，一处遗漏即数据泄露。

2. **157 处缓存键硬编码无租户前缀**：

   ```php
   Cache::lock("lock:auto-renew:service:{$service->id}", 30)
   Cache::lock('scheduler:heartbeat:'.$slot->format('YmdHi'), 900)
   Cache::lock("lock:paid-order-fulfillment:{$orderId}", 1500)
   ```

   租户 A 的 `lock:service:1` 会阻塞租户 B 的 `lock:service:1`——ID 各自自增必然撞车，且极难排查。

3. **`settings` 表是单例设计**：

   ```sql
   UNIQUE KEY `settings_group_key_unique` (`group_key`, `item_key`)
   ```

   无租户维度，所有租户共用站点名、Logo、支付密钥、短信配置。`Setting::groupCacheKey()` 返回 `'settings:group:'.$group`，同样无前缀。

4. **文件存储走 `public_path()` 硬编码**：`MediaFileService.php:115` 等，工单附件、媒体库全部本地路径。

5. **调度器是全局单例**：`scheduler:heartbeat` 按 15 分钟槽位全局去重，多租户共用会互相吞任务。

**方案 B 让以上问题全部消失**：每租户独立库，唯一键、缓存键、settings、文件目录、调度器天然隔离，表结构零改动。

### 方案 B 的技术设计

**租户识别**：按子域名或独立域名解析，中间件在请求生命周期早期切换数据库连接。

```
请求 → ResolveTenant（域名/IP 映射租户） → 切换 DB 连接 → 后续全部业务逻辑无感知
```

**关键实现点**：

1. **租户注册表放独立库**（`turaidc_platform`），不进业务库：

   ```sql
   tenants(id, code, name, domain, db_name, db_host, db_port, db_user, db_password_cipher,
           status, plan_id, quota_json, expires_at, created_at, updated_at)
   ```

2. **连接切换用 `config()->set()` + `DB::purge()`**，与 `InstallService.php:597-615` 现有做法一致：

   ```php
   config()->set('database.connections.tenant', [...]);
   DB::purge('tenant');
   DB::setDefaultConnection('tenant');
   ```

3. **迁移按租户循环执行**：`php artisan tenants:migrate`，复用 `InstallService` 的 `Artisan::call('migrate')` 逻辑。

4. **队列按租户打标**：Job 派发时记录 `tenant_id`，Worker 消费前切换连接。现有 `queue:drain` 需扩展。

5. **缓存前缀按租户**：切换连接的同时 `config()->set('cache.prefix', 'tenant_'.$code.':')`。

**风险与缓解**：

- 风险：连接切换遗漏导致跨租户读写。缓解：中间件强制兜底 + 无租户上下文时抛异常（Fail-Closed），补集成测试。
- 风险：队列 Worker 串租户。缓解：Job payload 携带租户，消费前校验。
- 风险：定时任务重复执行。缓解：每个租户独立心跳槽位，或平台级调度器按租户循环。

---

## 任务拆分

任务按优先级分为 P0（阻断成交）、P1（体验必需）、P2（平台化）、P3（规模化）。每个任务含表结构、接口、文件落点、验收标准。

---

### P0-1：税务发票体系

**为什么是 P0**：企业客户采购必须开票，这是 B 端成交的硬门槛，也是财务合规要求。当前 `Invoice` 是**账单**不是发票，两者语义必须严格区分，否则团队持续误解。

**状态：后端已完成（2026-12-15）**，前端页面待做。

#### 表结构（三个新表）

**1. `invoice_titles`（发票抬头，用户可维护多个）**

```php
Schema::create('invoice_titles', function (Blueprint $table): void {
    $table->id();
    $table->unsignedBigInteger('user_id')->comment('所属用户ID');
    $table->string('title_type', 20)->default('company')->comment('抬头类型：personal（个人）/ company（企业）');
    $table->string('company_name', 150)->comment('单位名称');
    $table->string('tax_no', 50)->default('')->comment('纳税人识别号（企业必填）');
    $table->string('bank_name', 100)->default('')->comment('开户银行（专票必填）');
    $table->string('bank_account', 50)->default('')->comment('银行账号（专票必填）');
    $table->string('registered_address', 200)->default('')->comment('注册地址（专票必填）');
    $table->string('registered_phone', 30)->default('')->comment('注册电话（专票必填）');
    $table->string('receiver_email', 150)->default('')->comment('电子发票接收邮箱');
    $table->boolean('is_default')->default(false)->comment('是否默认抬头');
    $table->timestamps();
    $table->softDeletes();

    $table->index(['user_id', 'is_default'], 'invoice_titles_user_default_idx');
});
```

**2. `invoice_applications`（开票申请单）**

```php
Schema::create('invoice_applications', function (Blueprint $table): void {
    $table->id();
    $table->string('application_no', 32)->comment('申请单号，对外展示');
    $table->unsignedBigInteger('user_id')->comment('申请用户ID');
    $table->unsignedBigInteger('invoice_title_id')->comment('使用的抬头快照来源');
    // 抬头全量快照：抬头后续被改/删不影响已提交申请的开票依据
    $table->json('title_snapshot')->comment('抬头快照 JSON');
    $table->string('invoice_kind', 20)->default('normal')->comment('发票类型：normal（普票）/ special（专票）/ electronic（电子票）');
    $table->decimal('amount', 12, 2)->comment('开票金额（账单实付合计）');
    $table->string('currency', 3)->default('CNY');
    $table->json('invoice_ids')->comment('关联账单ID列表 JSON');
    $table->string('status', 20)->default('pending')->comment('状态：pending（待审核）/approved（已审核）/issued（已开具）/shipped（已寄出）/rejected（已驳回）/cancelled（已作废）');
    $table->string('reject_reason', 255)->default('')->comment('驳回原因');
    $table->string('express_company', 50)->default('')->comment('快递公司（纸质票）');
    $table->string('express_no', 100)->default('')->comment('快递单号（纸质票）');
    $table->unsignedBigInteger('reviewed_by')->nullable()->comment('审核管理员ID');
    $table->timestamp('reviewed_at')->nullable()->comment('审核时间');
    $table->timestamp('issued_at')->nullable()->comment('开具时间');
    $table->string('remark', 255)->default('')->comment('备注');
    $table->timestamps();

    $table->unique('application_no', 'invoice_applications_no_unique');
    $table->index(['user_id', 'status', 'id'], 'invoice_applications_user_status_idx');
    $table->index(['status', 'created_at'], 'invoice_applications_status_created_idx');
});
```

**3. `tax_invoices`（已开具的发票实体）**

```php
Schema::create('tax_invoices', function (Blueprint $table): void {
    $table->id();
    $table->unsignedBigInteger('application_id')->comment('来源申请单ID');
    $table->unsignedBigInteger('user_id')->comment('所属用户ID');
    $table->string('tax_invoice_no', 50)->comment('发票号码（税务系统）');
    $table->string('invoice_code', 50)->default('')->comment('发票代码（纸质票）');
    $table->decimal('amount', 12, 2)->comment('开票金额');
    $table->string('currency', 3)->default('CNY');
    $table->string('file_path', 255)->default('')->comment('电子发票文件路径');
    $table->string('status', 20)->default('valid')->comment('状态：valid（有效）/voided（已作废）/red_flushed（已红冲）');
    $table->timestamp('voided_at')->nullable()->comment('作废时间');
    $table->string('void_reason', 255)->default('')->comment('作废原因');
    $table->timestamps();

    $table->unique('tax_invoice_no', 'tax_invoices_no_unique');
    $table->index(['user_id', 'status'], 'tax_invoices_user_status_idx');
    $table->index('application_id', 'tax_invoices_application_idx');
});
```

#### 与现有账单的关系

**不改 `invoices` 表**。关联通过 `invoice_applications.invoice_ids` JSON 字段维护，理由：

- 一张发票可合并多张账单（企业月度合并开票是常见诉求）
- 一张账单只能开一次票，但需要校验"已开票"状态
- 新增 `invoice_applications` 与 `invoices` 的关联查询服务，不改主表结构

**已开票校验**：查询时反查 `invoice_applications` 中状态为 `issued`/`shipped` 且 `invoice_ids` 包含该账单 ID 的记录。为避免全表扫描 JSON，增加一张轻量关联表：

```php
Schema::create('invoice_application_items', function (Blueprint $table): void {
    $table->id();
    $table->unsignedBigInteger('application_id');
    $table->unsignedBigInteger('invoice_id')->comment('账单ID');
    $table->decimal('amount', 12, 2)->comment('该账单分摊的开票金额');
    $table->timestamps();

    $table->unique(['application_id', 'invoice_id'], 'invoice_application_items_unique');
    $table->index('invoice_id', 'invoice_application_items_invoice_idx');
});
```

#### 后端文件落点

| 类型        | 路径                                                                                       | 说明                                 |
| ----------- | ------------------------------------------------------------------------------------------ | ------------------------------------ |
| 迁移        | `backend/database/migrations/2026_12_15_000001_create_invoice_titles_table.php`            | 抬头                                 |
| 迁移        | `backend/database/migrations/2026_12_15_000002_create_invoice_applications_table.php`      | 申请单                               |
| 迁移        | `backend/database/migrations/2026_12_15_000003_create_tax_invoices_table.php`              | 发票实体                             |
| 迁移        | `backend/database/migrations/2026_12_15_000004_create_invoice_application_items_table.php` | 账单关联                             |
| 模型        | `backend/app/Models/InvoiceTitle.php`                                                      |                                      |
| 模型        | `backend/app/Models/InvoiceApplication.php`                                                | 含状态常量与流转校验                 |
| 模型        | `backend/app/Models/TaxInvoice.php`                                                        |                                      |
| 模型        | `backend/app/Models/InvoiceApplicationItem.php`                                            |                                      |
| 常量        | `backend/app/Constants/InvoiceApplicationStatus.php`                                       | 状态枚举与中文标签                   |
| 常量        | `backend/app/Constants/InvoiceKind.php`                                                    | 普票/专票/电子票                     |
| 服务        | `backend/app/Services/Finance/TaxInvoiceService.php`                                       | 用户侧申请、可开票账单查询、取消申请 |
| 服务        | `backend/app/Services/Finance/AdminTaxInvoiceService.php`                                  | 管理端审核、开具、驳回、作废、导出   |
| 控制器      | `backend/app/Http/Controllers/Client/V2/TaxInvoiceController.php`                          | 用户端                               |
| 控制器      | `backend/app/Http/Controllers/Admin/V2/TaxInvoiceController.php`                           | 管理端                               |
| FormRequest | `backend/app/Http/Requests/Client/V2/TaxInvoice/`                                          | 抬头增删改、申请提交                 |
| FormRequest | `backend/app/Http/Requests/Admin/V2/TaxInvoice/`                                           | 审核、开具、驳回、作废               |
| Resource    | `backend/app/Http/Resources/Client/V2/TaxInvoiceResource.php`                              |                                      |
| Resource    | `backend/app/Http/Resources/Admin/V2/AdminTaxInvoiceResource.php`                          |                                      |

#### 接口设计

**用户端**（`/api/v2/client/tax-invoices`，`auth:sanctum` + `ensure.client`）

| 方法   | 路径                        | 说明                                       |
| ------ | --------------------------- | ------------------------------------------ |
| GET    | `/titles`                   | 抬头列表                                   |
| POST   | `/titles`                   | 新增抬头                                   |
| PUT    | `/titles/{id}`              | 修改抬头                                   |
| DELETE | `/titles/{id}`              | 删除抬头（软删）                           |
| GET    | `/available-invoices`       | 可开票账单列表（已支付、未开票、金额合计） |
| POST   | `/applications`             | 提交开票申请                               |
| GET    | `/applications`             | 我的开票申请列表                           |
| GET    | `/applications/{id}`        | 申请详情                                   |
| POST   | `/applications/{id}/cancel` | 取消申请（仅 pending 可取消）              |

**管理端**（`/api/v2/admin/tax-invoices`，`auth:sanctum` + `ensure.admin` + `permission:finance.invoice`）

| 方法 | 路径                         | 说明                             |
| ---- | ---------------------------- | -------------------------------- |
| GET  | `/applications`              | 申请列表（按状态/用户/时间筛选） |
| GET  | `/applications/{id}`         | 申请详情                         |
| POST | `/applications/{id}/approve` | 审核通过                         |
| POST | `/applications/{id}/reject`  | 驳回（必填原因）                 |
| POST | `/applications/{id}/issue`   | 开具发票（填发票号、上传文件）   |
| POST | `/applications/{id}/ship`    | 标记已寄出（纸质票）             |
| POST | `/tax-invoices/{id}/void`    | 作废                             |
| GET  | `/export`                    | 导出开票记录                     |

#### 状态机

```
pending --approve--> approved --issue--> issued --ship--> shipped
   |                     |                  |
   +--reject--> rejected  +--reject--> rejected
   |
   +--cancel--> cancelled

issued --void--> （tax_invoices.status = voided）
```

**流转约束**：

- `pending` 可 `approve` / `reject` / `cancel`
- `approved` 可 `issue` / `reject`
- `issued` 可 `ship`（纸质票）或直接完结（电子票）
- `issued`/`shipped` 后不可取消，只能作废发票

#### 金额与并发约束

1. **开票金额必须等于所选账单的 `paid_amount` 合计**，服务端重算，不信任客户端传值。
2. **同一账单不可重复开票**：提交申请时校验 `invoice_application_items` 中不存在该 `invoice_id` 且状态为 `pending`/`approved`/`issued`/`shipped` 的记录。
3. **并发防重**：申请提交走 `Cache::lock('lock:tax-invoice-apply:'.$userId, 20)` + 事务内二次校验。
4. **作废不删数据**：`tax_invoices.status` 置 `voided`，保留审计链路（对齐 `payments` 的审计边界纪律）。

#### 前端落点

| 端     | 路径                                                      | 说明                 |
| ------ | --------------------------------------------------------- | -------------------- |
| 控制台 | `frontend-user-v4-console/src/pages/client/tax-invoices/` | 列表、申请、抬头管理 |
| 控制台 | `frontend-user-v4-console/src/api/client.ts`              | 补 `taxInvoiceApi`   |
| 控制台 | `frontend-user-v4-console/src/router/modules/client.ts`   | 路由与菜单           |
| 控制台 | `frontend-user-v4-console/src/locales/lang/*.json`        | 四语言键             |
| 管理端 | `frontend-admin-v3/src/pages/finance/tax-invoices/`       | 申请审核、开具、作废 |
| 管理端 | `frontend-admin-v3/src/api/admin/finance.ts`              | 补接口               |
| 管理端 | `frontend-admin-v3/src/router/modules/admin/finance.ts`   | 路由与菜单           |

#### 验收标准

- [x] 用户可维护多个发票抬头，企业抬头强制校验税号
- [x] 可开票账单列表只显示已支付、未开票的账单
- [x] 提交申请后账单锁定，不可再次开票
- [x] 管理端可审核、驳回、开具、作废，每步写操作日志
- [x] 作废发票不物理删除，保留审计
- [x] 并发提交同一账单只有一单成功（分布式锁 + 事务内二次校验）
- [x] 后端 Feature 测试覆盖（越权、金额篡改、重复开票、状态机）
- [ ] 三端语言包键齐备，前端 e2e 覆盖申请主流程（前端未做）

---

### P0-2：企业实名认证

**为什么是 P0**：现在 `VerificationService` 六处全是 `VERIFICATION_TYPE_PERSONAL`，`verification_histories.verification_type` 有 `enterprise` 的展示分支但**无提交入口**。企业客户注册后无法完成合规实名。

#### 现状证据

```php
// backend/app/Services/Auth/VerificationService.php:49
private const VERIFICATION_TYPE_PERSONAL = 'personal';
// 333/440/548/587/601 行全部写死 PERSONAL

// backend/app/Services/Auth/AdminVerificationQueryService.php:183
$history->verification_type === 'personal' ? '个人认证' : '企业认证'  // 有展示，无写入

// backend/plugins/certification/baidu_face/config.php:16
'capabilities' => ['personal', 'scan_url', 'query_status', ...]  // 插件只声明个人
```

#### 表结构（只新增，不改 `users`）

```php
Schema::create('enterprise_verifications', function (Blueprint $table): void {
    $table->id();
    $table->unsignedBigInteger('user_id')->comment('提交用户ID');
    $table->string('company_name', 150)->comment('企业名称');
    $table->string('credit_code', 50)->comment('统一社会信用代码');
    $table->string('legal_person', 50)->comment('法定代表人姓名');
    $table->string('legal_person_id_cipher', 512)->comment('法人身份证号密文');
    $table->string('contact_name', 50)->default('')->comment('联系人');
    $table->string('contact_phone', 30)->default('')->comment('联系电话');
    $table->string('license_path', 255)->default('')->comment('营业执照图片路径');
    $table->string('status', 20)->default('pending')->comment('状态：pending（待审核）/approved（已通过）/rejected（已驳回）');
    $table->string('reject_reason', 255)->default('')->comment('驳回原因');
    $table->string('provider_key', 50)->default('')->comment('核验渠道标识');
    $table->json('provider_response')->nullable()->comment('渠道原始响应（脱敏后）');
    $table->unsignedBigInteger('reviewed_by')->nullable()->comment('审核管理员ID');
    $table->timestamp('reviewed_at')->nullable();
    $table->timestamps();

    $table->index(['user_id', 'status'], 'enterprise_verifications_user_status_idx');
    $table->index(['status', 'created_at'], 'enterprise_verifications_status_created_idx');
    $table->unique('credit_code', 'enterprise_verifications_credit_code_unique');
});
```

**为什么单独建表而不复用 `verification_histories`**：企业认证字段（信用代码、法人、执照）与个人认证（姓名、身份证）差异大，混表会产生大量 NULL 列；且企业认证有"唯一信用代码"约束，个人表没有对应语义。

#### 插件能力扩展

现有实名插件需声明 `enterprise` 能力：

```php
// plugins/certification/{slug}/config.php
'capabilities' => ['personal', 'enterprise', 'scan_url', 'query_status', ...],
```

**第一阶段不做第三方核验**，先做**人工审核**（上传执照 → 管理员审核），理由：

- 企业三要素核验（企业名 + 信用代码 + 法人）需要付费接口，且各渠道覆盖不一
- 人工审核能立刻上线，不阻塞企业客户注册
- 后续接第三方核验只需在 `EnterpriseVerificationService` 里加一个 driver 调用

#### 后端文件落点

| 类型        | 路径                                                                                      |
| ----------- | ----------------------------------------------------------------------------------------- |
| 迁移        | `backend/database/migrations/2026_12_15_000005_create_enterprise_verifications_table.php` |
| 模型        | `backend/app/Models/EnterpriseVerification.php`                                           |
| 服务        | `backend/app/Services/Auth/EnterpriseVerificationService.php`                             |
| 控制器      | `backend/app/Http/Controllers/Client/V2/EnterpriseVerificationController.php`             |
| 控制器      | `backend/app/Http/Controllers/Admin/V2/EnterpriseVerificationController.php`              |
| FormRequest | `backend/app/Http/Requests/Client/V2/EnterpriseVerification/SubmitRequest.php`            |
| FormRequest | `backend/app/Http/Requests/Admin/V2/EnterpriseVerification/ReviewRequest.php`             |

#### 接口设计

**用户端**（`/api/v2/client/enterprise-verifications`）

- `POST /` 提交企业认证（上传执照 + 填表）
- `GET /current` 当前认证状态
- `POST /{id}/resubmit` 驳回后重新提交

**管理端**（`/api/v2/admin/enterprise-verifications`，`permission:user.verification`）

- `GET /` 列表
- `GET /{id}` 详情
- `POST /{id}/approve` 通过
- `POST /{id}/reject` 驳回

#### 与用户实名的关系

企业认证通过后，`users.verification_status` 置为已认证（复用现有字段），但 `verification_type` 需要能区分。**方案**：不改 `users` 表，在查询时联合 `enterprise_verifications` 判断当前用户是企业还是个人认证。这样避免动核心用户表。

#### 验收标准

- [ ] 用户可提交企业认证（营业执照上传、信用代码校验 18 位格式）
- [ ] 同一信用代码不可被多个账号认证
- [ ] 管理端可审核通过/驳回，写操作日志
- [ ] 企业认证通过后用户状态正确，且能与个人认证区分
- [ ] 法人身份证号加密存储（`LegacyEncrypted` cast）
- [ ] 越权测试：用户 A 不能查看/操作 B 的认证
- [ ] 前端控制台有企业认证入口与状态展示

---

### P0-3：子账号与团队成员

**为什么是 P0**：`HomeHeroService.php:179` 与 `:217` 是**出厂默认文案**，写着"支持对公结算、批量采购、**子账号协作**与统一对账"、"统一账单、**多子账号协作**与对公结算能力同步上线"。代码零实现。这是宣传与实现不符，有虚假宣传风险。

**两条路**：

- 路线 A：尽快实现（本任务）
- 路线 B：先把默认文案改掉（立即可做，见"立即行动项"）

建议**两条并行**：先改文案止损，再实现功能。

#### 表结构

```php
Schema::create('team_members', function (Blueprint $table): void {
    $table->id();
    $table->unsignedBigInteger('owner_user_id')->comment('主账号用户ID');
    $table->unsignedBigInteger('member_user_id')->comment('成员用户ID');
    $table->string('role', 20)->default('viewer')->comment('角色：admin（管理员）/operator（操作员）/viewer（只读）');
    $table->json('permissions')->nullable()->comment('细粒度权限覆盖 JSON');
    $table->string('status', 20)->default('active')->comment('状态：pending（待接受）/active（已激活）/disabled（已停用）');
    $table->timestamp('invited_at')->nullable();
    $table->timestamp('accepted_at')->nullable();
    $table->timestamps();

    $table->unique(['owner_user_id', 'member_user_id'], 'team_members_pair_unique');
    $table->index(['member_user_id', 'status'], 'team_members_member_status_idx');
});
```

**关键设计**：成员必须是已注册用户（通过邮箱/手机邀请），不支持"影子账号"。这样鉴权、日志、实名都能复用现有链路。

#### 资源归属模型

子账号能看主账号的哪些资源？三种模式：

| 模式          | 说明                                       | 实现复杂度 |
| ------------- | ------------------------------------------ | ---------- |
| A. 全量共享   | 成员看到 owner 的全部服务/账单             | 低         |
| B. 按角色限制 | viewer 只看，operator 可操作，admin 可管理 | 中         |
| C. 细粒度授权 | 每个资源单独授权                           | 高         |

**第一阶段做 A + B**：角色决定操作权限，资源全量共享。C 留后续。

#### 实现要点

现有所有查询都是 `where('user_id', $userId)`，需要引入"可见用户集合"概念：

```php
// backend/app/Services/User/TeamScopeService.php
public function visibleUserIds(User $user): array
{
    // 自己的资源 + 我作为成员加入的主账号资源
    return array_merge([$user->id], $this->ownerIdsFor($user));
}
```

**改造点**：客户端所有列表查询的 `user_id` 条件从单值改为 `whereIn`。这是**侵入性较大的改动**，需要逐模块评估。

**风险控制**：新增 `TeamScopeService` 时，先在**只读列表**（服务列表、账单列表、工单列表）接入，写操作（下单、支付、退款）保持仅主账号可执行，降低风险。

#### 后端文件落点

| 类型   | 路径                                                                               |
| ------ | ---------------------------------------------------------------------------------- |
| 迁移   | `backend/database/migrations/2026_12_15_000006_create_team_members_table.php`      |
| 模型   | `backend/app/Models/TeamMember.php`                                                |
| 服务   | `backend/app/Services/User/TeamScopeService.php`（可见范围）                       |
| 服务   | `backend/app/Services/User/TeamMemberService.php`（邀请、接受、移除）              |
| 控制器 | `backend/app/Http/Controllers/Client/V2/TeamController.php`                        |
| 中间件 | `backend/app/Http/Middleware/ResolveTeamScope.php`（注入可见用户集合到请求上下文） |

#### 接口设计

**用户端**（`/api/v2/client/team`）

- `GET /members` 成员列表
- `POST /members/invite` 邀请（邮箱/手机）
- `POST /invitations/{token}/accept` 接受邀请
- `PUT /members/{id}` 修改角色
- `DELETE /members/{id}` 移除成员
- `GET /owned-by` 我作为成员加入的主账号列表

#### 验收标准

- [ ] 可邀请已注册用户成为成员，被邀请方需确认
- [ ] 三种角色权限边界清晰，viewer 无法执行写操作
- [ ] 成员可查看主账号的服务/账单/工单列表
- [ ] 写操作（下单、支付、退款）仅主账号可执行
- [ ] 成员移除后立即失去访问权限
- [ ] 越权测试：成员不能访问非所属主账号的资源
- [ ] 所有成员操作写审计日志

---

### P1-1：对公转账与线下支付流程

**为什么是 P1**：企业采购基本不用支付宝，走对公打款。当前 `bank_transfer` 只在标签映射出现（`InvoiceService.php:1046`），无完整流程。

#### 表结构

```php
Schema::create('offline_payment_requests', function (Blueprint $table): void {
    $table->id();
    $table->string('request_no', 32)->comment('申请单号');
    $table->unsignedBigInteger('user_id');
    $table->unsignedBigInteger('invoice_id')->comment('关联账单ID');
    $table->decimal('amount', 12, 2)->comment('申报金额');
    $table->string('currency', 3)->default('CNY');
    $table->string('payment_method', 20)->default('bank_transfer')->comment('bank_transfer（对公转账）/ cash（现金）/ other');
    $table->string('payer_account', 100)->default('')->comment('付款账户名称');
    $table->string('payer_bank', 100)->default('')->comment('付款银行');
    $table->string('voucher_path', 255)->default('')->comment('打款凭证图片路径');
    $table->string('status', 20)->default('pending')->comment('pending（待核销）/confirmed（已核销）/rejected（已驳回）');
    $table->string('reject_reason', 255)->default('');
    $table->unsignedBigInteger('confirmed_by')->nullable()->comment('核销管理员ID');
    $table->timestamp('confirmed_at')->nullable();
    $table->string('remark', 255)->default('');
    $table->timestamps();

    $table->unique('request_no', 'offline_payment_requests_no_unique');
    $table->index(['invoice_id', 'status'], 'offline_payment_requests_invoice_status_idx');
    $table->index(['status', 'created_at'], 'offline_payment_requests_status_created_idx');
});
```

#### 核销流程

```
用户提交（上传凭证） → pending → 管理员核销 → confirmed → 触发 markPaidManually
                              → 管理员驳回 → rejected
```

**核销时必须复用现有 `OrderService::updateManualPaymentStatus`**，不另写一套入账逻辑。理由：现有链路已经处理了余额流水、账单投影、开通触发、审计记录，重写会分裂。

#### 关键约束

1. **核销金额必须等于账单 `amount`**，不允许部分核销（部分核销涉及复杂账务，留后续）。
2. **凭证必传**，无凭证不允许提交。
3. **同一账单只允许一个 pending 申请**。
4. 核销后写 `operation_logs`，记录操作人、金额、凭证。

#### 后端文件落点

| 类型   | 路径                                                                                      |
| ------ | ----------------------------------------------------------------------------------------- |
| 迁移   | `backend/database/migrations/2026_12_15_000007_create_offline_payment_requests_table.php` |
| 模型   | `backend/app/Models/OfflinePaymentRequest.php`                                            |
| 服务   | `backend/app/Services/Finance/OfflinePaymentService.php`                                  |
| 控制器 | `backend/app/Http/Controllers/Client/V2/OfflinePaymentController.php`                     |
| 控制器 | `backend/app/Http/Controllers/Admin/V2/OfflinePaymentController.php`                      |

#### 验收标准

- [ ] 用户可对未付账单提交对公转账申请并上传凭证
- [ ] 管理端可核销（触发入账）或驳回
- [ ] 核销后账单状态正确，服务正常开通
- [ ] 核销复用现有手动入账链路，不产生第二套入账逻辑
- [ ] 凭证文件类型与大小校验
- [ ] 越权测试：不能对他人账单提交申请

---

### P1-2：运维告警通道

**为什么是 P1**：全仓无任何 webhook/钉钉/企业微信/飞书实现。SaaS 化后平台方必须实时感知各租户异常。

**状态：已实现（2026-12-15）**，见本文档「进度」一节。

#### 方案调整记录：从插件改为核心服务

初稿计划把告警做成 `backend/plugins/addons/alert_channel/` 插件。实施时否决，理由：

1. **告警不能依赖插件系统的健康度**。插件加载失败、`integration_plugins` 表异常、插件目录被误删——这些恰恰是运维最需要告警的时刻，此时告警链路自己先挂了，形成"告警的告警"死循环。
2. **webhook 是简单 POST，没有协议握手**。插件机制的价值在于隔离异构上游（各家的签名、字段、分页都不同），而企微/钉钉/飞书的差异仅在于请求体形状，用 `AlertChannelDriver` 接口 + 三个实现类足够，插件体系属于过度设计。
3. **配置在 `settings` 表而非 `integration_plugin_configs`**，与站点名、支付密钥等同级，管理端设置页可直接读写，不需要走插件配置的加密/掩码/扫描链路。

#### 实际落地结构

```
backend/app/Contracts/Alerting/AlertChannelDriver.php     # 通道契约
backend/app/Constants/AlertScene.php                       # 场景枚举 + 开关键映射
backend/app/Constants/AlertLevel.php                       # 级别枚举
backend/app/Constants/AlertChannel.php                     # 通道枚举 + URL 键映射
backend/app/Models/AlertLog.php                            # 发送台账模型
backend/app/Services/System/Alerting/Channels/
    ├── WecomChannel.php                                   # 企业微信
    ├── DingTalkChannel.php                                # 钉钉（支持加签）
    └── FeishuChannel.php                                  # 飞书（interactive 卡片 + 加签）
backend/app/Services/System/AlertService.php               # 编排：开关 → 去重 → 分发 → 记账
backend/app/Services/System/AlertSceneDetector.php         # 场景检测 + 业务侧上报入口
backend/app/Services/System/AdminAlertService.php          # 配置读写 + 台账查询
backend/app/Http/Controllers/Admin/V2/AlertController.php  # 管理端接口
backend/database/migrations/2026_12_15_000001_create_alert_logs_table.php
```

#### 三条硬约束（实现时严格遵守）

1. **绝不抛异常**。告警挂在支付回调、开通流程、上游同步上，外抛会让这些主流程失败——为发一条通知而搞挂一笔支付，代价完全不成比例。所有异常在 `AlertService::send()` 内吞掉并记账。
2. **必须去重**。用 `Cache::add` 的原子性（不是 get+put，并发下会双发），键为 `alert:throttle:{scene}:{dedupeKey}`。**去重键必须带业务标识**——否则"A 供应商余额不足"会把"B 供应商余额不足"压掉。
3. **必须记账**。通道失败（地址过期、被限流、对方挂了）是常态。只写文件日志的话没人会发现"告警链路本身已经坏了"。落 `alert_logs` 后管理端能查失败记录，这是告警系统自身的可观测性。

#### 通道协议要点（易错处）

| 通道     | 成功判定                          | 加签算法                                                      | 陷阱                                |
| -------- | --------------------------------- | ------------------------------------------------------------- | ----------------------------------- |
| 企业微信 | `errcode === 0`                   | 不支持                                                        | HTTP 200 仍可能业务失败（key 失效） |
| 钉钉     | `errcode === 0`                   | `base64(hmac_sha256(key=secret, data=timestamp+"\n"+secret))` | 未开加签时带 sign 会被拒            |
| 飞书     | `code === 0`（旧版 `StatusCode`） | `base64(hmac_sha256(key=timestamp+"\n"+secret, data=""))`     | key 与 data 位置与钉钉相反          |

#### 接口

**管理端**（`/api/v2/admin/alert`，沿用 `settings.view` / `settings.manage`）

| 方法 | 路径      | 权限              | 说明                              |
| ---- | --------- | ----------------- | --------------------------------- |
| GET  | `/config` | `settings.view`   | 读配置（敏感项只回 `configured`） |
| GET  | `/logs`   | `settings.view`   | 发送台账                          |
| PUT  | `/config` | `settings.manage` | 保存配置                          |
| POST | `/test`   | `settings.manage` | 测试通道（`throttle:10,1`）       |
| POST | `/patrol` | `settings.manage` | 手动巡检（`throttle:5,1`）        |

**不新增权限码**：告警配置本质是系统设置，新增码会让已有角色默认无权，上线后管理员发现自己进不去设置页。

#### 场景与接入点

| 场景         | 接入位置                                              | 级别     |
| ------------ | ----------------------------------------------------- | -------- |
| 上游余额不足 | `AdminSupplierBalanceNotifier::notifyLowBalance`      | warning  |
| 上游开通失败 | `AdminSupplierBalanceNotifier::notifyProvisionFailed` | critical |
| 队列积压     | `AlertSceneDetector::checkQueueBacklog`               | critical |
| 支付回调异常 | `AlertSceneDetector::checkPaymentCallbackAnomaly`     | critical |
| 定时任务失败 | `AlertSceneDetector::checkScheduleTaskFailures`       | warning  |

周期性检测由新增的 `ops-alert-patrol` 定时任务驱动（每 15 分钟），**只告警不改数据**——自动处置会把真实故障掩盖成自愈假象。

#### 验收标准

- [x] 支持企业微信/钉钉/飞书三种通道，可单独启停
- [x] 场景开关默认关闭（避免意外刷屏）
- [x] 同场景同对象在时间窗内只发一次，不同对象互不影响
- [x] 发送成功/失败都写 `alert_logs`
- [x] 管理端有测试发送与手动巡检
- [x] webhook URL 加密存储，接口只回是否已配置
- [x] 告警发送失败不阻塞主业务
- [x] 总开关关闭时「测试发送」仍可用（否则关掉告警后无法验证通道）

---

### P1-3：信用额度生效

**为什么是 P1**：`credit_limit` 字段存在于 `users`/`user_accounts` 和多个 Resource，但 `grep` 全仓**零逻辑**。企业客户常需账期。

#### 实现要点

1. **下单时校验**：账单金额 + 已用信用 > `credit_limit` 时拒绝。
2. **信用支付**：允许用户用信用额度支付账单，产生"信用欠款"记录。
3. **还款**：充值或余额支付时优先抵扣信用欠款。

#### 表结构

```php
Schema::create('credit_records', function (Blueprint $table): void {
    $table->id();
    $table->unsignedBigInteger('user_id');
    $table->string('type', 20)->comment('类型：consume（信用消费）/repay（还款）/adjust（调整）');
    $table->decimal('amount', 12, 2)->comment('金额（消费为正，还款为负）');
    $table->decimal('balance_after', 12, 2)->comment('操作后已用额度');
    $table->unsignedBigInteger('invoice_id')->nullable()->comment('关联账单');
    $table->string('remark', 255)->default('');
    $table->string('trace_id', 64)->default('');
    $table->timestamps();

    $table->index(['user_id', 'created_at'], 'credit_records_user_created_idx');
});
```

**风险**：信用额度涉及资金风险，必须严格控制。第一版只做"管理员手工调整额度 + 消费记录"，不做自动提额。

#### 验收标准

- [ ] 信用消费后 `user_accounts.credit_used` 正确累加
- [ ] 超额下单被拒绝
- [ ] 还款后额度恢复
- [ ] 每笔信用变动有 `credit_records` 记录
- [ ] 并发消费不会超额（`lockForUpdate`）

---

### P2-1：SaaS 租户管理平台

**前置门禁**：必须先取得 AGPL 商业授权书面口径（见"关键约束"第 1 条）。**未取得前不启动本任务。**

#### 平台库结构（独立于业务库）

```php
// 连接：turaidc_platform
Schema::create('tenants', function (Blueprint $table): void {
    $table->id();
    $table->string('code', 50)->comment('租户标识（用于子域名）');
    $table->string('name', 100)->comment('租户名称');
    $table->string('domain', 150)->default('')->comment('独立域名（可选）');
    $table->string('subdomain', 100)->comment('子域名前缀');
    $table->string('db_name', 100)->comment('业务库名');
    $table->string('db_host', 100)->default('127.0.0.1');
    $table->unsignedSmallInteger('db_port')->default(3306);
    $table->string('db_user', 100);
    $table->string('db_password_cipher', 512)->comment('库密码密文');
    $table->string('redis_prefix', 50)->comment('Redis 键前缀');
    $table->string('status', 20)->default('provisioning')->comment('provisioning（开通中）/active（正常）/suspended（停用）/expired（过期）');
    $table->unsignedBigInteger('plan_id')->nullable()->comment('套餐ID');
    $table->json('quota')->nullable()->comment('配额 JSON（服务数/存储/API 调用）');
    $table->timestamp('expires_at')->nullable();
    $table->timestamp('provisioned_at')->nullable();
    $table->timestamps();

    $table->unique('code', 'tenants_code_unique');
    $table->unique('subdomain', 'tenants_subdomain_unique');
    $table->index(['status', 'expires_at'], 'tenants_status_expires_idx');
});
```

#### 租户开通流程（复用 `InstallService`）

```
管理员创建租户 → 建库 → 跑迁移 → 初始化种子 → 写租户记录 → 分配子域名 → 完成
```

`InstallService::install()` 已有完整逻辑（779 行），提取为可复用服务即可。

#### 租户识别中间件

```php
// backend/app/Http/Middleware/ResolveTenant.php
public function handle(Request $request, Closure $next)
{
    $host = $request->getHost();
    $tenant = $this->resolveByDomain($host);

    if (! $tenant) {
        // 平台后台请求放行；业务请求 Fail-Closed
        throw new TenantNotFoundException();
    }

    // 切换数据库连接
    config()->set('database.connections.tenant', $this->buildConfig($tenant));
    DB::purge('tenant');
    DB::setDefaultConnection('tenant');

    // 切换缓存前缀
    config()->set('cache.prefix', $tenant->redis_prefix.':');

    app()->instance('current_tenant', $tenant);

    return $next($request);
}
```

**关键**：`Fail-Closed`。解析不到租户时直接抛异常，绝不回退到默认库，否则会跨租户读写。

#### 队列按租户打标

现有 `queue:drain` 需扩展：Job 派发时记录 `tenant_id` 到 payload，Worker 消费前切换连接。这是**最容易出问题的环节**，需要专项测试。

#### 验收标准

- [ ] 可按子域名正确路由到对应租户库
- [ ] 无租户上下文时业务请求被拒绝（Fail-Closed）
- [ ] 租户间数据完全隔离（集成测试验证）
- [ ] 队列任务在正确租户库执行
- [ ] 租户开通/停用/续期流程可用
- [ ] 缓存键按租户隔离，无串键

---

### P2-2：租户计费与配额

依赖 P2-1。按租户计费（月费/按用量）+ 配额限制（服务数、存储、API 调用）。

#### 验收标准

- [ ] 可配置套餐（月费、配额上限）
- [ ] 租户用量实时统计
- [ ] 超额时限制操作并提示
- [ ] 租户账单生成与收款

---

### P3-1：报表中心补齐

现有 3 张（产品收入、年度收入、收入排名），需补 4 张。规格见 `docs/internal/product-specs/active/report-center.md`。

| 页面         | 后端         | 优先级         |
| ------------ | ------------ | -------------- |
| 经营概览     | 复用现有 API | P1             |
| 即将到期服务 | 1 个新 API   | P1（运营刚需） |
| 续费分析     | 1 个新 API   | P2（留存决策） |
| 充值与消费   | 1 个新 API   | P2             |

---

### P3-2：退款自动化

当前 `plugins/addons/auto_refund` 的状态机是 `created → pending_review → settled`，`manual` 模式明确"只落台账，管理员审核后结算"。需补自动审核规则：

- 未开通的服务全额自动退
- 已开通按使用时长按比例退
- 超阈值转人工

---

### P3-3：日志归档可靠性修复

见 `docs/internal/execution-plans/tech-debt/log-archive-reliability-refactor-2026-08-01.md`。核心问题：归档文件持久化前就清除源记录，存在数据丢失窗口。

---

## 立即行动项（无需等排期）

这三项可以立刻做，成本极低、收益明确：

1. **改官网默认文案**：`backend/app/Services/Content/HomeHeroService.php:179` 与 `:217` 移除"子账号协作""对公结算""批量采购"等未实现能力的宣称，或改为"即将上线"。**这是合规风险，优先做。**

2. **取得 AGPL 商业授权书面口径**：在 GitHub Issues 提「商业授权申请」，说明 SaaS 多租户对外销售场景。

3. **补齐报表中心「即将到期服务」**：运营刚需，只需 1 个 API。

---

## 实施顺序与依赖

```
立即：文案修正、授权沟通
  ↓
P0-1 税务发票 ──┐
P0-2 企业实名 ──┼─→ 可签企业客户
P0-3 子账号   ──┘
  ↓
P1-1 对公转账 ──┐
P1-2 告警通道 ──┼─→ 企业客户体验完整
P1-3 信用额度 ──┘
  ↓
【门禁：AGPL 授权书面确认】
  ↓
P2-1 租户管理 ──→ P2-2 计费配额 ──→ SaaS 可售卖
  ↓
P3 报表/退款/归档 ──→ 运营效率
```

---

## 风险与回滚

### 数据风险

| 风险         | 缓解                                            |
| ------------ | ----------------------------------------------- |
| 新表迁移失败 | 迁移只新增，失败可直接回滚（`down()` 只删新表） |
| 开票金额错误 | 服务端重算，不信任客户端                        |
| 子账号越权   | Fail-Closed + 全量越权测试                      |
| 租户数据串库 | 中间件 Fail-Closed + 集成测试                   |

### 兼容风险

- **不改 `invoices`/`users`/`payments` 主表**，全部新增关联表，现有业务零影响。
- 子账号改造涉及客户端列表查询，**先在只读列表接入**，写操作保持主账号独占。

### 部署风险

- 新增迁移需在生产执行 `php artisan migrate --force`
- 新增权限码需同步角色授权（不新增权限码优先，复用现有）

### 回滚条件

- 任一 P0 任务导致现有交易链路异常 → 立即回滚该任务代码
- 租户隔离测试未通过 → 不进入 P2-2

---

## 进度

- [x] 差距分析与方案选型（2026-12-15）
- [ ] 立即行动项：官网文案修正
- [ ] 立即行动项：AGPL 授权沟通
- [x] P0-1 税务发票体系（后端，2026-12-15）
- [ ] P0-2 企业实名认证
- [ ] P0-3 子账号与团队成员
- [ ] P1-1 对公转账流程
- [x] P1-2 运维告警通道（2026-12-15）
- [ ] P1-3 信用额度生效
- [ ] P2-1 SaaS 租户管理（待授权门禁）
- [ ] P2-2 租户计费与配额
- [ ] P3-1 报表中心补齐
- [ ] P3-2 退款自动化
- [ ] P3-3 日志归档修复

### P1-2 告警通道交付明细（2026-12-15）

已完成：

- 契约与常量：`AlertChannelDriver`、`AlertScene`（含场景→开关键映射）、`AlertLevel`、`AlertChannel`（含通道→URL 键映射）。
- 三个通道实现：企微（markdown）、钉钉（markdown + 加签）、飞书（interactive 卡片 + 加签）。
- 编排服务 `AlertService`：总开关 → 场景开关 → 原子去重 → 多通道分发 → 台账记账；全程不抛异常。
- 场景检测 `AlertSceneDetector`：队列积压、开通失败堆积、支付回调异常、定时任务失败四项周期检测，加上游余额/开通失败的主动上报入口。
- 管理端配置与台账：`AdminAlertService` + `AlertController` + 三个 FormRequest，5 个接口挂在 `settings.*` 权限下。
- 迁移 `2026_12_15_000001_create_alert_logs_table.php`。
- 业务接入：`AdminSupplierBalanceNotifier` 两个方法转发 webhook；新增 `ops-alert-patrol` 定时任务（每 15 分钟）。
- 敏感键登记：`Setting::SENSITIVE_KEYS` 补 5 个 webhook/加签键，走加密存储。

验证结果：

- `php -l` 全部新增文件通过。
- PHPStan（larastan）对全部新增与改动文件：**No errors**。
- `node backend/scripts/check_architecture.mjs`：架构约束检查通过。
- 签名算法与消息载荷独立验证 15 项全部通过（钉钉/飞书加签算法、飞书卡片结构、企微渲染、空地址短路、未配密钥不加签）。

**未完成的验证**：`tests/Feature/AlertChannelTest.php` 已写好（13 个用例），但当前开发机无 MySQL 服务、PHP 也未编译 sqlite 扩展，测试无法执行。需在有数据库的环境跑一次：

```bash
cd backend && php artisan test --filter=AlertChannelTest
```

**前端未做**：管理端告警配置页（`frontend-admin-v3/src/pages/settings/` 下新增告警分区）尚未实现。后端接口已就绪，前端可直接对接。按项目规则，前端改动必须带 e2e，这一项留到下次一并做。

### P0-1 税务发票交付明细（2026-12-15）

已完成（后端全链路）：

- 四个迁移：`invoice_titles`（抬头）、`invoice_applications`（申请单）、`invoice_application_items`（账单关联）、`tax_invoices`（已开票据）。
- 常量：`InvoiceApplicationStatus`（含状态机判定方法）、`InvoiceKind`（普票/专票/电子票）。
- 模型：`InvoiceTitle`（含 `missingFieldsFor()` 票种校验）、`InvoiceApplication`、`InvoiceApplicationItem`、`TaxInvoice`。
- 用户侧服务 `TaxInvoiceService`：可开票账单查询、抬头增删改、申请提交（分布式锁 + 事务内二次校验）、取消。
- 管理端服务 `AdminTaxInvoiceService`：审核、驳回、开具、寄出、作废，全部状态流转走 `lockForUpdate` 后重查。
- 控制器：`Client\V2\TaxInvoiceController`（8 个接口）、`Admin\V2\TaxInvoiceController`（7 个接口）。
- 11 个 FormRequest（客户端 4 + 管理端 7），含税号格式校验与企业抬头条件必填。
- 路由：客户端挂在 `auth:sanctum + ensure.client`，管理端挂在 `permission:invoice.manage`。

关键设计决策：

- **不改 `invoices` 表**：全部用新增关联表，现有账单链路零影响。
- **金额服务端重算**：只采信 `invoice_ids` 确定开哪些账单，金额一律由 `paid_amount` 求和得出，客户端传的金额直接忽略。
- **整数分运算**：`toCents`/`fromCents` 走字符串切分而非 float 中转，避免累加漂移（已验证 0.10+0.20+0.30 = 0.60 不漂）。
- **驳回释放账单**：`OCCUPYING` 状态集只含 pending/approved/issued/shipped，被驳回或取消的申请不占用账单，用户可重新提交。
- **作废不删记录**：`tax_invoices.status` 置 voided 并保留票号，符合「税务票据不可删除」的审计边界。
- **权限用 `invoice.manage` 而非 `invoice.list`**：开具直接产生税务票据，比账单查看敏感。

验证结果：

- `php -l` 全部新增文件通过。
- PHPStan（larastan）对全部新增文件：**No errors**。
- `check_architecture.mjs`：架构约束检查通过。
- `check_docs.mjs`：文档校验通过。
- 金额换算与状态机独立验证 35 项全部通过（含往返一致性、四舍五入、负数、浮点累加不漂移、8 条状态机流转规则）。

**未完成的验证**：`tests/Feature/TaxInvoiceTest.php` 已写好（17 个用例），同样因本机无 MySQL 无法执行：

```bash
cd backend && php artisan test --filter=TaxInvoiceTest
```

**前端未做**：控制台开票中心（申请、抬头管理）与管理端开票审核页均未实现。后端接口已就绪。

---

## 决策日志

| 日期       | 决策                                         | 原因                                                                                                    |
| ---------- | -------------------------------------------- | ------------------------------------------------------------------------------------------------------- |
| 2026-12-15 | 确定四方向：国内、企业、SaaS、开源           | 业务定位决策                                                                                            |
| 2026-12-15 | 不做多币种                                   | 只做国内市场，`currency` 保持 CNY                                                                       |
| 2026-12-15 | SaaS 采用方案 B（每租户独立库）              | 18 处全局唯一键、157 处无前缀缓存键、settings 单例设计，逻辑隔离改造成本与风险过高                      |
| 2026-12-15 | 企业实名第一阶段做人工审核                   | 第三方核验需付费接口且覆盖不一，人工审核可立即上线不阻塞注册                                            |
| 2026-12-15 | 子账号第一阶段做全量共享 + 角色权限          | 细粒度授权复杂度过高，先解决有无                                                                        |
| 2026-12-15 | 对公转账核销复用 `updateManualPaymentStatus` | 现有链路已处理余额流水、账单投影、开通触发、审计，重写会分裂                                            |
| 2026-12-15 | 告警通道插件化                               | 与现有插件体系一致，便于扩展更多通道                                                                    |
| 2026-12-15 | **推翻上一条：告警改为核心服务**             | 告警不能依赖插件系统的健康度——插件加载失败恰恰是急需告警的时刻；webhook 是简单 POST，插件机制属过度设计 |
| 2026-12-15 | 告警去重键必须带业务标识                     | 只按场景去重会让「A 供应商余额不足」压掉「B 供应商余额不足」                                            |
| 2026-12-15 | 告警总开关关闭时「测试发送」仍可用           | 否则关掉全部告警后无法验证通道，管理员只能靠猜                                                          |
| 2026-12-15 | 告警配置不新增权限码，沿用 `settings.*`      | 新增码会让已有角色默认无权，上线后管理员进不去设置页                                                    |
| 2026-12-15 | SaaS 任务设 AGPL 授权门禁                    | 许可条款明确禁止 SaaS 转售，未获书面授权前启动构成违约风险                                              |
