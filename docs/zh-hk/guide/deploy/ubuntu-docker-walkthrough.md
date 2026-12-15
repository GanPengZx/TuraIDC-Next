---
source: guide/deploy/ubuntu-docker-walkthrough.md
sourceHash: a3b4626f5117c1ad243f7606f1872a5c570e2c92ff344837b8d12101a0b7271b
generated: zh-hk
---

<!-- 本檔案由 docs-i18n.mjs trad zh-hk 從 docs/guide/deploy/ubuntu-docker-walkthrough.md 產生，請勿手動編輯。 -->
# TuraIDC 完整部署操作過程（Ubuntu + Docker）

從零到能登錄管理端，一條條命令照着敲。全程約 20-30 分鐘（首次拉鏡像/構建更久）。

約定：`$` 開頭是要你敲的命令，`#` 開頭是註釋，不要敲。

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

## 第 1 步：準備伺服器

### 1.1 更新系統（可選但推薦）

```bash
sudo apt update && sudo apt upgrade -y
```

### 1.2 安裝必要工具

```bash
sudo apt install -y git curl openssl
```

### 1.3 開放端口

如果開了 ufw：

```bash
sudo ufw allow 22/tcp
sudo ufw allow 8080,8081,8082,8083/tcp
sudo ufw reload
sudo ufw status
```

**雲伺服器還要去控制台的安全組放行這些端口**，ufw 只管系統層。

> 生產環境建議只放行 22/80/443，用 Nginx 反代（見第 7 步）。先按上面開放是為了方便第一次驗證。

---

## 第 2 步：拉取代碼

```bash
cd /opt
sudo git clone https://github.com/GanPengZx/TuraIDC-Next.git turaidc
sudo chown -R $USER:$USER /opt/turaidc
cd /opt/turaidc
```

確認代碼在：

```bash
ls -1
```

應該能看到 `backend/`、`deploy/`、`frontend-admin-v3/` 等目錄。

進入部署目錄：

```bash
cd /opt/turaidc/deploy/docker
ls -1
```

應該看到：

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

### 3.1 複製模板

```bash
cp .env.example .env
```

### 3.2 生成三個強密碼

```bash
echo "管理员密码: $(openssl rand -base64 24 | tr -d '/+=' | head -c 24)"
echo "数据库密码: $(openssl rand -base64 24 | tr -d '/+=' | head -c 24)"
echo "root密码:   $(openssl rand -base64 24 | tr -d '/+=' | head -c 24)"
```

**把這三行輸出記下來**，下一步要用。密碼裡不會出現 `"` 和 `\`（已用 `tr` 過濾）。

### 3.3 編輯配置

```bash
nano .env
```

需要改這 7 項（其餘保持默認）：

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

### 3.4 關鍵説明

**必須保持不變**（除非你清楚後果）：

```bash
DB_HOST=            # 留空 = 用容器内 MySQL
REDIS_HOST=         # 留空 = 用容器内 Redis
```

**絕對不要設**：

```bash
# APP_KEY 不要在这里设！容器启动时自动生成
# 设了会被忽略，还会让 entrypoint 的生成逻辑失效
```

**沒有域名怎麼辦**：

臨時用 IP 也能跑，但四個地址必須互不相同。因為端口不同，可以用同一 IP 加不同端口：

```bash
APP_URL=http://1.2.3.4:8080
FRONTEND_URL=http://1.2.3.4:8081
CLIENT_CONSOLE_URL=http://1.2.3.4:8082
ADMIN_URL=http://1.2.3.4:8083
```

同時把：

```bash
SESSION_SECURE_COOKIE=false    # 纯 HTTP 必须改成 false
```

> 用 IP + 端口只能自己測試。正式對外必須配域名和 HTTPS，否則前端路由和 CORS 會出問題。

### 3.5 驗證配置格式

```bash
grep -E "^(APP_URL|FRONTEND_URL|CLIENT_CONSOLE_URL|ADMIN_URL|INSTALL_ADMIN_PASSWORD|DB_PASSWORD|DB_ROOT_PASSWORD)=" .env
```

確認：

- 四項地址都以 `http://` 或 `https://` 開頭
- 三個密碼都不再是 `PLEASE_CHANGE_THIS_TO_A_STRONG_PASSWORD`
- `DB_PASSWORD` 與 `DB_ROOT_PASSWORD` 不同

