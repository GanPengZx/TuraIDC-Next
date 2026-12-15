---
source: guide/deploy/ubuntu-docker.md
sourceHash: 4614da1f6c095d6fc17cdd9b72f76fa8c3c84484375eb835be59c7edd9320ca9
generated: zh-tw
---

<!-- 本檔案由 docs-i18n.mjs trad zh-tw 從 docs/guide/deploy/ubuntu-docker.md 產生，請勿手動編輯。 -->
# Ubuntu + Docker 部署 TuraIDC 完整指南

面向已裝好 Docker 的 Ubuntu 伺服器（22.04 / 24.04）。全程 4 個容器：MySQL 8、Redis 7、後端（PHP-FPM + Nginx + Cron）、前端三端合一（Nginx 三埠）。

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

## 二、獲取程式碼

### 方式 A：從 GitHub 拉取（推薦）

```bash
cd /opt
sudo git clone https://github.com/GanPengZx/TuraIDC-Next.git turaidc
sudo chown -R $USER:$USER /opt/turaidc
cd /opt/turaidc/deploy/docker
```

### 方式 B：只取部署檔案（不需要原始碼）

如果只想用預構建映象，只需 `deploy/docker/` 目錄：

```bash
mkdir -p /opt/turaidc && cd /opt/turaidc
# 从仓库下载 deploy/docker 下的四个文件：
#   docker-compose.yml
#   .env.example
#   backup.sh
# 以及 backend/ 和 frontends/ 子目录（本地构建时需要）
```

> 用**拉取模式**（第三節 2a）時只需要 `docker-compose.yml` + `.env`，不需要原始碼。

---

## 三、配置環境變數

```bash
cd /opt/turaidc/deploy/docker
cp .env.example .env
nano .env
```

### 必改的 6 項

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

### 密碼生成建議

```bash
# 生成三个强随机密码
openssl rand -base64 24 | tr -d '/+=' | head -c 24; echo
openssl rand -base64 24 | tr -d '/+=' | head -c 24; echo
openssl rand -base64 24 | tr -d '/+=' | head -c 24; echo
```

> **不要用雙引號 `"` 和反斜槓 `\`**，會破壞 `.env` 解析。

### 關鍵配置說明

| 變數                           | 說明                                                                              |
| ------------------------------ | --------------------------------------------------------------------------------- |
| `APP_KEY`                      | **不要設**。容器啟動時 entrypoint 自動生成並寫入 `backend/.env`。設了反而會被忽略 |
| `DB_HOST` / `REDIS_HOST`       | **留空** = 用編排內的 MySQL / Redis 容器（推薦）。填遠端地址 = 不啟動本地容器     |
| `SESSION_SECURE_COOKIE`        | HTTPS 環境 `true`，純 HTTP 除錯時 `false`                                         |
| `CLIENT_SESSION_COOKIE_DOMAIN` | 跨子域共享登入態時填 `.example.com`，單域留空                                     |
| `IMAGE_TAG`                    | 想用特定版本時填 `v0.6.0`，預設 `latest`                                          |

### 安全校驗（重要）

entrypoint 會檢測未修改的示例值並**拒絕啟動**：

```bash
# 以下值保持原样会导致启动失败
INSTALL_ADMIN_PASSWORD=PLEASE_CHANGE_THIS_TO_A_STRONG_PASSWORD
DB_PASSWORD=PLEASE_CHANGE_THIS_TO_A_STRONG_PASSWORD
DB_ROOT_PASSWORD=PLEASE_CHANGE_THIS_TO_A_DIFFERENT_STRONG_PASSWORD
```

---

## 四、為什麼 Docker 下看不到安裝嚮導

系統確實內建了 Web 安裝嚮導（`/install`），但 **Docker 部署下它一定打不開**。原因不是配置問題，是兩條初始化路徑互斥。

### 4.1 安裝嚮導長什麼樣

裸機 / 寶塔部署時訪問 `http://你的地址/install` 會看到四步向導：

