# Ubuntu + Docker 部署 TuraIDC 完整指南

面向已装好 Docker 的 Ubuntu 服务器（22.04 / 24.04）。全程 4 个容器：MySQL 8、Redis 7、后端（PHP-FPM + Nginx + Cron）、前端三端合一（Nginx 三端口）。

---

## 一、准备

### 1.1 确认 Docker 可用

```bash
docker --version          # 需要 24.0+
docker compose version    # 需要 v2.20+（远程 DB 模式的 required:false 依赖这个版本）
```

如果 `docker compose`（带空格）不可用，用 `docker-compose`（带横线）替代本文所有命令。

### 1.2 开放端口

默认映射到宿主机：

| 端口 | 服务        |
| ---- | ----------- |
| 8080 | API（后端） |
| 8081 | 官网        |
| 8082 | 用户控制台  |
| 8083 | 管理端      |

```bash
sudo ufw allow 8080,8081,8082,8083/tcp
sudo ufw reload
```

> 生产环境建议只放行 80/443，用 Nginx 反代这四个端口（见第七节）。

### 1.3 准备域名（可选但推荐）

四个地址必须**互不相同**且**同一协议**。典型方案：

```
api.example.com       → 8080
www.example.com       → 8081
console.example.com   → 8082
admin.example.com     → 8083
```

单域名方案也可以（用路径区分），但官网与控制台需要不同端口，配置略复杂，新手建议多子域。

---

## 二、获取代码

### 方式 A：从 GitHub 拉取（推荐）

```bash
cd /opt
sudo git clone https://github.com/GanPengZx/TuraIDC-Next.git turaidc
sudo chown -R $USER:$USER /opt/turaidc
cd /opt/turaidc/deploy/docker
```

### 方式 B：只取部署文件（不需要源码）

如果只想用预构建镜像，只需 `deploy/docker/` 目录：

```bash
mkdir -p /opt/turaidc && cd /opt/turaidc
# 从仓库下载 deploy/docker 下的四个文件：
#   docker-compose.yml
#   .env.example
#   backup.sh
# 以及 backend/ 和 frontends/ 子目录（本地构建时需要）
```

> 用**拉取模式**（第三节 2a）时只需要 `docker-compose.yml` + `.env`，不需要源码。

---

## 三、配置环境变量

```bash
cd /opt/turaidc/deploy/docker
cp .env.example .env
nano .env
```

### 必改的 6 项

```bash
# 1. 四个公开地址（互不相同、同一协议）
APP_URL=https://api.example.com
FRONTEND_URL=https://www.example.com
CLIENT_CONSOLE_URL=https://console.example.com
ADMIN_URL=https://admin.example.com

# 2. 管理员初始密码（至少 12 位，仅在空库首次初始化时生效）
INSTALL_ADMIN_PASSWORD=你的强密码

# 3. 数据库密码（两个都要改，且不能相同）
DB_PASSWORD=数据库用户密码
DB_ROOT_PASSWORD=数据库root密码
```

### 密码生成建议

```bash
# 生成三个强随机密码
openssl rand -base64 24 | tr -d '/+=' | head -c 24; echo
openssl rand -base64 24 | tr -d '/+=' | head -c 24; echo
openssl rand -base64 24 | tr -d '/+=' | head -c 24; echo
```

> **不要用双引号 `"` 和反斜杠 `\`**，会破坏 `.env` 解析。

### 关键配置说明

| 变量                           | 说明                                                                              |
| ------------------------------ | --------------------------------------------------------------------------------- |
| `APP_KEY`                      | **不要设**。容器启动时 entrypoint 自动生成并写入 `backend/.env`。设了反而会被忽略 |
| `DB_HOST` / `REDIS_HOST`       | **留空** = 用编排内的 MySQL / Redis 容器（推荐）。填远程地址 = 不启动本地容器     |
| `SESSION_SECURE_COOKIE`        | HTTPS 环境 `true`，纯 HTTP 调试时 `false`                                         |
| `CLIENT_SESSION_COOKIE_DOMAIN` | 跨子域共享登录态时填 `.example.com`，单域留空                                     |
| `IMAGE_TAG`                    | 想用特定版本时填 `v0.6.0`，默认 `latest`                                          |

### 安全校验（重要）

entrypoint 会检测未修改的示例值并**拒绝启动**：

```bash
# 以下值保持原样会导致启动失败
INSTALL_ADMIN_PASSWORD=PLEASE_CHANGE_THIS_TO_A_STRONG_PASSWORD
DB_PASSWORD=PLEASE_CHANGE_THIS_TO_A_STRONG_PASSWORD
DB_ROOT_PASSWORD=PLEASE_CHANGE_THIS_TO_A_DIFFERENT_STRONG_PASSWORD
```

---

## 四、为什么 Docker 下看不到安装向导

系统确实内置了 Web 安装向导（`/install`），但 **Docker 部署下它一定打不开**。原因不是配置问题，是两条初始化路径互斥。

### 4.1 安装向导长什么样

裸机 / 宝塔部署时访问 `http://你的地址/install` 会看到四步向导：

