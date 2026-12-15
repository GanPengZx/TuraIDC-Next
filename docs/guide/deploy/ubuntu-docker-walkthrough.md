# TuraIDC 完整部署操作过程（Ubuntu + Docker）

从零到能登录管理端，一条条命令照着敲。全程约 20-30 分钟（首次拉镜像/构建更久）。

约定：`$` 开头是要你敲的命令，`#` 开头是注释，不要敲。

---

## 第 0 步：确认前置条件

### 0.1 检查 Docker

```bash
docker --version
docker compose version
```

要求：

- Docker **24.0+**
- Docker Compose **v2.20+**（低于这个版本，远程数据库模式的 `required: false` 会报错）

如果 `docker compose version` 报 `command not found`，试试带横线的：

```bash
docker-compose --version
```

有输出的话，本文所有 `docker compose` 都换成 `docker-compose`。

### 0.2 检查系统资源

```bash
free -h
df -h /
nproc
```

最低要求：

| 项   | 最低  | 建议  |
| ---- | ----- | ----- |
| 内存 | 2 GB  | 4 GB  |
| 磁盘 | 20 GB | 40 GB |
| CPU  | 1 核  | 2 核  |

内存不足 2GB 时，MySQL 8 很可能 OOM。

### 0.3 确认当前用户有 sudo 权限

```bash
sudo -v
```

没报错就是有。

---

## 第 1 步：准备服务器

### 1.1 更新系统（可选但推荐）

```bash
sudo apt update && sudo apt upgrade -y
```

### 1.2 安装必要工具

```bash
sudo apt install -y git curl openssl
```

### 1.3 开放端口

如果开了 ufw：

```bash
sudo ufw allow 22/tcp
sudo ufw allow 8080,8081,8082,8083/tcp
sudo ufw reload
sudo ufw status
```

**云服务器还要去控制台的安全组放行这些端口**，ufw 只管系统层。

> 生产环境建议只放行 22/80/443，用 Nginx 反代（见第 7 步）。先按上面开放是为了方便第一次验证。

---

## 第 2 步：拉取代码

```bash
cd /opt
sudo git clone https://github.com/GanPengZx/TuraIDC-Next.git turaidc
sudo chown -R $USER:$USER /opt/turaidc
cd /opt/turaidc
```

确认代码在：

```bash
ls -1
```

应该能看到 `backend/`、`deploy/`、`frontend-admin-v3/` 等目录。

进入部署目录：

```bash
cd /opt/turaidc/deploy/docker
ls -1
```

应该看到：

```
.env.example
README.md
backend/
backup.sh
docker-compose.yml
frontends/
```

---

## 第 3 步：生成配置

### 3.1 复制模板

```bash
cp .env.example .env
```

### 3.2 生成三个强密码

```bash
echo "管理员密码: $(openssl rand -base64 24 | tr -d '/+=' | head -c 24)"
echo "数据库密码: $(openssl rand -base64 24 | tr -d '/+=' | head -c 24)"
echo "root密码:   $(openssl rand -base64 24 | tr -d '/+=' | head -c 24)"
```

**把这三行输出记下来**，下一步要用。密码里不会出现 `"` 和 `\`（已用 `tr` 过滤）。

### 3.3 编辑配置

```bash
nano .env
```

需要改这 7 项（其余保持默认）：

```bash
# ① 四个站点地址（必须互不相同、协议一致）
APP_URL=https://api.yourdomain.com
FRONTEND_URL=https://www.yourdomain.com
CLIENT_CONSOLE_URL=https://console.yourdomain.com
ADMIN_URL=https://admin.yourdomain.com

# ② 管理员初始密码（用 3.2 生成的第一个）
INSTALL_ADMIN_PASSWORD=刚才生成的第一个密码

# ③ 数据库密码（用 3.2 生成的第二个）
DB_PASSWORD=刚才生成的第二个密码