---

## 第 4 步：啟動

### 4.0 先説清楚：Docker 下沒有安裝嚮導

如果你預期像寶塔那樣打開 `/install` 一步步裝，這裡要糾正預期：**Docker 部署下 `/install` 一定返回 404**。

三處機制疊加導致：

1. **容器啟動就裝完了** —— `entrypoint.sh` 檢測到空庫直接跑 `install_db.py`，導入 schema、跑遷移、建管理員 `cerbo`
2. **嚮導拒絕已安裝的站點** —— `isInstalled()` 判定「有安裝鎖 或 `admin_users` 表非空」，`cerbo` 一建出來就命中
3. **entrypoint 每次啟動覆蓋 `.env`** —— 即使繞過前兩條，嚮導寫的 `backend/.env` 也會被下次啟動的 `: > .env` 清空重建

**所以 Docker 部署的配置全部在 `deploy/docker/.env` 裡做**（第 3 步已完成）。啟動後直接登錄，不需要任何安裝頁面。

> **如果你就是想用安裝嚮導**：那是裸機 / 寶塔部署的場景，見 [裸機部署](bare-metal.md) 的 4.3 節。那種方式沒有 entrypoint 干預，嚮導能完整走完四步。

### 4.1 選擇構建方式

**方式 A：本地構建（推薦，域名是你自己的必須用這個）**

```bash
cd /opt/turaidc/deploy/docker
docker compose up -d --build
```

首次構建要 10-20 分鐘（裝 pnpm 依賴 + 構建三個前端）。去泡杯茶。

**方式 B：拉取預構建鏡像（需要 CI 已推送鏡像，且鏡像地址與你的域名一致）**

```bash
docker compose pull
docker compose up -d
```

> 説明：前端地址在**構建時**燒進產物。官方預構建鏡像裡的地址是上游作者的域名，**你用不了**。
> 除非你自己配了 GitHub Variables 並觸發了構建，否則請用方式 A。

### 4.2 觀察啟動

新開一個終端窗口：

```bash
cd /opt/turaidc/deploy/docker
docker compose logs -f app
```

首次啟動你會看到：

```
[entrypoint] 生成 backend/.env
[entrypoint] 等待 MySQL 就绪...
[entrypoint] 空库，执行 install_db.py 全量初始化（首次运行会创建默认管理员 cerbo）...
[entrypoint] 初始化完成
```

`install_db.py` 階段需要 1-3 分鐘（導入 schema + 遷移）。

看到 `初始化完成` 後按 `Ctrl+C` 退出日誌。

### 4.3 確認容器狀態

```bash
docker compose ps
```

期望輸出：

```
NAME               IMAGE                          STATUS
turaidc-mysql      mysql:8.0                      Up (healthy)
turaidc-redis      redis:7-alpine                 Up (healthy)
turaidc-app        .../turaidc-app:latest         Up (healthy)
turaidc-frontends  .../turaidc-frontends:latest   Up
```

**必須都是 `Up`，前三個要 `(healthy)`。**

如果 `app` 顯示 `Restarting`，跳到第 9 步排查。

---

## 第 5 步：驗證

### 5.1 健康檢查

```bash
curl -s http://127.0.0.1:8080/api/health
```

期望：`{"code":0,"data":{"status":"ok"}}` 之類。

```bash
curl -s http://127.0.0.1:8080/api/ready
```

期望：逐項報告 DB / Cache / Storage / Scheduler 都為 `true`。任何一項 `false` 説明沒裝好。

### 5.2 前端可訪問

```bash
curl -sI http://127.0.0.1:8081 | head -1
curl -sI http://127.0.0.1:8082 | head -1
curl -sI http://127.0.0.1:8083 | head -1
```

期望都是 `HTTP/1.1 200 OK`。

### 5.3 確認前端地址正確（重要）

