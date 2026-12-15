---
source: guide/deploy/ubuntu-docker-walkthrough.md
sourceHash: a3b4626f5117c1ad243f7606f1872a5c570e2c92ff344837b8d12101a0b7271b
translatedAt: 2026-12-15
---

# TuraIDC Complete Deployment Walkthrough (Ubuntu + Docker)

From zero to a working admin login, one command at a time. Takes about 20-30 minutes (longer on the first image pull/build).

Conventions: lines starting with `$` are commands to run, `#` starts a comment.

---

## Step 0: Prerequisites

### 0.1 Check Docker

```bash
docker --version
docker compose version
```

Requirements:

- Docker **24.0+**
- Docker Compose **v2.20+** (older versions fail on the `required: false` dependency used by remote-database mode)

If `docker compose version` reports `command not found`, try the hyphenated form:

```bash
docker-compose --version
```

If that works, replace every `docker compose` below with `docker-compose`.

### 0.2 Check system resources

```bash
free -h
df -h /
nproc
```

Minimums:

| Item   | Minimum | Recommended |
| ------ | ------- | ----------- |
| Memory | 2 GB    | 4 GB        |
| Disk   | 20 GB   | 40 GB       |
| CPU    | 1 core  | 2 cores     |

With less than 2 GB of memory MySQL 8 is likely to be OOM-killed.

### 0.3 Confirm sudo access

```bash
sudo -v
```

No error means you have it.

---

## Step 1: Prepare the server

### 1.1 Update the system (optional but recommended)

```bash
sudo apt update && sudo apt upgrade -y
```

### 1.2 Install required tools

```bash
sudo apt install -y git curl openssl
```

### 1.3 Open ports

If ufw is enabled:

```bash
sudo ufw allow 22/tcp
sudo ufw allow 8080,8081,8082,8083/tcp
sudo ufw reload
sudo ufw status
```

**Cloud providers also need these ports opened in their security group.** ufw only covers the OS layer.

> In production, expose only 22/80/443 and reverse-proxy (see Step 8). Opening them now makes the first verification easier.

---

## Step 2: Get the code

```bash
cd /opt
sudo git clone https://github.com/GanPengZx/TuraIDC-Next.git turaidc
sudo chown -R $USER:$USER /opt/turaidc
cd /opt/turaidc
```

Confirm the checkout:

```bash
ls -1
```

You should see `backend/`, `deploy/`, `frontend-admin-v3/` and similar.

Enter the deployment directory:

```bash
cd /opt/turaidc/deploy/docker
ls -1
```

Expected:

```
.env.example
README.md
backend/
backup.sh
docker-compose.yml
frontends/
```

---

## Step 3: Generate configuration

### 3.1 Copy the template

```bash
cp .env.example .env
```

### 3.2 Generate three strong passwords

```bash
echo "管理员密码: $(openssl rand -base64 24 | tr -d '/+=' | head -c 24)"
echo "数据库密码: $(openssl rand -base64 24 | tr -d '/+=' | head -c 24)"
echo "root密码:   $(openssl rand -base64 24 | tr -d '/+=' | head -c 24)"
```