| 步骤        | 内容                                            |
| ----------- | ----------------------------------------------- |
| 1. 环境检测 | PHP 扩展、目录权限、`.env` 可写性               |
| 2. 依赖测试 | 数据库连通性、Redis 连通性（填了才测）          |
| 3. 站点配置 | 站点名、四个地址、数据库、Redis、管理员账号密码 |
| 4. 执行安装 | 写 `.env` → 建库 → 迁移 → 建管理员 → 写安装锁   |

向导会自动生成 `APP_KEY`、建库、导入 schema、跑迁移、创建管理员，全程不需要手改文件。

### 4.2 Docker 下为什么打不开

三处机制叠加，导致向导在 Docker 里必然返回 404：

**第一，容器启动就初始化完了。** `entrypoint.sh` 检测到空库时直接跑 `install_db.py`，导入 schema、跑迁移、创建管理员 `cerbo`。等你能访问页面时，数据库已经装好了。

**第二，向导靠「已安装」判断拒绝访问。** `InstallService::isInstalled()` 的判定是：

```php
// 有安装锁，或管理员表里有任意一条记录，就认为已安装
return is_file($this->lockPath())
    || (Schema::hasTable('admin_users') && AdminUser::query()->exists());
```

`install_db.py` 创建了 `cerbo`，管理员表非空 → 判定为已安装 → `/install` 返回 404。

**第三，entrypoint 每次启动都覆盖 `.env`。** 即使你绕过前两条进了向导，它写入的 `backend/.env` 也会在下次容器重启时被 `entrypoint.sh` 的 `: > .env` 清空重建，配置源永远只有 compose 的 `deploy/docker/.env`。

### 4.3 那 Docker 部署怎么配

**答案：全在 `deploy/docker/.env` 里配，不用向导。**

entrypoint 要求以下三个变量必须有值且不能是示例值，否则直接 `exit 1` 拒绝启动：

```bash
INSTALL_ADMIN_PASSWORD=   # 管理员初始密码，install_db.py 用它建 cerbo
DB_PASSWORD=              # 应用连库密码
DB_ROOT_PASSWORD=         # MySQL root 密码（建库用）
```

加上四个站点地址，就是 Docker 部署需要你填的全部内容。详见下一节。

> **如果你的目标是「用向导安装」**，说明你要的是裸机部署，不是 Docker。参见 [裸机部署](bare-metal.md)——那种部署方式没有 entrypoint 干预，向导可以完整走完四步。

### 4.4 两种部署方式的对照

|                     | Docker 部署                        | 裸机 / 宝塔部署               |
| ------------------- | ---------------------------------- | ----------------------------- |
| 初始化者            | `entrypoint.sh` + `install_db.py`  | Web 安装向导                  |
| 配置来源            | `deploy/docker/.env`               | 向导页面，写入 `backend/.env` |
| 需要手改文件        | 是（一个 `.env`）                  | 否（全在网页填）              |
| 管理员创建          | `cerbo` + `INSTALL_ADMIN_PASSWORD` | 向导第 3 步自填               |
| `/install` 能否访问 | **不能**（已安装）                 | 能（首次部署时）              |

---

## 五、启动

### 方式 A：拉取预构建镜像（推荐）

CI 已把镜像推到 GHCR。先确认能拉：

```bash
# 公开包：直接拉
docker compose pull

# 私有包：先登录（用 GitHub Personal Access Token，需 read:packages 权限）
echo "你的_TOKEN" | docker login ghcr.io -u 你的GitHub用户名 --password-stdin
docker compose pull
```

启动：

```bash
docker compose up -d
```

### 方式 B：本地构建（无镜像仓库时）

```bash
# 需要源码（整个仓库），构建约 10-20 分钟
docker compose up -d --build
```

> 本地构建时 `.env` 里的 `APP_URL` 等四项会**烧进前端产物**（Vite 编译期替换），改地址必须重新构建。

### 首次启动会做什么

