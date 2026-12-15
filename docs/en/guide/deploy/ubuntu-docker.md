---
source: guide/deploy/ubuntu-docker.md
sourceHash: 1b6040760ebe7d3c81b705a65262623f74c7acbea54be9cf11762941623c7662
translatedAt: 2026-12-15
---

# Deploying TuraIDC on Ubuntu with Docker

For Ubuntu 22.04 / 24.04 servers with Docker already installed. Four containers total: MySQL 8, Redis 7, backend (PHP-FPM + Nginx + Cron), and a combined frontend image (Nginx on three ports).

---

## 1. Prerequisites

### 1.1 Verify Docker

```bash
docker --version          # 需要 24.0+
docker compose version    # 需要 v2.20+（远程 DB 模式的 required:false 依赖这个版本）
```

If `docker compose` (with a space) is unavailable, substitute `docker-compose` throughout.

### 1.2 Open ports

| Port | Service        |
| ---- | -------------- |
| 8080 | API (backend)  |
| 8081 | Website        |
| 8082 | Client console |
| 8083 | Admin panel    |

```bash
sudo ufw allow 8080,8081,8082,8083/tcp
sudo ufw reload
```

> In production, expose only 80/443 and reverse-proxy these four ports (see section 8).

### 1.3 Prepare domains (recommended)

The four addresses must be **distinct** and use the **same scheme**:

```
api.example.com       → 8080
www.example.com       → 8081
console.example.com   → 8082
admin.example.com     → 8083
```

A single domain with path prefixes also works, but the website and console still need separate ports, which complicates the proxy. Subdomains are simpler.

---

## 2. Get the code

### Option A: clone from GitHub (recommended)

```bash
cd /opt
sudo git clone https://github.com/GanPengZx/TuraIDC-Next.git turaidc
sudo chown -R $USER:$USER /opt/turaidc
cd /opt/turaidc/deploy/docker
```

### Option B: deployment files only

For pull-mode deployments you only need `docker-compose.yml`, `.env.example`, and `backup.sh` from `deploy/docker/`. Local builds also need the `backend/` and `frontends/` subdirectories plus the repository source.

```bash
mkdir -p /opt/turaidc && cd /opt/turaidc
# 从仓库下载 deploy/docker 下的四个文件：
#   docker-compose.yml
#   .env.example
#   backup.sh
# 以及 backend/ 和 frontends/ 子目录（本地构建时需要）
```

---

## 3. Configure environment variables

```bash
cd /opt/turaidc/deploy/docker
cp .env.example .env
nano .env
```

### Six mandatory changes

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

### Password generation

Generate strong passwords:

```bash
# 生成三个强随机密码
openssl rand -base64 24 | tr -d '/+=' | head -c 24; echo
openssl rand -base64 24 | tr -d '/+=' | head -c 24; echo
openssl rand -base64 24 | tr -d '/+=' | head -c 24; echo
```

> Avoid `"` and `\` in passwords — they break `.env` parsing.

### Key settings

| Variable                       | Notes                                                                                                                 |
| ------------------------------ | --------------------------------------------------------------------------------------------------------------------- |
| `APP_KEY`                      | **Do not set.** The entrypoint generates it on first boot and writes it to `backend/.env`. Setting it here is ignored |
| `DB_HOST` / `REDIS_HOST`       | **Leave empty** to use the bundled containers (recommended). Fill in a remote address to skip the local container     |
| `SESSION_SECURE_COOKIE`        | `true` behind HTTPS, `false` for plain-HTTP debugging                                                                 |
| `CLIENT_SESSION_COOKIE_DOMAIN` | Parent domain like `.example.com` to share login state across subdomains                                              |
| `IMAGE_TAG`                    | Pin a version such as `v0.6.0`; defaults to `latest`                                                                  |

### Startup guards

The entrypoint refuses to start when sample values are left unchanged:

```bash
# 以下值保持原样会导致启动失败
INSTALL_ADMIN_PASSWORD=PLEASE_CHANGE_THIS_TO_A_STRONG_PASSWORD
DB_PASSWORD=PLEASE_CHANGE_THIS_TO_A_STRONG_PASSWORD
DB_ROOT_PASSWORD=PLEASE_CHANGE_THIS_TO_A_DIFFERENT_STRONG_PASSWORD
```

---

## 4. Why the install wizard is unavailable under Docker

The system does ship a web installer at `/install`, but **it can never open in a Docker deployment**. This is not a configuration problem — the two initialization paths are mutually exclusive.

### 4.1 What the wizard looks like

On a bare-metal or BT Panel deployment, visiting `http://YOUR_HOST/install` shows a four-step wizard:

| Step                  | Content                                                                           |
| --------------------- | --------------------------------------------------------------------------------- |
| 1. Environment check  | PHP extensions, directory permissions, `.env` writability                         |
| 2. Dependency test    | Database connectivity, Redis connectivity (only if provided)                      |
| 3. Site configuration | Site name, four addresses, database, Redis, admin credentials                     |
| 4. Install            | Writes `.env` → creates database → migrates → creates admin → writes install lock |

The wizard generates `APP_KEY`, creates the database, imports the schema, runs migrations and creates the admin — no manual file editing at all.

### 4.2 Why it returns 404 under Docker

Three mechanisms combine to make the wizard unreachable:

**First, the container initializes before you can reach a page.** `entrypoint.sh` detects an empty database and runs `install_db.py` directly, importing the schema, running migrations and creating admin `cerbo`. By the time the page is reachable, the database is already installed.

**Second, the wizard refuses installed sites.** `InstallService::isInstalled()` decides like this:

```php
// Installed if the lock file exists OR the admin table has any row
return is_file($this->lockPath())
    || (Schema::hasTable('admin_users') && AdminUser::query()->exists());
```

`install_db.py` creates `cerbo`, so the admin table is non-empty → considered installed → `/install` returns 404.

**Third, the entrypoint overwrites `.env` on every boot.** Even if you bypassed the first two, the wizard's `backend/.env` would be truncated and rebuilt by `: > .env` on the next restart. The only configuration source is the compose `deploy/docker/.env`.

### 4.3 So how do you configure Docker

**Answer: entirely in `deploy/docker/.env`, no wizard involved.**

The entrypoint requires these three variables to be set and not left at sample values, otherwise it exits with `exit 1`:

```bash
INSTALL_ADMIN_PASSWORD=   # initial admin password; install_db.py uses it for cerbo
DB_PASSWORD=              # application database password
DB_ROOT_PASSWORD=         # MySQL root password (used to create the database)
```

Together with the four site addresses, that is everything Docker needs from you. See the next section.

> **If your goal is to install via the wizard**, you actually want a bare-metal deployment, not Docker. See [Bare-metal deployment](bare-metal.md) — there is no entrypoint interference there and the wizard completes all four steps.

### 4.4 Comparing the two deployment styles

|                         | Docker deployment                  | Bare metal / BT Panel                  |
| ----------------------- | ---------------------------------- | -------------------------------------- |
| Initializer             | `entrypoint.sh` + `install_db.py`  | Web install wizard                     |
| Config source           | `deploy/docker/.env`               | Wizard page, written to `backend/.env` |
| Manual file editing     | Yes (one `.env`)                   | No (all in the browser)                |
| Admin creation          | `cerbo` + `INSTALL_ADMIN_PASSWORD` | Chosen in wizard step 3                |
| Is `/install` reachable | **No** (already installed)         | Yes (first deployment)                 |

---

## 5. Start

### Option A: pull prebuilt images (recommended)

```bash
# 公开包：直接拉
docker compose pull

# 私有包：先登录（用 GitHub Personal Access Token，需 read:packages 权限）
echo "你的_TOKEN" | docker login ghcr.io -u 你的GitHub用户名 --password-stdin
docker compose pull
```