**Write down all three lines** — the next step needs them. The `tr` filter guarantees no `"` or `\`.

### 3.3 Edit the configuration

```bash
nano .env
```

Change these seven entries (leave the rest as-is):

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

Save and exit: `Ctrl+O` → `Enter` → `Ctrl+X`.

### 3.4 Key notes

**Keep these unchanged** unless you know the consequences:

```bash
DB_HOST=            # 留空 = 用容器内 MySQL
REDIS_HOST=         # 留空 = 用容器内 Redis
```

**Never set this**:

```bash
# APP_KEY 不要在这里设！容器启动时自动生成
# 设了会被忽略，还会让 entrypoint 的生成逻辑失效
```

**No domain yet**: an IP works for testing, but the four addresses must still differ. Since the ports differ, use the same IP with different ports:

```bash
APP_URL=http://1.2.3.4:8080
FRONTEND_URL=http://1.2.3.4:8081
CLIENT_CONSOLE_URL=http://1.2.3.4:8082
ADMIN_URL=http://1.2.3.4:8083
```

Also set:

```bash
SESSION_SECURE_COOKIE=false    # 纯 HTTP 必须改成 false
```

> IP + port is for your own testing only. Public deployments need a domain and HTTPS, otherwise frontend routing and CORS break.

### 3.5 Validate the configuration

```bash
grep -E "^(APP_URL|FRONTEND_URL|CLIENT_CONSOLE_URL|ADMIN_URL|INSTALL_ADMIN_PASSWORD|DB_PASSWORD|DB_ROOT_PASSWORD)=" .env
```

Confirm:

- All four addresses start with `http://` or `https://`
- None of the three passwords is still `PLEASE_CHANGE_THIS_TO_A_STRONG_PASSWORD`
- `DB_PASSWORD` differs from `DB_ROOT_PASSWORD`

---

## Step 4: Start

### 4.0 First, about the install wizard

If you expected to open `/install` and click through the setup like BT Panel does, reset that expectation: **under Docker, `/install` always returns 404**.

Three mechanisms combine to cause this:

1. **The container finishes installing on boot** — `entrypoint.sh` detects an empty database and runs `install_db.py` directly: schema import, migrations, admin `cerbo`
2. **The wizard refuses installed sites** — `isInstalled()` treats "lock file exists OR `admin_users` has any row" as installed, and `cerbo` satisfies the second
3. **The entrypoint overwrites `.env` on every boot** — even bypassing the first two, the wizard's `backend/.env` is truncated and rebuilt by `: > .env` on restart

**So all Docker configuration happens in `deploy/docker/.env`** (done in Step 3). After startup you log in directly; no install page is involved.

> **If you specifically want the install wizard**: that is a bare-metal / BT Panel scenario. See section 4.3 of [Bare-metal deployment](bare-metal.md) — no entrypoint interference there, so the wizard completes all four steps.

### 4.1 Choose a build method

**Option A: build locally (recommended — required if the domain is yours)**

```bash
cd /opt/turaidc/deploy/docker
docker compose up -d --build
```

The first build takes 10-20 minutes (installing pnpm dependencies plus building three frontends).

**Option B: pull prebuilt images (only if CI pushed images matching your domain)**

```bash
docker compose pull
docker compose up -d
```

> Frontend addresses are **compiled into the bundle at build time**. Prebuilt images from upstream contain the upstream author's domain, which **will not work for you**.
> Unless you configured GitHub Variables and triggered a build yourself, use Option A.

### 4.2 Watch startup

In a second terminal:

```bash
cd /opt/turaidc/deploy/docker
docker compose logs -f app
```

On first boot you will see:

```
[entrypoint] 生成 backend/.env
[entrypoint] 等待 MySQL 就绪...
[entrypoint] 空库，执行 install_db.py 全量初始化（首次运行会创建默认管理员 cerbo）...
[entrypoint] 初始化完成
```

The `install_db.py` phase takes 1-3 minutes (schema import plus migrations).

Press `Ctrl+C` after `初始化完成`.

### 4.3 Confirm container status

```bash
docker compose ps
```

Expected:

```
NAME               IMAGE                          STATUS
turaidc-mysql      mysql:8.0                      Up (healthy)
turaidc-redis      redis:7-alpine                 Up (healthy)
turaidc-app        .../turaidc-app:latest         Up (healthy)
turaidc-frontends  .../turaidc-frontends:latest   Up
```

**All must be `Up`; the first three must be `(healthy)`.**

If `app` shows `Restarting`, jump to Step 9.

---

## Step 5: Verify

### 5.1 Health checks

```bash
curl -s http://127.0.0.1:8080/api/health
```

Expected: something like `{"code":0,"data":{"status":"ok"}}`.