1. 拉起 MySQL（首次初始化 3-5 分钟，`start_period: 300s` 是给它留的余量）
2. 拉起 Redis
3. `app` 容器检测到空库 → 执行 `install_db.py`：导入 schema baseline、跑增量迁移、创建默认管理员
4. `frontends` 容器启动 Nginx 三端口

### 观察启动过程

```bash
# 实时看 app 日志（初始化进度在这里）
docker compose logs -f app

# 全部服务状态（healthy 才是真的好了）
docker compose ps
```

预期 `docker compose ps` 输出：

```
NAME               STATUS
turaidc-mysql      Up (healthy)
turaidc-redis      Up (healthy)
turaidc-app        Up (healthy)
turaidc-frontends  Up
```

### 验证

```bash
curl http://127.0.0.1:8080/api/health    # {"status":"ok"} 之类
curl http://127.0.0.1:8080/api/ready     # 检查 DB/Cache/Storage/Scheduler
```

`/api/ready` 会逐项报告，任何一项 false 都说明没装好。

---

## 六、首次登录

### 管理员账号

| 项     | 值                                   |
| ------ | ------------------------------------ |
| 地址   | `http://你的服务器IP:8083`           |
| 用户名 | `cerbo`                              |
| 密码   | `.env` 里的 `INSTALL_ADMIN_PASSWORD` |

**登录后立刻改密码**，然后删掉 `.env` 里的 `INSTALL_ADMIN_PASSWORD`（防止泄露）。

### 初始化清单

按顺序做这几件事：

1. **系统设置 → 站点信息**：站点名、Logo、备案号
2. **系统设置 → 支付**：配置支付宝/微信支付插件（微信支付需商户号）
3. **商品 → 供应商**：添加上游（智简魔方财务等），填 API 地址与密钥
4. **商品 → 目录**：从上游同步商品
5. **系统设置 → 邮件**：配置 SMTP（注册验证、找回密码依赖它）
6. **系统设置 → 币种与汇率**：如需多币种，启用并同步汇率

---

## 七、配 HTTPS（生产必须）

容器内部只跑 HTTP，TLS 由宿主机 Nginx 终止。

### 7.1 改端口只绑本机

编辑 `.env`：

```bash
API_PORT=127.0.0.1:8080
WWW_PORT=127.0.0.1:8081
CONSOLE_PORT=127.0.0.1:8082
ADMIN_PORT=127.0.0.1:8083
```

```bash
docker compose up -d    # 重建生效
```

这样 8080-8083 只监听本机，外部只能通过 Nginx 访问。

### 7.2 装 Nginx + Certbot

```bash
sudo apt update
sudo apt install -y nginx certbot python3-certbot-nginx
```

### 7.3 配置反代

```bash
sudo nano /etc/nginx/sites-available/turaidc
```

```nginx
# API
server {
    listen 80;
    server_name api.example.com;

    client_max_body_size 50m;   # 上传图片、备份文件需要

    location / {
        proxy_pass http://127.0.0.1:8080;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_read_timeout 300s;   # 导出/备份接口耗时长
    }
}

# 官网
server {
    listen 80;
    server_name www.example.com;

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
    server_name console.example.com;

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
    server_name admin.example.com;

    location / {
        proxy_pass http://127.0.0.1:8083;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
    }
}
```

```bash
sudo ln -s /etc/nginx/sites-available/turaidc /etc/nginx/sites-enabled/
sudo nginx -t && sudo systemctl reload nginx
```

### 7.4 申请证书

```bash
sudo certbot --nginx -d api.example.com -d www.example.com \
  -d console.example.com -d admin.example.com
```

Certbot 会自动改写 Nginx 配置加 443 与证书路径，并设置自动续期。

### 7.5 确认环境变量

`.env` 里四个地址必须是 `https://`，且 `SESSION_SECURE_COOKIE=true`：

```bash
APP_URL=https://api.example.com
FRONTEND_URL=https://www.example.com
CLIENT_CONSOLE_URL=https://console.example.com
ADMIN_URL=https://admin.example.com
SESSION_SECURE_COOKIE=true
```

改完重建（因为地址烧进了前端产物）：

```bash
docker compose up -d --build frontends
```

> **注意**：如果用的是 GHCR 预构建镜像，镜像里的地址是构建时定的。
> 要么用官方发布的镜像（地址是上游作者的域名，不能用），
> 要么自己构建。**生产环境几乎一定需要自己构建前端**。

---

## 八、日常运维

### 8.1 查看状态与日志