# ④ 数据库 root 密码（用 3.2 生成的第三个，必须与 ③ 不同）
DB_ROOT_PASSWORD=刚才生成的第三个密码
```

保存退出：`Ctrl+O` → `Enter` → `Ctrl+X`。

### 3.4 关键说明

**必须保持不变**（除非你清楚后果）：

```bash
DB_HOST=            # 留空 = 用容器内 MySQL
REDIS_HOST=         # 留空 = 用容器内 Redis
```

**绝对不要设**：

```bash
# APP_KEY 不要在这里设！容器启动时自动生成
# 设了会被忽略，还会让 entrypoint 的生成逻辑失效
```

**没有域名怎么办**：

临时用 IP 也能跑，但四个地址必须互不相同。因为端口不同，可以用同一 IP 加不同端口：

```bash
APP_URL=http://1.2.3.4:8080
FRONTEND_URL=http://1.2.3.4:8081
CLIENT_CONSOLE_URL=http://1.2.3.4:8082
ADMIN_URL=http://1.2.3.4:8083
```

同时把：

```bash
SESSION_SECURE_COOKIE=false    # 纯 HTTP 必须改成 false
```

> 用 IP + 端口只能自己测试。正式对外必须配域名和 HTTPS，否则前端路由和 CORS 会出问题。

### 3.5 验证配置格式

```bash
grep -E "^(APP_URL|FRONTEND_URL|CLIENT_CONSOLE_URL|ADMIN_URL|INSTALL_ADMIN_PASSWORD|DB_PASSWORD|DB_ROOT_PASSWORD)=" .env
```

确认：

- 四项地址都以 `http://` 或 `https://` 开头
- 三个密码都不再是 `PLEASE_CHANGE_THIS_TO_A_STRONG_PASSWORD`
- `DB_PASSWORD` 与 `DB_ROOT_PASSWORD` 不同

---

## 第 4 步：启动

### 4.0 先说清楚：Docker 下没有安装向导

如果你预期像宝塔那样打开 `/install` 一步步装，这里要纠正预期：**Docker 部署下 `/install` 一定返回 404**。

三处机制叠加导致：

1. **容器启动就装完了** —— `entrypoint.sh` 检测到空库直接跑 `install_db.py`，导入 schema、跑迁移、建管理员 `cerbo`
2. **向导拒绝已安装的站点** —— `isInstalled()` 判定「有安装锁 或 `admin_users` 表非空」，`cerbo` 一建出来就命中
3. **entrypoint 每次启动覆盖 `.env`** —— 即使绕过前两条，向导写的 `backend/.env` 也会被下次启动的 `: > .env` 清空重建

**所以 Docker 部署的配置全部在 `deploy/docker/.env` 里做**（第 3 步已完成）。启动后直接登录，不需要任何安装页面。

> **如果你就是想用安装向导**：那是裸机 / 宝塔部署的场景，见 [裸机部署](bare-metal.md) 的 4.3 节。那种方式没有 entrypoint 干预，向导能完整走完四步。

### 4.1 选择构建方式

**方式 A：本地构建（推荐，域名是你自己的必须用这个）**

```bash
cd /opt/turaidc/deploy/docker
docker compose up -d --build
```

首次构建要 10-20 分钟（装 pnpm 依赖 + 构建三个前端）。去泡杯茶。

**方式 B：拉取预构建镜像（需要 CI 已推送镜像，且镜像地址与你的域名一致）**

```bash
docker compose pull
docker compose up -d
```

> 说明：前端地址在**构建时**烧进产物。官方预构建镜像里的地址是上游作者的域名，**你用不了**。
> 除非你自己配了 GitHub Variables 并触发了构建，否则请用方式 A。

### 4.2 观察启动

新开一个终端窗口：

```bash
cd /opt/turaidc/deploy/docker
docker compose logs -f app
```

首次启动你会看到：

```
[entrypoint] 生成 backend/.env
[entrypoint] 等待 MySQL 就绪...
[entrypoint] 空库，执行 install_db.py 全量初始化（首次运行会创建默认管理员 cerbo）...
[entrypoint] 初始化完成
```

`install_db.py` 阶段需要 1-3 分钟（导入 schema + 迁移）。

看到 `初始化完成` 后按 `Ctrl+C` 退出日志。

### 4.3 确认容器状态

```bash
docker compose ps
```

期望输出：

```
NAME               IMAGE                          STATUS
turaidc-mysql      mysql:8.0                      Up (healthy)
turaidc-redis      redis:7-alpine                 Up (healthy)
turaidc-app        .../turaidc-app:latest         Up (healthy)
turaidc-frontends  .../turaidc-frontends:latest   Up
```

**必须都是 `Up`，前三个要 `(healthy)`。**

如果 `app` 显示 `Restarting`，跳到第 9 步排查。

---

## 第 5 步：验证

### 5.1 健康检查

```bash
curl -s http://127.0.0.1:8080/api/health
```

