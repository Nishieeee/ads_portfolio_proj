# Deployment Guide — PHP App on Render + MySQL on Aiven

Target stack (all $0):

```
Visitor ──HTTPS──▶ Render Web Service (Docker: php:8.3-apache) ──TLS/PDO──▶ Aiven MySQL (free, 1 GB)
                        │
                        ├─ /              → portfolio (index.php)
                        ├─ /admin/        → CMS (session login)
                        └─ /api/...       → REST API (api/index.php via .htaccess)
```

- **App host:** Render (Free Web Service, Docker runtime)
- **Database:** Aiven for MySQL (Free plan, real MySQL 8 — triggers/procedures supported)
- **Code changes needed to deploy:** none beyond what is already committed (`Dockerfile`, `render.yaml`, env-based `Config/database.php`, `.htaccess` hardening, admin login gate)

Local XAMPP keeps working unchanged: when the `DB_*` variables are unset, `Config/database.php` falls back to `localhost:3306`, database `portfolio_cms`, user `root`, empty password.

---

## 0. Prerequisites

- [ ] Git repository pushed to GitHub
- [ ] Render account (sign up with GitHub) — https://dashboard.render.com
- [ ] Aiven account — https://console.aiven.io
- [ ] Command Prompt (`cmd`) on Windows; `mysql.exe` ships with XAMPP at `C:\xampp\mysql\bin\mysql.exe`

---

## 1. Push the project to GitHub

```powershell
cd C:\xampp\htdocs\myprojects\ads_portfolio_proj
git status
git add .
git commit -m "Prepare deployment: env DB config, Docker, admin auth gate, hardening"
git push
```

Notes:

- `portfolio_data.json` is gitignored and `.dockerignore`d — the server will not use it in production.
- `portfolio_cms.sql`, `Config/`, `App/`, `tests/`, `scripts/` are blocked from the web by the root `.htaccess` and excluded from the Docker image where noted. Keep `portfolio_cms.sql` in the repo — you need it for the next step.

---

## 2. Create the Aiven MySQL database

### 2.1 Create the service

1. Go to https://console.aiven.io → **Create service**.
2. Choose **MySQL**.
3. Plan: **Free** (1 GB storage, 1 CPU, 1 GB RAM — no backups on free plan).
4. Cloud/region: **AWS ap-southeast-1 (Singapore)** (closest to the Philippines) or any region close to Render's Singapore region.
5. Service name: `portfolio-mysql` → **Create service**.
6. Wait until status is **Running** (~2–5 minutes).

### 2.2 Collect the connection details

Open the service → **Overview** → **Connection information**. Copy:

| Aiven field | Value looks like | Maps to env var |
|---|---|---|
| Host | `mysql-1a2b3c4d-portfolio-aiven.a.aivencloud.com` | `DB_HOST` |
| Port | `12345` (5-digit, **not** 3306) | `DB_PORT` |
| User | `avnadmin` | `DB_USER` |
| Password | `AVNS_xxxxxxxxxxxx` | `DB_PASS` |
| Database | `defaultdb` | `DB_NAME` |

Also on the Overview page, download the **CA Certificate** (optional fallback — see §5).

> Do **not** paste these values into any file in the repo. They go only into Render's Environment settings.

### 2.3 Import the schema

`portfolio_cms.sql` starts with `CREATE DATABASE portfolio_cms; USE portfolio_cms;` which the Aiven admin user may not be allowed to run. Create a stripped copy `import.sql` (without those two lines) and import straight into `defaultdb`.

**Step 1 — strip the two lines (PowerShell):**

```powershell
cd C:\xampp\htdocs\myprojects\ads_portfolio_proj
$text = (Get-Content portfolio_cms.sql -Raw -Encoding UTF8) -replace '(?m)^(CREATE DATABASE|USE )[^\r\n]*\r?\n', ''
[IO.File]::WriteAllText("$PWD\import.sql", $text, (New-Object Text.UTF8Encoding($false)))
```

**Step 2 — import (run in `cmd`, not PowerShell):**

```bat
cd /d C:\xampp\htdocs\myprojects\ads_portfolio_proj
C:\xampp\mysql\bin\mysql.exe -h <DB_HOST> -P <DB_PORT> -u avnadmin -p --ssl --default-character-set=utf8mb4 defaultdb < import.sql
```

- Enter the Aiven password when prompted.
- `--ssl` is required by Aiven (XAMPP ships the MariaDB client; if you use an Oracle MySQL client instead, use `--ssl-mode=REQUIRED`).
- Expected result: no output (success). Warnings about `--ssl` being preferred are fine.