```bash
cd /opt/turaidc/deploy/docker

docker compose ps                    # 状态
docker compose logs -f app           # 后端日志
docker compose logs -f frontends     # 前端日志
docker compose logs --tail=100 app   # 最近 100 行
```

### 8.2 重启单个服务

```bash
docker compose restart app
```

### 8.3 升级

```bash
cd /opt/turaidc

# 1. 备份数据库（先做这个）
cd deploy/docker && ./backup.sh

# 2. 拉新代码
cd /opt/turaidc && git pull

# 3. 重建并启动（镜像会重新拉取或构建）
cd deploy/docker && docker compose pull && docker compose up -d

# 4. 迁移会在 app 启动时自动执行（entrypoint 检测到有数据时跑 migrate --force）
docker compose logs -f app
```

### 8.4 备份

`deploy/docker/backup.sh` 导出 MySQL：

```bash
cd /opt/turaidc/deploy/docker
./backup.sh
ls -lh backups/
```

建议加 cron 每天备份：

```bash
sudo crontab -e
```

```cron
# 每天凌晨 3 点备份
0 3 * * * cd /opt/turaidc/deploy/docker && ./backup.sh >> /var/log/turaidc-backup.log 2>&1
```

### 8.5 进入容器排查

```bash
# 进后端容器
docker compose exec app bash

# 跑 artisan 命令
docker compose exec app php artisan app:doctor
docker compose exec app php artisan migrate:status
docker compose exec app php artisan queue:work --once

# 进 MySQL
docker compose exec mysql mysql -uroot -p turaidc
```

### 8.6 定时任务

容器内已有 supervisord 管理 cron 与 queue worker，不需要宿主机配 crontab。确认：

```bash
docker compose exec app ps aux | grep -E "cron|queue"
```

---

## 九、常见问题

### 启动卡在 MySQL 初始化

首次初始化慢盘可能要 5 分钟。看日志：

```bash
docker compose logs mysql | tail -20
```

如果报密码相关错误，说明 `.env` 里的 `DB_PASSWORD` / `DB_ROOT_PASSWORD` 有特殊字符（双引号、反斜杠）。换掉后**必须先删数据卷**再重来：

```bash
docker compose down -v    # ⚠️ 会删掉数据库数据
docker compose up -d
```

### app 容器反复重启

```bash
docker compose logs app | tail -50
```

常见原因：

| 报错                                       | 原因                        | 解决           |
| ------------------------------------------ | --------------------------- | -------------- |
| `请修改 INSTALL_ADMIN_PASSWORD`            | 用了示例值                  | 改 `.env`      |
| `DB_PASSWORD 不能与 DB_ROOT_PASSWORD 相同` | 两密码一样                  | 改成不同值     |
| `APP_KEY` 相关                             | 手动设了 `APP_KEY` 环境变量 | 从 `.env` 删掉 |

### 页面能打开但登录不了

前端地址烧进了产物。检查：

```bash
# 看前端产物里的地址
docker compose exec frontends grep -ro "api\.example\.com" /usr/share/nginx/html/admin/ | head -3
```

如果显示的是 `example.com`，说明镜像用占位值构建的，必须重新构建。

### 8080 端口访问 502

```bash
docker compose ps          # app 是否 healthy
curl http://127.0.0.1:8080/api/health
```

app 不 healthy 就看日志。

### 忘记管理员密码

```bash
docker compose exec app php artisan tinker
```

```php
>>> $admin = App\Models\AdminUser::where('username','cerbo')->first();
>>> $admin->password = bcrypt('新密码');
>>> $admin->save();
```

### 重置整个环境（会删数据）

```bash
docker compose down -v
docker compose up -d
```

---

## 十、单域名部署（不用子域）

如果只有一台服务器一个域名，用路径区分：

```bash
APP_URL=https://example.com
FRONTEND_URL=https://example.com
CLIENT_CONSOLE_URL=https://example.com/console
ADMIN_URL=https://example.com/admin
```

Nginx 反代：

```nginx
server {
    listen 80;
    server_name example.com;
    client_max_body_size 50m;

    # 管理端
    location /admin {
        proxy_pass http://127.0.0.1:8083;
        proxy_set_header Host $host;
        proxy_set_header X-Forwarded-Proto $scheme;
    }

    # 控制台
    location /console {
        proxy_pass http://127.0.0.1:8082;
        proxy_set_header Host $host;
        proxy_set_header X-Forwarded-Proto $scheme;
    }

    # API（路径前缀 /api）
    location /api {
        proxy_pass http://127.0.0.1:8080;
        proxy_set_header Host $host;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_read_timeout 300s;
    }

    # 官网（兜底，放最后）
    location / {
        proxy_pass http://127.0.0.1:8081;
        proxy_set_header Host $host;
        proxy_set_header X-Forwarded-Proto $scheme;
    }
}
```