期望：`{"code":0,"data":{"status":"ok"}}` 之类。

```bash
curl -s http://127.0.0.1:8080/api/ready
```

期望：逐项报告 DB / Cache / Storage / Scheduler 都为 `true`。任何一项 `false` 说明没装好。

### 5.2 前端可访问

```bash
curl -sI http://127.0.0.1:8081 | head -1
curl -sI http://127.0.0.1:8082 | head -1
curl -sI http://127.0.0.1:8083 | head -1
```

期望都是 `HTTP/1.1 200 OK`。

### 5.3 确认前端地址正确（重要）

```bash
docker compose exec frontends grep -ro "yourdomain\.com" /usr/share/nginx/html/admin/ | head -3
```

把 `yourdomain.com` 换成你实际的域名。有输出说明地址正确烧进去了。

如果输出为空或显示 `example.com`，说明构建时地址没传进去，必须重新构建：

```bash
docker compose build --no-cache frontends
docker compose up -d frontends
```

---

## 第 6 步：首次登录

### 6.1 打开管理端

浏览器访问：

```
http://你的服务器IP:8083
```

如果你配了域名和反代，用 `https://admin.yourdomain.com`。

### 6.2 登录

| 项     | 值                                   |
| ------ | ------------------------------------ |
| 用户名 | `cerbo`                              |
| 密码   | `.env` 里的 `INSTALL_ADMIN_PASSWORD` |

### 6.3 立刻改密码

登录后：右上角头像 → 个人设置 → 修改密码。

改完后，从 `.env` 里删掉或清空 `INSTALL_ADMIN_PASSWORD`：

```bash
cd /opt/turaidc/deploy/docker
nano .env
# 把 INSTALL_ADMIN_PASSWORD=xxx 改成 INSTALL_ADMIN_PASSWORD=
```

> 这个变量只在空库首次初始化时生效。清空后不会影响已创建的账号，
> 但如果哪天重建数据库，没有它就无法初始化。

---

## 第 7 步：初始化业务配置

按顺序做完这些，系统才真正可用。

### 7.1 站点信息

管理端 → **站点** → **站点设置**

- 站点名称
- Logo（上传）
- 备案号
- 客服联系方式

### 7.2 邮件（必须配）

管理端 → **系统设置** → **邮件**

没配邮件的话：注册验证、找回密码、工单通知全部失效。

需要：SMTP 服务器、端口、账号、密码、发件人地址。

配完点「发送测试邮件」验证。

### 7.3 支付

管理端 → **系统设置** → **支付**

按需配置：

- 支付宝（当面付 / 电脑网站支付）
- 微信支付（需要商户号 + APIv3 密钥 + 证书）
- 易支付 / GorixPay 等第三方

配完在「支付方式展示」里启用对应渠道。

### 7.4 供应商（上游）

管理端 → **商品** → **供应商**

添加上游：

- 类型：智简魔方财务（ZJMF）
- API 地址：上游面板地址
- 账号 / 密钥

保存后点「测试连接」确认通。

### 7.5 商品

管理端 → **商品** → **商品目录**

从上游同步商品，或手动创建。

### 7.6 币种（可选）

管理端 → **系统设置** → **币种与汇率**

- 本位币默认 CNY
- 如需多币种，启用并同步汇率
- 汇率接口需要 API Key（或手工录入）

### 7.7 运维告警（强烈建议）

管理端 → **系统设置** → **告警**

配置企业微信 / 钉钉 / 飞书 webhook。

配完点「测试发送」确认能收到。这样上游余额不足、开通失败、支付回调异常时你会第一时间知道。

---

## 第 8 步：配 HTTPS（生产必须）

只有 IP + HTTP 的部署不能对外。这一步做完才算生产可用。

### 8.1 改端口只绑本机

```bash
cd /opt/turaidc/deploy/docker
nano .env
```

把四个端口改成只监听本机：

```bash
API_PORT=127.0.0.1:8080
WWW_PORT=127.0.0.1:8081
CONSOLE_PORT=127.0.0.1:8082
ADMIN_PORT=127.0.0.1:8083
```

```bash
docker compose up -d
```

验证外部无法直接访问（应该超时）：

```bash
# 从另一台机器执行
curl -m 5 http://你的服务器IP:8080/api/health
```

### 8.2 装 Nginx 和 Certbot

```bash
sudo apt install -y nginx certbot python3-certbot-nginx
```

### 8.3 配置 DNS