```bash
docker compose exec frontends grep -ro "yourdomain\.com" /usr/share/nginx/html/admin/ | head -3
```

把 `yourdomain.com` 換成你實際的域名。有輸出説明地址正確燒進去了。

如果輸出為空或顯示 `example.com`，説明構建時地址沒傳進去，必須重新構建：

```bash
docker compose build --no-cache frontends
docker compose up -d frontends
```

---

## 第 6 步：首次登錄

### 6.1 打開管理端

瀏覽器訪問：

```
http://你的服务器IP:8083
```

如果你配了域名和反代，用 `https://admin.yourdomain.com`。

### 6.2 登錄

| 項     | 值                                   |
| ------ | ------------------------------------ |
| 用戶名 | `cerbo`                              |
| 密碼   | `.env` 裡的 `INSTALL_ADMIN_PASSWORD` |

### 6.3 立刻改密碼

登錄後：右上角頭像 → 個人設置 → 修改密碼。

改完後，從 `.env` 裡刪掉或清空 `INSTALL_ADMIN_PASSWORD`：

```bash
cd /opt/turaidc/deploy/docker
nano .env
# 把 INSTALL_ADMIN_PASSWORD=xxx 改成 INSTALL_ADMIN_PASSWORD=
```

> 這個變量只在空庫首次初始化時生效。清空後不會影響已創建的賬號，
> 但如果哪天重建數據庫，沒有它就無法初始化。

---

## 第 7 步：初始化業務配置

按順序做完這些，系統才真正可用。

### 7.1 站點信息

管理端 → **站點** → **站點設置**

- 站點名稱
- Logo（上傳）
- 備案號
- 客服聯繫方式

### 7.2 郵件（必須配）

管理端 → **系統設置** → **郵件**

沒配郵件的話：註冊驗證、找回密碼、工單通知全部失效。

需要：SMTP 伺服器、端口、賬號、密碼、發件人地址。

配完點「發送測試郵件」驗證。

### 7.3 支付

管理端 → **系統設置** → **支付**

按需配置：

- 支付寶（當面付 / 電腦網站支付）
- 微信支付（需要商戶號 + APIv3 密鑰 + 證書）
- 易支付 / GorixPay 等第三方

配完在「支付方式展示」裡啟用對應渠道。

### 7.4 供應商（上游）

管理端 → **商品** → **供應商**

添加上游：

- 類型：智簡魔方財務（ZJMF）
- API 地址：上游面板地址
- 賬號 / 密鑰

保存後點「測試連接」確認通。

### 7.5 商品

管理端 → **商品** → **商品目錄**

從上游同步商品，或手動創建。

### 7.6 幣種（可選）

管理端 → **系統設置** → **幣種與匯率**

- 本位幣默認 CNY
- 如需多幣種，啟用並同步匯率
- 匯率接口需要 API Key（或手工錄入）

### 7.7 運維告警（強烈建議）

管理端 → **系統設置** → **告警**

配置企業微信 / 釘釘 / 飛書 webhook。

配完點「測試發送」確認能收到。這樣上游餘額不足、開通失敗、支付回調異常時你會第一時間知道。

---

## 第 8 步：配 HTTPS（生產必須）

只有 IP + HTTP 的部署不能對外。這一步做完才算生產可用。

### 8.1 改端口只綁本機

```bash
cd /opt/turaidc/deploy/docker
nano .env
```

把四個端口改成只監聽本機：

```bash
API_PORT=127.0.0.1:8080
WWW_PORT=127.0.0.1:8081
CONSOLE_PORT=127.0.0.1:8082
ADMIN_PORT=127.0.0.1:8083
```

```bash
docker compose up -d
```

驗證外部無法直接訪問（應該超時）：

```bash
# 从另一台机器执行
curl -m 5 http://你的服务器IP:8080/api/health
```

### 8.2 裝 Nginx 和 Certbot

```bash
sudo apt install -y nginx certbot python3-certbot-nginx
```

### 8.3 配置 DNS

去域名商控制台添加四條 A 記錄，都指向伺服器 IP：