```bash
docker compose up -d
```

### Option B: build locally

```bash
# 需要源码（整个仓库），构建约 10-20 分钟
docker compose up -d --build
```

> With a local build the four URLs are **baked into the frontend bundle** at compile time (Vite replaces `import.meta.env.VITE_*`). Changing an address requires a rebuild.

### What happens on first boot

1. MySQL starts (first-time initialization takes 3-5 minutes; `start_period: 300s` accounts for this)
2. Redis starts
3. The `app` container detects an empty database and runs `install_db.py`: imports the schema baseline, applies migrations, creates the default admin
4. The `frontends` container starts Nginx on three ports

### Watch the startup

```bash
# 实时看 app 日志（初始化进度在这里）
docker compose logs -f app

# 全部服务状态（healthy 才是真的好了）
docker compose ps
```

Expected:

```
NAME               STATUS
turaidc-mysql      Up (healthy)
turaidc-redis      Up (healthy)
turaidc-app        Up (healthy)
turaidc-frontends  Up
```

### Verify

```bash
curl http://127.0.0.1:8080/api/health    # {"status":"ok"} 之类
curl http://127.0.0.1:8080/api/ready     # 检查 DB/Cache/Storage/Scheduler
```

`/api/ready` reports each dependency individually; any `false` means the install is incomplete.

---

## 6. First login

### Admin account

| Item     | Value                                |
| -------- | ------------------------------------ |
| URL      | `http://SERVER_IP:8083`              |
| Username | `cerbo`                              |
| Password | `INSTALL_ADMIN_PASSWORD` from `.env` |

**Change the password immediately after logging in**, then remove `INSTALL_ADMIN_PASSWORD` from `.env`.

### Initial setup checklist

1. **System settings → Site info**: name, logo, ICP filing number
2. **System settings → Payment**: configure Alipay / WeChat Pay plugins (WeChat Pay needs a merchant ID)
3. **Products → Suppliers**: add upstream providers (ZJMF Finance etc.) with API URL and key
4. **Products → Catalog**: sync products from upstream
5. **System settings → Mail**: configure SMTP (registration and password reset depend on it)
6. **System settings → Currencies**: enable multi-currency and sync rates if needed

---

## 7. HTTPS (required in production)

Containers serve plain HTTP; TLS terminates on the host Nginx.

### 7.1 Bind ports to localhost

Edit `.env`:

```bash
API_PORT=127.0.0.1:8080
WWW_PORT=127.0.0.1:8081
CONSOLE_PORT=127.0.0.1:8082
ADMIN_PORT=127.0.0.1:8083
```

```bash
docker compose up -d    # 重建生效
```

### 7.2 Install Nginx + Certbot

```bash
sudo apt update
sudo apt install -y nginx certbot python3-certbot-nginx
```

### 7.3 Reverse proxy config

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

### 7.4 Issue certificates

```bash
sudo certbot --nginx -d api.example.com -d www.example.com \
  -d console.example.com -d admin.example.com
```

Certbot rewrites the config for 443 and installs automatic renewal.

### 7.5 Update the environment

All four URLs must use `https://` and `SESSION_SECURE_COOKIE=true`:

```bash
APP_URL=https://api.example.com
FRONTEND_URL=https://www.example.com
CLIENT_CONSOLE_URL=https://console.example.com
ADMIN_URL=https://admin.example.com
SESSION_SECURE_COOKIE=true
```

Rebuild the frontend because addresses are compiled in:

```bash
docker compose up -d --build frontends
```

> Prebuilt GHCR images contain whatever addresses they were built with. In production you almost always need to build the frontend yourself.

---

## 8. Day-to-day operations

### Logs and status

```bash
cd /opt/turaidc/deploy/docker

docker compose ps                    # 状态
docker compose logs -f app           # 后端日志
docker compose logs -f frontends     # 前端日志
docker compose logs --tail=100 app   # 最近 100 行
```