```bash
curl -s http://127.0.0.1:8080/api/ready
```

Expected: each of DB / Cache / Storage / Scheduler reported as `true`. Any `false` means the install is incomplete.

### 5.2 Frontends reachable

```bash
curl -sI http://127.0.0.1:8081 | head -1
curl -sI http://127.0.0.1:8082 | head -1
curl -sI http://127.0.0.1:8083 | head -1
```

All should return `HTTP/1.1 200 OK`.

### 5.3 Confirm the frontend addresses (important)

```bash
docker compose exec frontends grep -ro "yourdomain\.com" /usr/share/nginx/html/admin/ | head -3
```

Replace `yourdomain.com` with your actual domain. Output means the address was baked in correctly.

Empty output, or `example.com`, means the build used placeholders. Rebuild:

```bash
docker compose build --no-cache frontends
docker compose up -d frontends
```

---

## Step 6: First login

### 6.1 Open the admin panel

Browse to:

```
http://你的服务器IP:8083
```

With a domain and reverse proxy, use `https://admin.yourdomain.com`.

### 6.2 Sign in

| Item     | Value                                |
| -------- | ------------------------------------ |
| Username | `cerbo`                              |
| Password | `INSTALL_ADMIN_PASSWORD` from `.env` |

### 6.3 Change the password immediately

Avatar (top right) → Profile → Change password.

Then clear the variable in `.env`:

```bash
cd /opt/turaidc/deploy/docker
nano .env
# 把 INSTALL_ADMIN_PASSWORD=xxx 改成 INSTALL_ADMIN_PASSWORD=
```

> This variable only matters when initializing an empty database. Clearing it does not affect existing accounts,
> but a future database rebuild would need it again.

---

## Step 7: Configure the business

Do these in order — the system is not usable before them.

### 7.1 Site information

Admin → **Site** → **Site settings**

- Site name
- Logo (upload)
- ICP filing number
- Support contact details

### 7.2 Mail (mandatory)

Admin → **System settings** → **Mail**

Without mail, registration verification, password reset and ticket notifications all fail.

You need: SMTP host, port, account, password, from address.

Click "Send test email" afterwards to confirm.

### 7.3 Payment

Admin → **System settings** → **Payment**

Configure what you need:

- Alipay (face-to-face / web payment)
- WeChat Pay (merchant ID + APIv3 key + certificate)
- Third parties such as YiPay / GorixPay

Then enable the corresponding channels under "Payment method display".

### 7.4 Suppliers (upstream)

Admin → **Products** → **Suppliers**

Add an upstream:

- Type: ZJMF Finance
- API URL: upstream panel address
- Account / key

Click "Test connection" after saving.

### 7.5 Products

Admin → **Products** → **Product catalog**

Sync from upstream or create manually.

### 7.6 Currencies (optional)

Admin → **System settings** → **Currencies & rates**

- Base currency defaults to CNY
- Enable multi-currency and sync rates if needed
- The rate API needs a key (or enter rates manually)

### 7.7 Ops alerts (strongly recommended)

Admin → **System settings** → **Alerts**

Configure WeCom / DingTalk / Feishu webhooks.

Click "Send test" afterwards. You then learn immediately about low upstream balance, provisioning failures and payment callback errors.

---

## Step 8: HTTPS (required in production)

An IP + HTTP deployment is not production-ready. This step completes it.

### 8.1 Bind ports to localhost

```bash
cd /opt/turaidc/deploy/docker
nano .env
```

Change the four ports to listen on localhost only:

```bash
API_PORT=127.0.0.1:8080
WWW_PORT=127.0.0.1:8081
CONSOLE_PORT=127.0.0.1:8082
ADMIN_PORT=127.0.0.1:8083
```

```bash
docker compose up -d
```

Verify external access is blocked (should time out):

```bash
# 从另一台机器执行
curl -m 5 http://你的服务器IP:8080/api/health
```

### 8.2 Install Nginx and Certbot

