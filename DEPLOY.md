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
- [ ] Command Prompt (`cmd`) on Windows and PHP CLI at `C:\xampp\php\php.exe`
- [ ] Use the repo's PHP scripts for DB work. XAMPP's bundled `mysql.exe` is a MariaDB client that **cannot authenticate against Aiven MySQL 8** (`caching_sha2_password`) — see §2.3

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

Also on the Overview page, download the **CA Certificate** and save it as `Config\certs\aiven-ca.pem` inside the project. Aiven signs its MySQL certificate with a **private project CA**, which is not in the container's system trust store — so the app must ship this file (it's a public certificate, safe to commit) and point `DB_SSL_CA` at it on Render.

> Do **not** paste these values into any file in the repo. They go only into Render's Environment settings.

### 2.3 Import the schema

Use the repo's PHP importer `scripts/import_db.php`. It uses the same PDO driver as the app, speaks Aiven's `caching_sha2_password` authentication, connects over TLS with the Aiven CA, and skips the `CREATE DATABASE` / `USE` lines automatically.

**Step 1 — set the connection variables (run in `cmd`):**

```bat
cd /d C:\xampp\htdocs\myprojects\ads_portfolio_proj
set DB_HOST=your-service-host.aivencloud.com
set DB_PORT=28808
set DB_NAME=defaultdb
set DB_USER=avnadmin
set DB_PASS=your-aiven-password
set DB_SSL_CA=Config/certs/aiven-ca.pem
```

Replace every value with the real ones from Aiven → **Overview** (no `<...>` brackets; `cmd` treats `<` / `>` as redirection). Keep this `cmd` window open — §5 reuses these variables.

PowerShell equivalent:

```powershell
$env:DB_HOST="your-service-host.aivencloud.com"; $env:DB_PORT="28808"; $env:DB_NAME="defaultdb"
$env:DB_USER="avnadmin"; $env:DB_PASS="your-aiven-password"; $env:DB_SSL_CA="Config/certs/aiven-ca.pem"
```

**Step 2 — run the importer:**

```bat
C:\xampp\php\php.exe scripts\import_db.php portfolio_cms.sql
```

Expected output:

```
Imported 14 statements into 'defaultdb' on your-service-host.aivencloud.com:28808
Tables: 11 (admin_users, contact_inquiries, my_basic_info, ...)
my_projects rows: 0 | admin_users rows: 1
```

`portfolio_cms.sql` creates the schema plus the `admin` user, site settings, and page sections — **no portfolio content**. The deployed site therefore shows the hero and empty sections until you add content through `/admin` or copy your local content.

**Option A (recommended): seed from `portfolio_data.json`.** The repo's seeder reads that JSON and inserts only into empty tables, so it cannot collide with the seeded settings/sections/admin. Requires `portfolio_data.json` in the project root locally (it is gitignored and never shipped to Render):

```bat
cd /d C:\xampp\htdocs\myprojects\ads_portfolio_proj
C:\xampp\php\php.exe tests\seed_database.php
```

Expected: one `Seeded: <table> (N items)` line per content table, then `Database seeding finished successfully!`. It skips any table that already contains rows.

**Option B: copy the local database content** (data-only, excluding the three tables the schema already seeded — otherwise you get `Duplicate entry` on primary keys). Start MySQL in XAMPP first, then run in `cmd` with the §2.3 env vars still set:

```bat
cd /d C:\xampp\htdocs\myprojects\ads_portfolio_proj
C:\xampp\mysql\bin\mysqldump.exe -u root --no-create-info --complete-insert --skip-triggers --skip-add-locks --skip-disable-keys --no-tablespaces --ignore-table=portfolio_cms.admin_users --ignore-table=portfolio_cms.site_settings --ignore-table=portfolio_cms.page_sections portfolio_cms > local_data.sql
C:\xampp\php\php.exe scripts\import_db.php local_data.sql
del local_data.sql
```

If you already imported once and get `Duplicate entry`, clear the content tables first:

```bat
C:\xampp\php\php.exe -r "require 'Config/database.php'; $p=(new Database())->getConnection(); foreach (['my_projects','my_experience','my_skills','my_education','my_certificates','my_basic_info','my_contact_info'] as $t) { $p->exec('DELETE FROM ' . $t); } echo 'content cleared', PHP_EOL;"
```

> Alternative: use a MySQL 8–compatible GUI (MySQL Workbench, DBeaver, HeidiSQL) — connect with the same host/port/user/password, TLS required, open `defaultdb`, and run `portfolio_cms.sql` **minus the first two lines**.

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
| `DB_SSL_CA` | `/var/www/html/Config/certs/aiven-ca.pem` | fixed path; file committed in the repo (Aiven CA from §2.2) |

`DB_SSL_CA` tells `Config/database.php` to connect with TLS and verify Aiven's certificate against the Aiven project CA. Do **not** use `/etc/ssl/certs/ca-certificates.crt` here — it will fail with `Cannot connect to MySQL using SSL` because Aiven's CA is private.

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
| Public site | `curl -i https://YOUR-APP.onrender.com/` | `200`, portfolio HTML |
| API + DB | `curl https://YOUR-APP.onrender.com/api/projects` | JSON `{"success":true,...,"data":[...]}` from Aiven |
| Contact form | Submit the form on the site | Success toast; message appears in Admin → Inquiries |
| Admin login page | `https://YOUR-APP.onrender.com/admin/` | Login card (no CMS data in the HTML source) |
| Login | `admin` / `adminpassword123` | Reloads into the dashboard |
| Write round-trip | Edit a field (e.g. tagline) → Save → refresh `/` | Change visible on the public site |
| Logout | Sidebar → **Log out** | Returns to login page; `/admin/` no longer shows data |
| SQL blocked | `curl -i https://YOUR-APP.onrender.com/portfolio_cms.sql` | `403` |
| Source blocked | `curl -i https://YOUR-APP.onrender.com/Config/database.php` | `403` |
| Tests blocked | `curl -i https://YOUR-APP.onrender.com/tests/` | `403` |