| 步驟        | 內容                                            |
| ----------- | ----------------------------------------------- |
| 1. 環境檢測 | PHP 擴充套件、目錄許可權、`.env` 可寫性               |
| 2. 依賴測試 | 資料庫連通性、Redis 連通性（填了才測）          |
| 3. 站點配置 | 站點名、四個地址、資料庫、Redis、管理員賬號密碼 |
| 4. 執行安裝 | 寫 `.env` → 建庫 → 遷移 → 建管理員 → 寫安裝鎖   |

嚮導會自動生成 `APP_KEY`、建庫、匯入 schema、跑遷移、建立管理員，全程不需要手改檔案。

### 4.2 Docker 下為什麼打不開

三處機制疊加，導致嚮導在 Docker 裡必然返回 404：

**第一，容器啟動就初始化完了。** `entrypoint.sh` 檢測到空庫時直接跑 `install_db.py`，匯入 schema、跑遷移、建立管理員 `cerbo`。等你能訪問頁面時，資料庫已經裝好了。

**第二，嚮導靠「已安裝」判斷拒絕訪問。** `InstallService::isInstalled()` 的判定是：

```php
// 有安装锁，或管理员表里有任意一条记录，就认为已安装
return is_file($this->lockPath())
    || (Schema::hasTable('admin_users') && AdminUser::query()->exists());
```

`install_db.py` 建立了 `cerbo`，管理員表非空 → 判定為已安裝 → `/install` 返回 404。

**第三，entrypoint 每次啟動都覆蓋 `.env`。** 即使你繞過前兩條進了嚮導，它寫入的 `backend/.env` 也會在下次容器重啟時被 `entrypoint.sh` 的 `: > .env` 清空重建，配置源永遠只有 compose 的 `deploy/docker/.env`。

### 4.3 那 Docker 部署怎麼配

**答案：全在 `deploy/docker/.env` 裡配，不用嚮導。**

entrypoint 要求以下三個變數必須有值且不能是示例值，否則直接 `exit 1` 拒絕啟動：

```bash
INSTALL_ADMIN_PASSWORD=   # 管理员初始密码，install_db.py 用它建 cerbo
DB_PASSWORD=              # 应用连库密码
DB_ROOT_PASSWORD=         # MySQL root 密码（建库用）
```

加上四個站點地址，就是 Docker 部署需要你填的全部內容。詳見下一節。

> **如果你的目標是「用嚮導安裝」**，說明你要的是裸機部署，不是 Docker。參見 [裸機部署](bare-metal.md)——那種部署方式沒有 entrypoint 干預，嚮導可以完整走完四步。

### 4.4 兩種部署方式的對照

|                     | Docker 部署                        | 裸機 / 寶塔部署               |
| ------------------- | ---------------------------------- | ----------------------------- |
| 初始化者            | `entrypoint.sh` + `install_db.py`  | Web 安裝嚮導                  |
| 配置來源            | `deploy/docker/.env`               | 嚮導頁面，寫入 `backend/.env` |
| 需要手改檔案        | 是（一個 `.env`）                  | 否（全在網頁填）              |
| 管理員建立          | `cerbo` + `INSTALL_ADMIN_PASSWORD` | 嚮導第 3 步自填               |
| `/install` 能否訪問 | **不能**（已安裝）                 | 能（首次部署時）              |

---

## 五、啟動

### 方式 A：拉取預構建映象（推薦）

CI 已把映象推到 GHCR。先確認能拉：

```bash
# 公开包：直接拉
docker compose pull

# 私有包：先登录（用 GitHub Personal Access Token，需 read:packages 权限）
echo "你的_TOKEN" | docker login ghcr.io -u 你的GitHub用户名 --password-stdin
docker compose pull
```

啟動：

```bash
docker compose up -d
```

### 方式 B：本地構建（無映象倉庫時）

```bash
# 需要源码（整个仓库），构建约 10-20 分钟
docker compose up -d --build
```

> 本地構建時 `.env` 裡的 `APP_URL` 等四項會**燒進前端產物**（Vite 編譯期替換），改地址必須重新構建。

### 首次啟動會做什麼