```bash
sudo apt install -y nginx certbot python3-certbot-nginx
```

### 8.3 Configure DNS

Add four A records at your registrar, all pointing at the server IP:

```
api.yourdomain.com       A    你的IP
www.yourdomain.com       A    你的IP
console.yourdomain.com   A    你的IP
admin.yourdomain.com     A    你的IP
```

Verify resolution:

```bash
dig +short api.yourdomain.com
```

It should print your server IP.

### 8.4 Write the Nginx config

```bash
sudo nano /etc/nginx/sites-available/turaidc
```

Paste (replace `yourdomain.com`):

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

Enable it:

```bash
sudo ln -s /etc/nginx/sites-available/turaidc /etc/nginx/sites-enabled/
sudo rm -f /etc/nginx/sites-enabled/default
sudo nginx -t
sudo systemctl reload nginx
```

`nginx -t` must report `syntax is ok` and `test is successful`.

### 8.5 Issue certificates

```bash
sudo certbot --nginx -d api.yourdomain.com -d www.yourdomain.com \
  -d console.yourdomain.com -d admin.yourdomain.com
```

Enter your email, accept the terms, and choose redirect (option 2) when asked.

Certbot rewrites the config for 443 and the certificate paths.

Verify renewal:

```bash
sudo certbot renew --dry-run
```

### 8.6 Confirm environment variables

```bash
cd /opt/turaidc/deploy/docker
grep -E "^(APP_URL|FRONTEND_URL|CLIENT_CONSOLE_URL|ADMIN_URL|SESSION_SECURE_COOKIE)=" .env
```

Must be:

```bash
APP_URL=https://api.yourdomain.com
FRONTEND_URL=https://www.yourdomain.com
CLIENT_CONSOLE_URL=https://console.yourdomain.com
ADMIN_URL=https://admin.yourdomain.com
SESSION_SECURE_COOKIE=true
```

If not, fix them and **rebuild the frontend** (addresses are baked in):

```bash
docker compose build frontends
docker compose up -d frontends
```

### 8.7 Final verification

```bash
curl -sI https://api.yourdomain.com/api/health | head -1
curl -sI https://www.yourdomain.com | head -1
curl -sI https://console.yourdomain.com | head -1
curl -sI https://admin.yourdomain.com | head -1
```

All `200` means success. Then log in at `https://admin.yourdomain.com`.

---

## Step 9: Troubleshooting

### 9.1 The app container restarts repeatedly

```bash
docker compose logs app | tail -50
```

| Keyword                                    | Cause                       | Fix                                          |
| ------------------------------------------ | --------------------------- | -------------------------------------------- |
| `请修改 INSTALL_ADMIN_PASSWORD`            | Sample value in use         | Edit `.env`                                  |
| `DB_PASSWORD 不能与 DB_ROOT_PASSWORD 相同` | Identical passwords         | Use different values                         |
| `APP_KEY`                                  | `APP_KEY` set as an env var | Remove that line from `.env`                 |
| `Access denied for user`                   | Database password mismatch  | See 9.2                                      |
| `Connection refused` to mysql              | MySQL not ready yet         | Wait, then check `docker compose logs mysql` |

### 9.2 Wrong database password

The MySQL container writes its password only on **first initialization**. Changing `.env` without wiping the volume causes permanent auth failures.

Fix (**deletes all data**):

```bash
cd /opt/turaidc/deploy/docker
docker compose down -v
docker compose up -d
```

With data you must keep, do not use `-v`; change the password inside the container instead:

```bash
docker compose exec mysql mysql -uroot -p
```

```sql
ALTER USER 'turaidc'@'%' IDENTIFIED BY '新密码';
FLUSH PRIVILEGES;
```

Then update `DB_PASSWORD` in `.env` to match.

### 9.3 MySQL initialization hangs

First-time initialization takes up to 5 minutes on slow disks:

```bash
docker compose logs mysql | tail -20
```

`ready for connections` means it is done.