> 单域名时 `CLIENT_SESSION_COOKIE_DOMAIN` 留空。

---

## 十一、最小可用检查清单

部署完成后逐项确认：

```bash
# 1. 四个容器都 Up
docker compose ps

# 2. 健康检查通过
curl -s http://127.0.0.1:8080/api/health
curl -s http://127.0.0.1:8080/api/ready

# 3. 三个前端可访问
curl -sI http://127.0.0.1:8081 | head -1
curl -sI http://127.0.0.1:8082 | head -1
curl -sI http://127.0.0.1:8083 | head -1

# 4. 管理端能登录（浏览器打开 8083）
# 5. 后台能看到「商品 / 实例 / 用户 / 财务 / 工单 / 营销 / 站点 / 系统设置」

# 6. 定时任务在跑
docker compose exec app php artisan schedule:list
```

全部通过就算装好了。

---

## 附：一键脚本

把下面存成 `install.sh`，改掉前四个变量后执行：

```bash
#!/usr/bin/env bash
set -euo pipefail

API_URL="https://api.example.com"
WWW_URL="https://www.example.com"
CONSOLE_URL="https://console.example.com"
ADMIN_URL="https://admin.example.com"
ADMIN_PASS="$(openssl rand -base64 18 | tr -d '/+=' | head -c 18)"
DB_PASS="$(openssl rand -base64 18 | tr -d '/+=' | head -c 18)"
DB_ROOT_PASS="$(openssl rand -base64 18 | tr -d '/+=' | head -c 18)"

cd /opt/turaidc/deploy/docker
cp .env.example .env

sed -i \
  -e "s|^APP_URL=.*|APP_URL=${API_URL}|" \
  -e "s|^FRONTEND_URL=.*|FRONTEND_URL=${WWW_URL}|" \
  -e "s|^CLIENT_CONSOLE_URL=.*|CLIENT_CONSOLE_URL=${CONSOLE_URL}|" \
  -e "s|^ADMIN_URL=.*|ADMIN_URL=${ADMIN_URL}|" \
  -e "s|^INSTALL_ADMIN_PASSWORD=.*|INSTALL_ADMIN_PASSWORD=${ADMIN_PASS}|" \
  -e "s|^DB_PASSWORD=.*|DB_PASSWORD=${DB_PASS}|" \
  -e "s|^DB_ROOT_PASSWORD=.*|DB_ROOT_PASSWORD=${DB_ROOT_PASS}|" \
  .env

docker compose up -d

echo "等待初始化（首次约 3-5 分钟）..."
for i in $(seq 1 60); do
  if curl -fsS http://127.0.0.1:8080/api/ready >/dev/null 2>&1; then
    echo "就绪"
    break
  fi
  sleep 10
done

cat <<EOF

========== 部署完成 ==========
管理端：${ADMIN_URL}  （或 http://127.0.0.1:8083）
用户名：cerbo
密码：  ${ADMIN_PASS}

数据库用户密码：${DB_PASS}
数据库 root 密码：${DB_ROOT_PASS}

⚠️ 以上密码只显示这一次，请立即保存。
⚠️ 登录后台后立刻修改管理员密码。
==============================
EOF
```

---

## 附：端口与卷速查

| 项         | 值                                                                        |
| ---------- | ------------------------------------------------------------------------- |
| 容器名     | `turaidc-mysql` / `turaidc-redis` / `turaidc-app` / `turaidc-frontends`   |
| 端口       | 8080 API / 8081 官网 / 8082 控制台 / 8083 管理端                          |
| 数据卷     | `mysql-data` / `redis-data` / `app-storage` / `app-uploads` / `app-media` |
| 后端镜像   | `ghcr.io/<owner>/turaidc-app:<tag>`                                       |
| 前端镜像   | `ghcr.io/<owner>/turaidc-frontends:<tag>`                                 |
| 默认管理员 | `cerbo`                                                                   |
| 编排文件   | `deploy/docker/docker-compose.yml`                                        |
| 环境变量   | `deploy/docker/.env`                                                      |

数据卷在哪：

```bash
docker volume ls | grep turaidc
docker volume inspect turaidc_mysql-data
```