### 4.1 Terminal verification (adds no content)

Read-only smoke test — verifies pages, DB connectivity, content counts, auth lifecycle, write protection, validation, and blocked paths. It only creates/revokes an admin token; no rows are written:

```bat
set APP_URL=https://YOUR-APP.onrender.com
set ADMIN_USER=admin
set ADMIN_PASS=your-password
C:\xampp\php\php.exe scripts\smoke_test.php
```

Exit code `0` = all checks passed. If you rotated the admin password, set `ADMIN_PASS` accordingly.

Full CRUD suite (creates temporary records and deletes them in the same run — net zero content; if a run is interrupted, delete the leftover `smoke`/test rows in `/admin`):

```bat
set TEST_BASE_URL=https://YOUR-APP.onrender.com
set TEST_ADMIN_USER=admin
set TEST_ADMIN_PASS=your-password
C:\xampp\php\php.exe tests\test_all_endpoints.php
```

Disable the fallback check: if `/` shows the **old static portfolio content** instead of the Aiven data, the DB connection failed and `index.php` silently used `portfolio_data.json` (not shipped in the image — so a broken DB shows the built-in defaults instead). Check Render **Logs** for `[Database] Connection failed: ...`.

---

## 5. Rotate the admin password (do this immediately after first login)

The seeded password `adminpassword123` is in the public repo. Replace it.

**Step 1 — set the new password (reuse the `cmd` window from §2.3, same env vars):**

```bat
cd /d C:\xampp\htdocs\myprojects\ads_portfolio_proj
C:\xampp\php\php.exe scripts\set_admin_password.php "YourNewStrongPassword!"
```

Expected:

```
Password updated for 'admin' and existing tokens revoked.
Deploy/restart the web service to clear active admin sessions.
```

**Step 2 — kill existing sessions:** Render Dashboard → service → **Manual Deploy** → **Deploy latest commit** (restarts the instance, wiping `/tmp` sessions). Then log in with the new password.

If you forget the password later, run the same command again. To target a different username, add it as a second argument: `scripts\set_admin_password.php "NewPass" admin`.

---

## 6. Optional: keep the free service warm

Render Free spins down after 15 minutes without traffic, and the next visitor waits ~50 s.

1. Create a free account at https://cron-job.org.
2. **Create cronjob**:
   - URL: `https://YOUR-APP.onrender.com/api/projects`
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
| `Cannot connect to MySQL using SSL` / certificate verify failed | `DB_SSL_CA` points at a CA that didn't sign Aiven's cert (e.g. the system bundle) | Use the Aiven **CA Certificate** saved as `Config/certs/aiven-ca.pem` in the repo and `DB_SSL_CA=/var/www/html/Config/certs/aiven-ca.pem` → redeploy |
| Site shows only the hero, nav empty, `/api/projects` returns 500 | DB connection failed → `index.php` falls back to built-in defaults | Check Render **Logs** for `[Database] Connection failed: ...`, then fix env vars per the rows above |
| `/api/projects` returns `404` | Rewrite not applied | Confirm the Docker build ran `AllowOverride All` and `a2enmod rewrite`; make sure the URL is `/api/projects`, not `/api/index.php` |
| API returns `{"success":false,"message":"Database connection error."}` | PHP reached the DB layer and failed | Same as the connection rows above; Render Logs has the exact PDO message |
| `ERROR 1045 (28000): Plugin caching_sha2_password could not be loaded` | XAMPP's `mysql.exe` is a MariaDB client and cannot authenticate to Aiven MySQL 8 | Use `scripts/import_db.php` / `scripts/set_admin_password.php` (§2.3, §5) or a MySQL 8 client |
| `1064 ... near '"Hi, I'm Clein!"'` during import | Aiven MySQL runs with `ANSI_QUOTES` (double quotes = identifiers) | Fixed in `portfolio_cms.sql` (single-quoted `'Hi, I''m Clein!'`); make sure you pulled the latest file, then re-run the importer |
| Login rejects the password | Password rotated, or schema re-imported | Re-run §5 with a new password |
| Login succeeds but page reloads back to login | Session cookie not persisted | Always use the `https://` Render URL; confirm you are not blocking cookies; check Logs for session warnings |
| First visit after idle is slow / loading page | Free plan spin-up | Expected (~50 s); apply §6 |
| Admin login works, then 401 after inactivity | Instance restarted → `/tmp` sessions cleared | Log in again |

---

## 8. Updating the app later

- Any `git push` to `main` auto-deploys (database untouched).
- Schema changes: apply them to Aiven with a MySQL 8 client, a MySQL 8–compatible GUI, or a one-off PHP script using `Config/database.php` (XAMPP's `mysql.exe` cannot authenticate against Aiven), and update `portfolio_cms.sql` in the repo so the two stay in sync.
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
- Import: save the TiDB CA as `tidb-ca.pem`, point the §2.3 env vars at TiDB (`DB_PORT=4000`, `DB_NAME=test`, `DB_SSL_CA=tidb-ca.pem`) and run `C:\xampp\php\php.exe scripts\import_db.php portfolio_cms.sql`.