**Step 3 — verify (run in `cmd`):**

```bat
C:\xampp\mysql\bin\mysql.exe -h <DB_HOST> -P <DB_PORT> -u avnadmin -p --ssl defaultdb -e "SHOW TABLES; SELECT COUNT(*) AS projects FROM my_projects; SELECT username FROM admin_users;"
```

Expected: 11 tables, a project count, and one `admin` user.

**Step 4 — delete the temporary file:**

```powershell
Remove-Item import.sql
```

> Alternative: use a GUI (HeidiSQL, DBeaver, MySQL Workbench) — connect with the same host/port/user/password, TLS required, open `defaultdb`, paste the contents of `portfolio_cms.sql` **minus the first two lines**, run.

---

## 3. Deploy the app on Render

### 3.1 Create the web service

1. https://dashboard.render.com → **New +** → **Web Service**.
2. **Connect** your GitHub repo (grant access if prompted).
3. Settings:

| Field | Value |
|---|---|
| Name | `portfolio-cms` |
| Language / Runtime | **Docker** (auto-detected from `Dockerfile`) |
| Region | **Singapore** |
| Branch | `main` |
| Root Directory | *(leave blank)* |
| Instance Type | **Free** |
| Health Check Path | `/` |

Do **not** set a build command or start command — the `Dockerfile` `CMD` handles Apache and the `$PORT` binding.

### 3.2 Set the environment variables

In the same page, open **Environment Variables** (or afterwards: Service → **Environment** → **Add Environment Variable**) and add all six:

| Key | Value | Where it comes from |
|---|---|---|
| `DB_HOST` | `mysql-....aivencloud.com` | Aiven Overview → Host |
| `DB_PORT` | `12345` | Aiven Overview → Port |
| `DB_NAME` | `defaultdb` | Aiven Overview → Database |
| `DB_USER` | `avnadmin` | Aiven Overview → User |
| `DB_PASS` | `AVNS_...` | Aiven Overview → Password |
| `DB_SSL_CA` | `/etc/ssl/certs/ca-certificates.crt` | fixed path, exists in the Docker image |

`DB_SSL_CA` tells `Config/database.php` to connect with TLS and verify Aiven's certificate against the system CA bundle baked into `php:8.3-apache`.

> Prefer a file? The repo contains `render.yaml`. Dashboard → **New +** → **Blueprint** → pick the repo → fill the six values when prompted. Equivalent result; pick one method, not both.

### 3.3 Deploy

1. Click **Create Web Service** / **Deploy**.
2. Watch **Logs**: Docker build (~1–2 min) → Apache starts → `Your service is live`.
3. Note your URL: `https://portfolio-cms-xxxx.onrender.com`.

On first request after 15 minutes of inactivity, Render spins the instance back up (~50 s loading page). This is normal for the free plan — see §6 to keep it warm.

---

## 4. Verify everything works

Run these in `cmd` (or open in a browser):

| Check | Command / URL | Expected |
|---|---|---|
| Public site | `curl -i https://<app>.onrender.com/` | `200`, portfolio HTML |
| API + DB | `curl https://<app>.onrender.com/api/projects` | JSON `{"success":true,...,"data":[...]}` from Aiven |
| Contact form | Submit the form on the site | Success toast; message appears in Admin → Inquiries |
| Admin login page | `https://<app>.onrender.com/admin/` | Login card (no CMS data in the HTML source) |
| Login | `admin` / `adminpassword123` | Reloads into the dashboard |
| Write round-trip | Edit a field (e.g. tagline) → Save → refresh `/` | Change visible on the public site |
| Logout | Sidebar → **Log out** | Returns to login page; `/admin/` no longer shows data |
| SQL blocked | `curl -i https://<app>.onrender.com/portfolio_cms.sql` | `403` |
| Source blocked | `curl -i https://<app>.onrender.com/Config/database.php` | `403` |
| Tests blocked | `curl -i https://<app>.onrender.com/tests/` | `403` |

Disable the fallback check: if `/` shows the **old static portfolio content** instead of the Aiven data, the DB connection failed and `index.php` silently used `portfolio_data.json` (not shipped in the image — so a broken DB shows the built-in defaults instead). Check Render **Logs** for `[Database] Connection failed: ...`.

---

## 5. Rotate the admin password (do this immediately after first login)

The seeded password `adminpassword123` is in the public repo. Replace it.