1. 拉起 MySQL（首次初始化 3-5 分鐘，`start_period: 300s` 是給它留的餘量）
2. 拉起 Redis
3. `app` 容器檢測到空庫 → 執行 `install_db.py`：匯入 schema baseline、跑增量遷移、建立預設管理員
4. `frontends` 容器啟動 Nginx 三埠

### 觀察啟動過程

```bash
# 实时看 app 日志（初始化进度在这里）
docker compose logs -f app

# 全部服务状态（healthy 才是真的好了）
docker compose ps
```

預期 `docker compose ps` 輸出：

```
NAME               STATUS
turaidc-mysql      Up (healthy)
turaidc-redis      Up (healthy)
turaidc-app        Up (healthy)
turaidc-frontends  Up
```

### 驗證

```bash
curl http://127.0.0.1:8080/api/health    # {"status":"ok"} 之类
curl http://127.0.0.1:8080/api/ready     # 检查 DB/Cache/Storage/Scheduler
```

`/api/ready` 會逐項報告，任何一項 false 都說明沒裝好。

---

## 六、首次登入

### 管理員賬號

| 項     | 值                                   |
| ------ | ------------------------------------ |
| 地址   | `http://你的服务器IP:8083`           |
| 使用者名稱 | `cerbo`                              |
| 密碼   | `.env` 裡的 `INSTALL_ADMIN_PASSWORD` |

**登入後立刻改密碼**，然後刪掉 `.env` 裡的 `INSTALL_ADMIN_PASSWORD`（防止洩露）。

### 初始化清單

按順序做這幾件事：

1. **系統設定 → 站點資訊**：站點名、Logo、備案號
2. **系統設定 → 支付**：配置支付寶/微信支付外掛（微信支付需商戶號）
3. **商品 → 供應商**：新增上游（智簡魔方財務等），填 API 地址與金鑰
4. **商品 → 目錄**：從上游同步商品
5. **系統設定 → 郵件**：配置 SMTP（註冊驗證、找回密碼依賴它）
6. **系統設定 → 幣種與匯率**：如需多幣種，啟用並同步匯率

---

## 七、配 HTTPS（生產必須）

容器內部只跑 HTTP，TLS 由宿主機 Nginx 終止。

### 7.1 改埠只綁本機

編輯 `.env`：

```bash
API_PORT=127.0.0.1:8080
WWW_PORT=127.0.0.1:8081
CONSOLE_PORT=127.0.0.1:8082
ADMIN_PORT=127.0.0.1:8083
```

```bash
docker compose up -d    # 重建生效
```

這樣 8080-8083 只監聽本機，外部只能通過 Nginx 訪問。

### 7.2 裝 Nginx + Certbot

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

### 7.4 申請證書

```bash
sudo certbot --nginx -d api.example.com -d www.example.com \
  -d console.example.com -d admin.example.com
```

Certbot 會自動改寫 Nginx 配置加 443 與證書路徑，並設定自動續期。

### 7.5 確認環境變數

`.env` 裡四個地址必須是 `https://`，且 `SESSION_SECURE_COOKIE=true`：

```bash
APP_URL=https://api.example.com
FRONTEND_URL=https://www.example.com
CLIENT_CONSOLE_URL=https://console.example.com
ADMIN_URL=https://admin.example.com
SESSION_SECURE_COOKIE=true
```

改完重建（因為地址燒進了前端產物）：

```bash
docker compose up -d --build frontends
```

> **注意**：如果用的是 GHCR 預構建映象，映象裡的地址是構建時定的。
> 要麼用官方釋出的映象（地址是上游作者的域名，不能用），
> 要麼自己構建。**生產環境幾乎一定需要自己構建前端**。

---

## 八、日常運維

### 8.1 檢視狀態與日誌

```bash
cd /opt/turaidc/deploy/docker

docker compose ps                    # 状态
docker compose logs -f app           # 后端日志
docker compose logs -f frontends     # 前端日志
docker compose logs --tail=100 app   # 最近 100 行
```

### 8.2 重啟單個服務

```bash
docker compose restart app
```

### 8.3 升級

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