去域名商控制台添加四条 A 记录，都指向服务器 IP：

```
api.yourdomain.com       A    你的IP
www.yourdomain.com       A    你的IP
console.yourdomain.com   A    你的IP
admin.yourdomain.com     A    你的IP
```

验证解析生效：

```bash
dig +short api.yourdomain.com
```

应该输出你的服务器 IP。

### 8.4 写 Nginx 配置

```bash
sudo nano /etc/nginx/sites-available/turaidc
```

粘贴（把 `yourdomain.com` 换成你的域名）：

```nginx
# API
server {
    listen 80;
    server_name api.yourdomain.com;

    client_max_body_size 50m;

    location / {
        proxy_pass http://127.0.0.1:8080;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_read_timeout 300s;
        proxy_send_timeout 300s;
    }
}

# 官网
server {
    listen 80;
    server_name www.yourdomain.com;

    location / {
        proxy_pass http://127.0.0.1:8081;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
    }
}

# 用户控制台
server {
    listen 80;
    server_name console.yourdomain.com;

    location / {
        proxy_pass http://127.0.0.1:8082;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
    }
}

# 管理端
server {
    listen 80;
    server_name admin.yourdomain.com;

    location / {
        proxy_pass http://127.0.0.1:8083;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
    }
}
```

启用：

```bash
sudo ln -s /etc/nginx/sites-available/turaidc /etc/nginx/sites-enabled/
sudo rm -f /etc/nginx/sites-enabled/default
sudo nginx -t
sudo systemctl reload nginx
```

`nginx -t` 必须显示 `syntax is ok` 和 `test is successful`。

### 8.5 申请证书

```bash
sudo certbot --nginx -d api.yourdomain.com -d www.yourdomain.com \
  -d console.yourdomain.com -d admin.yourdomain.com
```

按提示输入邮箱、同意协议、选择是否重定向 HTTP 到 HTTPS（选 2 重定向）。

Certbot 会自动改写 Nginx 配置加 443 与证书路径。

验证自动续期：

```bash
sudo certbot renew --dry-run
```

### 8.6 确认环境变量

```bash
cd /opt/turaidc/deploy/docker
grep -E "^(APP_URL|FRONTEND_URL|CLIENT_CONSOLE_URL|ADMIN_URL|SESSION_SECURE_COOKIE)=" .env
```

必须是：

```bash
APP_URL=https://api.yourdomain.com
FRONTEND_URL=https://www.yourdomain.com
CLIENT_CONSOLE_URL=https://console.yourdomain.com
ADMIN_URL=https://admin.yourdomain.com
SESSION_SECURE_COOKIE=true
```

如果不是，改完**重新构建前端**（地址烧在产物里）：

```bash
docker compose build frontends
docker compose up -d frontends
```

### 8.7 最终验证

```bash
curl -sI https://api.yourdomain.com/api/health | head -1
curl -sI https://www.yourdomain.com | head -1
curl -sI https://console.yourdomain.com | head -1
curl -sI https://admin.yourdomain.com | head -1
```

全部 `200` 就成功了。然后用 `https://admin.yourdomain.com` 登录。

---

## 第 9 步：排查（出问题时看这里）

### 9.1 app 容器反复重启

```bash
docker compose logs app | tail -50
```

对照报错：

| 报错关键字                                 | 原因                        | 解决                                     |
| ------------------------------------------ | --------------------------- | ---------------------------------------- |
| `请修改 INSTALL_ADMIN_PASSWORD`            | 用了示例值                  | 改 `.env`                                |
| `DB_PASSWORD 不能与 DB_ROOT_PASSWORD 相同` | 两密码一样                  | 改成不同值                               |
| `APP_KEY`                                  | 手动设了 `APP_KEY` 环境变量 | 从 `.env` 删掉这行                       |
| `Access denied for user`                   | 数据库密码不一致            | 见 9.2                                   |
| `Connection refused` 到 mysql              | MySQL 还没就绪              | 等几分钟，看 `docker compose logs mysql` |

### 9.2 数据库密码改错了

MySQL 容器的密码只在**首次初始化**时写入数据卷。改了 `.env` 里的密码但没删卷，会一直认证失败。

解决（**会删除所有数据**）：

```bash
cd /opt/turaidc/deploy/docker
docker compose down -v
docker compose up -d
```

如果已有重要数据，不要用 `-v`，改为进容器改密码：

```bash
docker compose exec mysql mysql -uroot -p
```