**Step 1 — generate a bcrypt hash locally:**

```powershell
C:\xampp\php\php.exe -r "echo password_hash('YourNewStrongPassword!', PASSWORD_BCRYPT), PHP_EOL;"
```

Copy the output (`$2y$10$...`).

**Step 2 — update the database (run in `cmd`):**

```bat
C:\xampp\mysql\bin\mysql.exe -h <DB_HOST> -P <DB_PORT> -u avnadmin -p --ssl defaultdb -e "UPDATE admin_users SET password_hash='<HASH>', auth_token=NULL, token_expires_at=NULL WHERE username='admin';"
```

**Step 3 — kill existing sessions:** Render Dashboard → service → **Manual Deploy** → **Deploy latest commit** (restarts the instance, wiping `/tmp` sessions). Then log in with the new password.

If you forget the password later, repeat Step 1–2.

---

## 6. Optional: keep the free service warm

Render Free spins down after 15 minutes without traffic, and the next visitor waits ~50 s.

1. Create a free account at https://cron-job.org.
2. **Create cronjob**:
   - URL: `https://<app>.onrender.com/api/projects`
   - Schedule: every **10 minutes** (or 14 minutes), 24/7 — or restrict to 06:00–23:59 Asia/Manila to save instance hours.
3. Save and enable.

Budget math: 24/7 uptime = 31 × 24 = **744 h/month** against Render's **750 free instance-hours** — it fits, but a 06:00–24:00 window (~558 h) leaves a comfortable margin. If hours run out, Render suspends free services until the next month.

---

## 7. Troubleshooting

| Symptom | Cause | Fix |
|---|---|---|
| Logs show `[Database] Connection failed: getaddrinfo` | Wrong `DB_HOST` | Copy Host from Aiven Overview (no `https://`, no port) |
| `Connection refused` / timeout | Wrong `DB_PORT` | Use the 5-digit port, not 3306 |
| `Access denied for user 'avnadmin'` | Wrong `DB_PASS` / `DB_USER` | Re-copy password; special characters are fine as-is in Render |
| `Unknown database '...'` | `DB_NAME` wrong | Use `defaultdb` unless you created another database on Aiven |
| `SSL connection error` / `certificate verify failed` | CA bundle mismatch | Download **CA Certificate** from Aiven Overview → save as `Config/certs/aiven-ca.pem` in the repo → set `DB_SSL_CA=/var/www/html/Config/certs/aiven-ca.pem` → redeploy |
| `/api/projects` returns `404` | Rewrite not applied | Confirm the Docker build ran `AllowOverride All` and `a2enmod rewrite`; make sure the URL is `/api/projects`, not `/api/index.php` |
| API returns `{"success":false,"message":"Database connection error."}` | PHP reached the DB layer and failed | Same as the connection rows above; Render Logs has the exact PDO message |
| Login rejects the password | Password rotated, or schema re-imported | Re-run §5 Step 2 with a fresh hash |
| Login succeeds but page reloads back to login | Session cookie not persisted | Always use the `https://` Render URL; confirm you are not blocking cookies; check Logs for session warnings |
| First visit after idle is slow / loading page | Free plan spin-up | Expected (~50 s); apply §6 |
| Admin login works, then 401 after inactivity | Instance restarted → `/tmp` sessions cleared | Log in again |

---

## 8. Updating the app later

- Any `git push` to `main` auto-deploys (database untouched).
- Schema changes: apply them to Aiven manually (same `mysql.exe` command with `-e "ALTER TABLE ..."`), and update `portfolio_cms.sql` in the repo so the two stay in sync.
- Env changes: Render Dashboard → **Environment** → edit → save (triggers a redeploy).

---

## 9. Run the Docker image locally (optional)

```powershell
docker build -t portfolio-cms .
docker run --rm -p 8080:80 -e PORT=80 --env-file .env portfolio-cms
```

Then open http://localhost:8080. Copy `.env.example` to `.env` first and fill it in; `.env` is gitignored.

---

## 10. Alternative: TiDB Cloud Starter (free)

Only if your course does **not** require triggers / stored procedures / functions (TiDB does not support them).

- Create a Starter cluster at https://tidbcloud.com → **Connect** → copy Host, Port (`4000`), User, Password, Database (`test`).
- Set the same six env vars on Render, except download the cluster CA to `Config/certs/tidb-ca.pem` and use `DB_SSL_CA=/var/www/html/Config/certs/tidb-ca.pem`.
- Import: same stripped `import.sql` command with port `4000` and the `test` database.