```
api.yourdomain.com       A    你的IP
www.yourdomain.com       A    你的IP
console.yourdomain.com   A    你的IP
admin.yourdomain.com     A    你的IP
```

驗證解析生效：

```bash
dig +short api.yourdomain.com
```

應該輸出你的伺服器 IP。

### 8.4 寫 Nginx 配置

```bash
sudo nano /etc/nginx/sites-available/turaidc
```

粘貼（把 `yourdomain.com` 換成你的域名）：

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

啟用：

```bash
sudo ln -s /etc/nginx/sites-available/turaidc /etc/nginx/sites-enabled/
sudo rm -f /etc/nginx/sites-enabled/default
sudo nginx -t
sudo systemctl reload nginx
```

`nginx -t` 必須顯示 `syntax is ok` 和 `test is successful`。

### 8.5 申請證書

```bash
sudo certbot --nginx -d api.yourdomain.com -d www.yourdomain.com \
  -d console.yourdomain.com -d admin.yourdomain.com
```

按提示輸入電郵、同意協議、選擇是否重定向 HTTP 到 HTTPS（選 2 重定向）。

Certbot 會自動改寫 Nginx 配置加 443 與證書路徑。

驗證自動續期：

```bash
sudo certbot renew --dry-run
```

### 8.6 確認環境變量

```bash
cd /opt/turaidc/deploy/docker
grep -E "^(APP_URL|FRONTEND_URL|CLIENT_CONSOLE_URL|ADMIN_URL|SESSION_SECURE_COOKIE)=" .env
```

必須是：

```bash
APP_URL=https://api.yourdomain.com
FRONTEND_URL=https://www.yourdomain.com
CLIENT_CONSOLE_URL=https://console.yourdomain.com
ADMIN_URL=https://admin.yourdomain.com
SESSION_SECURE_COOKIE=true
```

如果不是，改完**重新構建前端**（地址燒在產物裡）：

```bash
docker compose build frontends
docker compose up -d frontends
```

### 8.7 最終驗證

```bash
curl -sI https://api.yourdomain.com/api/health | head -1
curl -sI https://www.yourdomain.com | head -1
curl -sI https://console.yourdomain.com | head -1
curl -sI https://admin.yourdomain.com | head -1
```

全部 `200` 就成功了。然後用 `https://admin.yourdomain.com` 登錄。

---

## 第 9 步：排查（出問題時看這裡）

### 9.1 app 容器反覆重啟

```bash
docker compose logs app | tail -50
```

對照報錯：

| 報錯關鍵字                                 | 原因                        | 解決                                     |
| ------------------------------------------ | --------------------------- | ---------------------------------------- |
| `请修改 INSTALL_ADMIN_PASSWORD`            | 用了示例值                  | 改 `.env`                                |
| `DB_PASSWORD 不能与 DB_ROOT_PASSWORD 相同` | 兩密碼一樣                  | 改成不同值                               |
| `APP_KEY`                                  | 手動設了 `APP_KEY` 環境變量 | 從 `.env` 刪掉這行                       |
| `Access denied for user`                   | 數據庫密碼不一致            | 見 9.2                                   |
| `Connection refused` 到 mysql              | MySQL 還沒就緒              | 等幾分鐘，看 `docker compose logs mysql` |

### 9.2 數據庫密碼改錯了

MySQL 容器的密碼只在**首次初始化**時寫入數據卷。改了 `.env` 裡的密碼但沒刪卷，會一直認證失敗。

解決（**會刪除所有數據**）：

```bash
cd /opt/turaidc/deploy/docker
docker compose down -v
docker compose up -d
```

如果已有重要數據，不要用 `-v`，改為進容器改密碼：

```bash
docker compose exec mysql mysql -uroot -p
```

```sql
ALTER USER 'turaidc'@'%' IDENTIFIED BY '新密码';
FLUSH PRIVILEGES;
```

然後同步改 `.env` 裡的 `DB_PASSWORD`。

### 9.3 MySQL 初始化卡住

首次初始化在慢盤上要 5 分鐘。看進度：

```bash
docker compose logs mysql | tail -20
```