```sql
ALTER USER 'turaidc'@'%' IDENTIFIED BY '新密码';
FLUSH PRIVILEGES;
```

然后同步改 `.env` 里的 `DB_PASSWORD`。

### 9.3 MySQL 初始化卡住

首次初始化在慢盘上要 5 分钟。看进度：

```bash
docker compose logs mysql | tail -20
```

看到 `ready for connections` 就是好了。

### 9.4 页面能打开但登录不了

**这是最常见的问题，原因一定是前端地址没烧对。**

```bash
docker compose exec frontends grep -ro "example\.com" /usr/share/nginx/html/ | head -5
```

如果有输出（说明用了占位值），重新构建：

```bash
docker compose build --no-cache frontends
docker compose up -d frontends
```

再检查浏览器控制台（F12 → Console / Network），看请求打到了哪个地址。

### 9.5 8080 端口 502

```bash
docker compose ps                    # app 是否 healthy
curl http://127.0.0.1:8080/api/health
docker compose logs app | tail -30
```

app 不 healthy 就看日志。

### 9.6 忘记管理员密码

```bash
docker compose exec app php artisan tinker
```

```php
>>> $a = App\Models\AdminUser::where('username','cerbo')->first();
>>> $a->password = bcrypt('新密码123456');
>>> $a->save();
>>> exit
```

### 9.7 端口被占用

```bash
sudo ss -tlnp | grep -E "8080|8081|8082|8083"
```

有冲突就改 `.env` 里的端口：

```bash
API_PORT=9080
WWW_PORT=9081
CONSOLE_PORT=9082
ADMIN_PORT=9083
```

```bash
docker compose up -d
```

---

## 第 10 步：日常运维

### 10.1 查看状态

```bash
cd /opt/turaidc/deploy/docker
docker compose ps
```

### 10.2 看日志

```bash
docker compose logs -f app           # 后端，实时
docker compose logs --tail=100 app   # 最近 100 行
docker compose logs -f frontends     # 前端
docker compose logs -f mysql         # 数据库
```

### 10.3 重启

```bash
docker compose restart app           # 只重启后端
docker compose restart               # 重启全部
```

### 10.4 备份

```bash
cd /opt/turaidc/deploy/docker
./backup.sh
```

默认保留 14 天。指定天数：

```bash
./backup.sh 30
```

备份文件在 `backups/turaidc-YYYYMMDD_HHMMSS.sql.gz`。

验证备份可用：

```bash
ls -lh backups/
gzip -t backups/最新的文件.sql.gz && echo "备份完整"
```

### 10.5 自动备份

```bash
sudo crontab -e
```

加一行：

```cron
0 3 * * * cd /opt/turaidc/deploy/docker && ./backup.sh 30 >> /var/log/turaidc-backup.log 2>&1
```

### 10.6 恢复备份

```bash
cd /opt/turaidc/deploy/docker

# 停应用（避免写入）
docker compose stop app

# 恢复（把文件名换成你的）
gunzip -c backups/turaidc-20261215_030000.sql.gz | \
  docker compose exec -T mysql mysql -uroot -p"$(grep '^DB_ROOT_PASSWORD=' .env | cut -d= -f2)" turaidc

# 启动
docker compose start app
```

### 10.7 升级

```bash
cd /opt/turaidc

# 1. 先备份
cd deploy/docker && ./backup.sh

# 2. 拉新代码
cd /opt/turaidc && git pull

# 3. 重建并启动（迁移会自动执行）
cd deploy/docker
docker compose build --no-cache
docker compose up -d

# 4. 看日志确认迁移成功
docker compose logs -f app
```

### 10.8 进容器

```bash
docker compose exec app bash                      # 后端 shell
docker compose exec app php artisan app:doctor    # 系统自检
docker compose exec app php artisan migrate:status
docker compose exec app php artisan schedule:list
docker compose exec mysql mysql -uroot -p turaidc # 数据库
```

### 10.9 确认定时任务在跑

```bash
docker compose exec app ps aux | grep -E "cron|queue"
```

应该看到 cron 和 queue worker 进程。容器内已用 supervisord 管理，不需要宿主机配 crontab。

---

## 完整命令速查（复制粘贴版）

改掉 `yourdomain.com` 和密码，从头到尾一次跑完：