### 8.4 備份

`deploy/docker/backup.sh` 匯出 MySQL：

```bash
cd /opt/turaidc/deploy/docker
./backup.sh
ls -lh backups/
```

建議加 cron 每天備份：

```bash
sudo crontab -e
```

```cron
# 每天凌晨 3 点备份
0 3 * * * cd /opt/turaidc/deploy/docker && ./backup.sh >> /var/log/turaidc-backup.log 2>&1
```

### 8.5 進入容器排查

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

### 8.6 定時任務

容器內已有 supervisord 管理 cron 與 queue worker，不需要宿主機配 crontab。確認：

```bash
docker compose exec app ps aux | grep -E "cron|queue"
```

---

## 九、常見問題

### 啟動卡在 MySQL 初始化

首次初始化慢盤可能要 5 分鐘。看日誌：

```bash
docker compose logs mysql | tail -20
```

如果報密碼相關錯誤，說明 `.env` 裡的 `DB_PASSWORD` / `DB_ROOT_PASSWORD` 有特殊字元（雙引號、反斜槓）。換掉後**必須先刪資料卷**再重來：

```bash
docker compose down -v    # ⚠️ 会删掉数据库数据
docker compose up -d
```

### app 容器反覆重啟

```bash
docker compose logs app | tail -50
```

常見原因：

| 報錯                                       | 原因                        | 解決           |
| ------------------------------------------ | --------------------------- | -------------- |
| `请修改 INSTALL_ADMIN_PASSWORD`            | 用了示例值                  | 改 `.env`      |
| `DB_PASSWORD 不能与 DB_ROOT_PASSWORD 相同` | 兩密碼一樣                  | 改成不同值     |
| `APP_KEY` 相關                             | 手動設了 `APP_KEY` 環境變數 | 從 `.env` 刪掉 |

### 頁面能開啟但登入不了

前端地址燒進了產物。檢查：

```bash
# 看前端产物里的地址
docker compose exec frontends grep -ro "api\.example\.com" /usr/share/nginx/html/admin/ | head -3
```

如果顯示的是 `example.com`，說明映象用佔位值構建的，必須重新構建。

### 8080 埠訪問 502

```bash
docker compose ps          # app 是否 healthy
curl http://127.0.0.1:8080/api/health
```

app 不 healthy 就看日誌。

### 忘記管理員密碼

```bash
docker compose exec app php artisan tinker
```

```php
>>> $admin = App\Models\AdminUser::where('username','cerbo')->first();
>>> $admin->password = bcrypt('新密码');
>>> $admin->save();
```

### 重置整個環境（會刪資料）

```bash
docker compose down -v
docker compose up -d
```

---

## 十、單域名部署（不用子域）

如果只有一臺伺服器一個域名，用路徑區分：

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

> 單域名時 `CLIENT_SESSION_COOKIE_DOMAIN` 留空。

---

## 十一、最小可用檢查清單

部署完成後逐項確認：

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

全部通過就算裝好了。

---

## 附：一鍵指令碼

把下面存成 `install.sh`，改掉前四個變數後執行：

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

## 附：埠與卷速查

| 項         | 值                                                                        |
| ---------- | ------------------------------------------------------------------------- |
| 容器名     | `turaidc-mysql` / `turaidc-redis` / `turaidc-app` / `turaidc-frontends`   |
| 埠       | 8080 API / 8081 官網 / 8082 控制台 / 8083 管理端                          |
| 資料卷     | `mysql-data` / `redis-data` / `app-storage` / `app-uploads` / `app-media` |
| 後端映象   | `ghcr.io/<owner>/turaidc-app:<tag>`                                       |
| 前端映象   | `ghcr.io/<owner>/turaidc-frontends:<tag>`                                 |
| 預設管理員 | `cerbo`                                                                   |
| 編排檔案   | `deploy/docker/docker-compose.yml`                                        |
| 環境變數   | `deploy/docker/.env`                                                      |

資料卷在哪：

```bash
docker volume ls | grep turaidc
docker volume inspect turaidc_mysql-data
```