看到 `ready for connections` 就是好了。

### 9.4 頁面能打開但登錄不了

**這是最常見的問題，原因一定是前端地址沒燒對。**

```bash
docker compose exec frontends grep -ro "example\.com" /usr/share/nginx/html/ | head -5
```

如果有輸出（説明用了佔位值），重新構建：

```bash
docker compose build --no-cache frontends
docker compose up -d frontends
```

再檢查瀏覽器控制台（F12 → Console / Network），看請求打到了哪個地址。

### 9.5 8080 端口 502

```bash
docker compose ps                    # app 是否 healthy
curl http://127.0.0.1:8080/api/health
docker compose logs app | tail -30
```

app 不 healthy 就看日誌。

### 9.6 忘記管理員密碼

```bash
docker compose exec app php artisan tinker
```

```php
>>> $a = App\Models\AdminUser::where('username','cerbo')->first();
>>> $a->password = bcrypt('新密码123456');
>>> $a->save();
>>> exit
```

### 9.7 端口被佔用

```bash
sudo ss -tlnp | grep -E "8080|8081|8082|8083"
```

有衝突就改 `.env` 裡的端口：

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

## 第 10 步：日常運維

### 10.1 查看狀態

```bash
cd /opt/turaidc/deploy/docker
docker compose ps
```

### 10.2 看日誌

```bash
docker compose logs -f app           # 后端，实时
docker compose logs --tail=100 app   # 最近 100 行
docker compose logs -f frontends     # 前端
docker compose logs -f mysql         # 数据库
```

### 10.3 重啟

```bash
docker compose restart app           # 只重启后端
docker compose restart               # 重启全部
```

### 10.4 備份

```bash
cd /opt/turaidc/deploy/docker
./backup.sh
```

默認保留 14 天。指定天數：

```bash
./backup.sh 30
```

備份文件在 `backups/turaidc-YYYYMMDD_HHMMSS.sql.gz`。

驗證備份可用：

```bash
ls -lh backups/
gzip -t backups/最新的文件.sql.gz && echo "备份完整"
```

### 10.5 自動備份

```bash
sudo crontab -e
```

加一行：

```cron
0 3 * * * cd /opt/turaidc/deploy/docker && ./backup.sh 30 >> /var/log/turaidc-backup.log 2>&1
```

### 10.6 恢復備份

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

### 10.7 升級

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

### 10.8 進容器

```bash
docker compose exec app bash                      # 后端 shell
docker compose exec app php artisan app:doctor    # 系统自检
docker compose exec app php artisan migrate:status
docker compose exec app php artisan schedule:list
docker compose exec mysql mysql -uroot -p turaidc # 数据库
```

### 10.9 確認定時任務在跑

```bash
docker compose exec app ps aux | grep -E "cron|queue"
```

應該看到 cron 和 queue worker 進程。容器內已用 supervisord 管理，不需要宿主機配 crontab。

---

## 完整命令速查（複製粘貼版）

改掉 `yourdomain.com` 和密碼，從頭到尾一次跑完：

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

## 檢查清單（部署完成後逐項打勾）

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

## 附：目錄與端口對照

| 項         | 值                                                                        |
| ---------- | ------------------------------------------------------------------------- |
| 代碼目錄   | `/opt/turaidc`                                                            |
| 部署目錄   | `/opt/turaidc/deploy/docker`                                              |
| 配置文件   | `/opt/turaidc/deploy/docker/.env`                                         |
| 備份目錄   | `/opt/turaidc/deploy/docker/backups`                                      |
| 容器名     | `turaidc-mysql` / `turaidc-redis` / `turaidc-app` / `turaidc-frontends`   |
| 默認端口   | 8080 API / 8081 官網 / 8082 控制台 / 8083 管理端                          |
| 默認管理員 | `cerbo`                                                                   |
| 數據卷     | `mysql-data` / `redis-data` / `app-storage` / `app-uploads` / `app-media` |

查數據卷實際位置：

```bash
docker volume inspect deploy_docker_mysql-data 2>/dev/null || docker volume ls | grep turaidc
```