### 9.4 Pages load but login fails

**This is the most common issue and it always means the frontend addresses were not baked in correctly.**

```bash
docker compose exec frontends grep -ro "example\.com" /usr/share/nginx/html/ | head -5
```

Any output means placeholders were used. Rebuild:

```bash
docker compose build --no-cache frontends
docker compose up -d frontends
```

Then check the browser console (F12 → Console / Network) to see which address requests hit.

### 9.5 502 on port 8080

```bash
docker compose ps                    # app 是否 healthy
curl http://127.0.0.1:8080/api/health
docker compose logs app | tail -30
```

If `app` is unhealthy, read its logs.

### 9.6 Forgot the admin password

```bash
docker compose exec app php artisan tinker
```

```php
>>> $a = App\Models\AdminUser::where('username','cerbo')->first();
>>> $a->password = bcrypt('新密码123456');
>>> $a->save();
>>> exit
```

### 9.7 Port already in use

```bash
sudo ss -tlnp | grep -E "8080|8081|8082|8083"
```

On conflict, change the ports in `.env`:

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

## Step 10: Day-to-day operations

### 10.1 Check status

```bash
cd /opt/turaidc/deploy/docker
docker compose ps
```

### 10.2 Read logs

```bash
docker compose logs -f app           # 后端，实时
docker compose logs --tail=100 app   # 最近 100 行
docker compose logs -f frontends     # 前端
docker compose logs -f mysql         # 数据库
```

### 10.3 Restart

```bash
docker compose restart app           # 只重启后端
docker compose restart               # 重启全部
```

### 10.4 Backups

```bash
cd /opt/turaidc/deploy/docker
./backup.sh
```

Keeps 14 days by default. Specify a retention period:

```bash
./backup.sh 30
```

Files land in `backups/turaidc-YYYYMMDD_HHMMSS.sql.gz`.

Verify a backup:

```bash
ls -lh backups/
gzip -t backups/最新的文件.sql.gz && echo "备份完整"
```

### 10.5 Automatic backups

```bash
sudo crontab -e
```

Add:

```cron
0 3 * * * cd /opt/turaidc/deploy/docker && ./backup.sh 30 >> /var/log/turaidc-backup.log 2>&1
```

### 10.6 Restore a backup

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

### 10.7 Upgrade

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

### 10.8 Inside the containers

```bash
docker compose exec app bash                      # 后端 shell
docker compose exec app php artisan app:doctor    # 系统自检
docker compose exec app php artisan migrate:status
docker compose exec app php artisan schedule:list
docker compose exec mysql mysql -uroot -p turaidc # 数据库
```

### 10.9 Confirm scheduled tasks are running

```bash
docker compose exec app ps aux | grep -E "cron|queue"
```

You should see cron and queue worker processes. Supervisord manages them inside the container; no host crontab is needed.

---

## Full command cheat sheet (copy-paste)

Replace `yourdomain.com`, then run top to bottom:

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

## Checklist (tick after deployment)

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

All ticked means the delivery is complete.

---

## Appendix: directories and ports

| Item                 | Value                                                                     |
| -------------------- | ------------------------------------------------------------------------- |
| Code directory       | `/opt/turaidc`                                                            |
| Deployment directory | `/opt/turaidc/deploy/docker`                                              |
| Config file          | `/opt/turaidc/deploy/docker/.env`                                         |
| Backup directory     | `/opt/turaidc/deploy/docker/backups`                                      |
| Containers           | `turaidc-mysql` / `turaidc-redis` / `turaidc-app` / `turaidc-frontends`   |
| Default ports        | 8080 API / 8081 website / 8082 console / 8083 admin                       |
| Default admin        | `cerbo`                                                                   |
| Volumes              | `mysql-data` / `redis-data` / `app-storage` / `app-uploads` / `app-media` |

Find the volume location:

```bash
docker volume inspect deploy_docker_mysql-data 2>/dev/null || docker volume ls | grep turaidc
```