### Restart one service

```bash
docker compose restart app
```

### Upgrade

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

### Backups

```bash
cd /opt/turaidc/deploy/docker
./backup.sh
ls -lh backups/
```

Schedule it:

```bash
sudo crontab -e
```

### Inside the containers

```cron
# 每天凌晨 3 点备份
0 3 * * * cd /opt/turaidc/deploy/docker && ./backup.sh >> /var/log/turaidc-backup.log 2>&1
```

### Scheduled tasks

Supervisord inside the `app` container already runs cron and the queue workers; no host crontab is needed.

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

```bash
docker compose exec app ps aux | grep -E "cron|queue"
```

---

## 9. Troubleshooting

### MySQL initialization hangs

First-time initialization can take 5 minutes on slow disks:

```bash
docker compose logs mysql | tail -20
```

Password errors usually mean `DB_PASSWORD` / `DB_ROOT_PASSWORD` contain `"` or `\`. Fix the values, then wipe the volume before retrying:

```bash
docker compose down -v    # ⚠️ 会删掉数据库数据
docker compose up -d
```

### The app container restarts repeatedly

```bash
docker compose logs app | tail -50
```

| Message                                    | Cause                       | Fix                   |
| ------------------------------------------ | --------------------------- | --------------------- |
| `请修改 INSTALL_ADMIN_PASSWORD`            | Sample value in use         | Edit `.env`           |
| `DB_PASSWORD 不能与 DB_ROOT_PASSWORD 相同` | Identical passwords         | Use different values  |
| `APP_KEY` errors                           | `APP_KEY` set as an env var | Remove it from `.env` |

### Pages load but login fails

Addresses are compiled into the frontend. Check the bundle:

```bash
# 看前端产物里的地址
docker compose exec frontends grep -ro "api\.example\.com" /usr/share/nginx/html/admin/ | head -3
```

If you see `example.com`, the image was built with placeholder values and must be rebuilt.

### 502 on port 8080

```bash
docker compose ps          # app 是否 healthy
curl http://127.0.0.1:8080/api/health
```

If `app` is not healthy, read its logs.

### Forgot the admin password

```bash
docker compose exec app php artisan tinker
```

```php
>>> $admin = App\Models\AdminUser::where('username','cerbo')->first();
>>> $admin->password = bcrypt('新密码');
>>> $admin->save();
```

### Full reset (destroys data)

```bash
docker compose down -v
docker compose up -d
```

---

## 10. Single-domain deployment

```bash
APP_URL=https://example.com
FRONTEND_URL=https://example.com
CLIENT_CONSOLE_URL=https://example.com/console
ADMIN_URL=https://example.com/admin
```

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

Leave `CLIENT_SESSION_COOKIE_DOMAIN` empty for single-domain setups.

---

## 11. Minimal acceptance checks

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

Then log in at port 8083 and confirm the sidebar shows Products / Services / Users / Finance / Tickets / Marketing / Site / System settings.

---

## Appendix: one-shot install script

Save as , edit the four URLs, then run it:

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

## Appendix: quick reference

| Item             | Value                                                                     |
| ---------------- | ------------------------------------------------------------------------- |
| Containers       | `turaidc-mysql` / `turaidc-redis` / `turaidc-app` / `turaidc-frontends`   |
| Ports            | 8080 API / 8081 website / 8082 console / 8083 admin                       |
| Volumes          | `mysql-data` / `redis-data` / `app-storage` / `app-uploads` / `app-media` |
| Backend image    | `ghcr.io/<owner>/turaidc-app:<tag>`                                       |
| Frontend image   | `ghcr.io/<owner>/turaidc-frontends:<tag>`                                 |
| Default admin    | `cerbo`                                                                   |
| Compose file     | `deploy/docker/docker-compose.yml`                                        |
| Environment file | `deploy/docker/.env`                                                      |

```bash
docker volume ls | grep turaidc
docker volume inspect turaidc_mysql-data
```