```bash
# ========== 1. 准备 ==========
sudo apt update && sudo apt install -y git curl openssl
sudo ufw allow 22/tcp && sudo ufw allow 8080,8081,8082,8083/tcp && sudo ufw reload

# ========== 2. 拉代码 ==========
cd /opt
sudo git clone https://github.com/GanPengZx/TuraIDC-Next.git turaidc
sudo chown -R $USER:$USER /opt/turaidc
cd /opt/turaidc/deploy/docker

# ========== 3. 配置 ==========
cp .env.example .env

ADMIN_PASS="$(openssl rand -base64 24 | tr -d '/+=' | head -c 24)"
DB_PASS="$(openssl rand -base64 24 | tr -d '/+=' | head -c 24)"
DB_ROOT_PASS="$(openssl rand -base64 24 | tr -d '/+=' | head -c 24)"

sed -i \
  -e "s|^APP_URL=.*|APP_URL=https://api.yourdomain.com|" \
  -e "s|^FRONTEND_URL=.*|FRONTEND_URL=https://www.yourdomain.com|" \
  -e "s|^CLIENT_CONSOLE_URL=.*|CLIENT_CONSOLE_URL=https://console.yourdomain.com|" \
  -e "s|^ADMIN_URL=.*|ADMIN_URL=https://admin.yourdomain.com|" \
  -e "s|^INSTALL_ADMIN_PASSWORD=.*|INSTALL_ADMIN_PASSWORD=${ADMIN_PASS}|" \
  -e "s|^DB_PASSWORD=.*|DB_PASSWORD=${DB_PASS}|" \
  -e "s|^DB_ROOT_PASSWORD=.*|DB_ROOT_PASSWORD=${DB_ROOT_PASS}|" \
  .env

# 密码只显示这一次，立刻保存
cat <<EOF

================ 请保存以下凭据 ================
管理端：  https://admin.yourdomain.com
用户名：  cerbo
密码：    ${ADMIN_PASS}
数据库用户密码：${DB_PASS}
数据库 root 密码：${DB_ROOT_PASS}
================================================
EOF

# ========== 4. 构建启动 ==========
docker compose up -d --build

# ========== 5. 等就绪 ==========
echo "等待初始化（首次 3-5 分钟）..."
for i in $(seq 1 60); do
  if curl -fsS http://127.0.0.1:8080/api/ready >/dev/null 2>&1; then
    echo "✓ 就绪"
    break
  fi
  echo "  ...第 ${i} 次检查"
  sleep 10
done

# ========== 6. 验证 ==========
docker compose ps
curl -s http://127.0.0.1:8080/api/health
curl -s http://127.0.0.1:8080/api/ready
```

---

## 检查清单（部署完成后逐项打勾）

```
[ ] docker compose ps 四个容器都 Up，前三个 healthy
[ ] curl /api/health 返回 status ok
[ ] curl /api/ready 各项都是 true
[ ] 8081 / 8082 / 8083 都返回 200
[ ] 管理端能登录（cerbo + 初始密码）
[ ] 已修改管理员密码
[ ] .env 里 INSTALL_ADMIN_PASSWORD 已清空
[ ] 已配置邮件并能收到测试邮件
[ ] 已配置支付渠道
[ ] 已添加上游供应商并测试连接成功
[ ] 已同步或创建商品
[ ] 已配置运维告警并能收到测试消息
[ ] 已配 HTTPS，四个域名都能 https 访问
[ ] 已设置自动备份 cron
[ ] 已跑 certbot renew --dry-run 通过
```

全部打勾就是完整交付了。

---

## 附：目录与端口对照

| 项         | 值                                                                        |
| ---------- | ------------------------------------------------------------------------- |
| 代码目录   | `/opt/turaidc`                                                            |
| 部署目录   | `/opt/turaidc/deploy/docker`                                              |
| 配置文件   | `/opt/turaidc/deploy/docker/.env`                                         |
| 备份目录   | `/opt/turaidc/deploy/docker/backups`                                      |
| 容器名     | `turaidc-mysql` / `turaidc-redis` / `turaidc-app` / `turaidc-frontends`   |
| 默认端口   | 8080 API / 8081 官网 / 8082 控制台 / 8083 管理端                          |
| 默认管理员 | `cerbo`                                                                   |
| 数据卷     | `mysql-data` / `redis-data` / `app-storage` / `app-uploads` / `app-media` |

查数据卷实际位置：

```bash
docker volume inspect deploy_docker_mysql-data 2>/dev/null || docker volume ls | grep turaidc
```
