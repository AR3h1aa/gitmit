# GitMit — Local File Deploy Hub

A self-contained **PHP 8 + MySQL** web app that lets you manage project files,
stage changes via drag-and-drop, and deploy them to a target folder.

No git. No cron. No webhooks. Just drop files onto the dropzone, review the
diff, and deploy. Every project gets a unique, unguessable UUID link — no login
required.

The UI is a dark, "glassy" design built with **vanilla CSS and JavaScript** only
— `backdrop-filter: blur()` frosted panels, no Bootstrap / jQuery / CDN.

---

## Features

| Area | What it does |
|------|--------------|
| **Drag-and-drop staging** | Drop files or folders onto the dropzone. The system indexes them, compares against the accepted snapshot, and shows a diff modal (added / modified / deleted) before you confirm. |
| **Smart deletion detection** | A file is only flagged for deletion if it lives in a directory you actually touched in the current drop. Dropping one file never wipes unrelated folders. |
| **Deploy to target folder** | "Deploy Now" mirrors the project's storage into the deploy target (e.g. `C:\laragon\www\my-site`). A live preview shows exactly which files would be copied / updated / removed. |
| **Deploy-ignore patterns** | Glob patterns (`*`, `**`, `?`) let you exclude files from deployment (e.g. `.git/**`, `__MACOSX/**`, `Thumbs.db`). Configurable per-project. |
| **Built-in file editor** | Create, edit, and delete text files directly in the browser. |
| **Download as ZIP** | Download a ZIP of the project's storage or the deployed folder. |
| **Project sharing (no login)** | Every project gets a 128-bit UUIDv4. Share the URL for full access. |
| **Version history / rollback** | Before every deploy and every rollback, a ZIP snapshot is saved. Browse versions and roll back in one click. |
| **Activity log** | Timeline of every action (drop / stage / deploy / upload / edit / rollback) with timestamps and actor IP. |

---

## Project layout

```
.
├── index.php            # home page — project list + "new project"
├── project.php          # per-project dashboard (dropzone + file tree + settings)
├── api.php              # JSON API router (all dynamic actions)
├── config.php           # database + app configuration
├── db.php               # PDO singleton
├── schema.sql           # MySQL schema (5 tables)
├── .htaccess            # Apache hardening (blocks data/ + .sql/.md)
├── inc/
│   ├── functions.php    # shared helpers (JSON, paths, UUID, slug, deploy-ignore)
│   ├── indexer.php      # folder walk → path + SHA-256 + size map
│   ├── staging.php      # diff engine: build → view → apply / discard
│   └── deployer.php     # mirror deploy + zip snapshots + rollback
├── assets/
│   ├── style.css        # dark glassy UI (vanilla CSS)
│   └── app.js           # vanilla JS controller
├── storage/             # auto-created: per-project file storage (source of truth)
└── data/                # auto-created: temp drops, version zips (DO NOT expose)
```

---

## Requirements

- **PHP 8.0+** with extensions: `pdo_mysql`, `zip` (ZipArchive), `mbstring`.
- **MySQL 5.7+ / MariaDB 10.3+**.
- A web server: **Apache** (Laragon default), **nginx**, or PHP's built-in server.

> The app is designed for **local / internal networks only** — see *Security* below.

---

## Setup — Laragon (Windows) walkthrough

### 1. Drop the files in place

Copy this folder into Laragon, e.g.:

```
C:\laragon\www\gitmit\
```

Entry point: `http://localhost/gitmit/index.php`.

### 2. Create the database and import the schema

Open Laragon → *Database* → HeidiSQL / phpMyAdmin, or the MySQL CLI:

```sql
CREATE DATABASE gitmit CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE gitmit;
SOURCE C:/laragon/www/gitmit/schema.sql;
```

### 3. Configure

Edit `config.php`:

```php
const DB_HOST = '127.0.0.1';
const DB_NAME = 'gitmit';
const DB_USER = 'root';
const DB_PASS = '';                 // Laragon default MySQL root password is empty
const APP_BASE_URL = 'http://localhost/gitmit';
const APP_DEPLOY_ROOT = 'C:/laragon/www/documents';
```

You can also override with environment variables (`DB_HOST`, `DB_NAME`,
`DB_USER`, `DB_PASS`, `DB_PORT`, `APP_BASE_URL`, `APP_DEPLOY_ROOT`)
instead of editing the file.

### 4. Permissions

The PHP process must be able to **read & write**:

- The `storage/` folder inside the app (project files live here).
- The `data/` folder inside the app (temp drops + version zips).
- The deploy target folder(s) you configure per project.

On Windows under Laragon this is normally already true. On Linux:

```bash
sudo chown -R www-data:www-data /var/www/gitmit/storage /var/www/gitmit/data
sudo chmod -R 0775             /var/www/gitmit/storage /var/www/gitmit/data
```

### 5. Open the app

Visit `http://localhost/gitmit/`.

Click **+ New Project**, fill in:

- **Name** – e.g. `My Site`
- **Description** – optional short note

That's it. You'll be redirected to the project dashboard with a big dropzone.
Drop files or folders onto it to start staging.

### 6. Set deploy target (per project)

In the project's **Settings** tab, set:

- **Deploy folder** – e.g. `C:\laragon\www\my-site`
- **Deploy-ignore** – optional glob patterns, one per line (e.g. `.git/**`, `node_modules/**`)

---

## How it works

### Drop → Diff → Deploy flow

1. **Drop** files or folders onto the dropzone. The browser reads the directory
   structure and uploads everything to a temporary staging area.
2. **Diff** — the server indexes the temp files and compares them against the
   accepted snapshot (the `files` table). A modal shows:
   - 🟢 New files — not yet in the project
   - 🟡 Modified files — content has changed
   - ⚪ Unchanged — already match (skipped)
   - 🔴 Deleted — exist in the project but missing from this drop (only in
     directories you actually touched)
3. **Apply** — confirmed files are copied into the project's storage directory
   (source of truth), the snapshot is re-synced, and the project auto-deploys.
   Or **Discard** to throw away the drop.

### Storage model

Each project's files live under:

```
storage/p<short-id>-<slug>/
```

This is the canonical copy. The `files` table is a hash-indexed snapshot of
whatever is currently in that folder. The deploy folder is always a mirror of
storage (minus deploy-ignored files).

---

## Using the PHP built-in server (quick test)

No Laragon? Run from the project folder:

```bash
php -S 127.0.0.1:8080 -t .
```

Then open `http://127.0.0.1:8080/`. Set `APP_BASE_URL` accordingly.

---

## API cheat-sheet

All under `api.php?action=<name>`, project supplied via `project` (UUID) in
query, JSON body or form body.

| Action | Method | Body / notes |
|--------|--------|--------------|
| `project_create` | POST | `name, description?` |
| `project_update` | POST | any of `name, description, deploy_folder, deploy_ignore` + `project` |
| `project_delete` | POST | `project` |
| `state` | GET | file count, version count, pending drop count |
| `stage_upload` | POST | multipart `files[]` + `paths` (newline-joined relative paths) + `drop_id` |
| `stage_view` | GET | `drop_id` — returns diff rows |
| `stage_apply` | POST | `drop_id` — confirm & deploy |
| `stage_discard` | POST | `drop_id` — throw away |
| `preview` | GET | what would be deployed |
| `deploy` | POST | mirror storage → deploy target (with pre-deploy backup) |
| `rollback` | POST | `version_id` |
| `files` | GET | snapshot rows (the accepted file list) |
| `file_get` | GET | `path` — file content |
| `file_save` | POST | `path, content` — overwrite a file |
| `file_create` | POST | `path, content` — create a new file |
| `file_delete` | POST | `path` — delete a file |
| `versions` | GET | list backup snapshots |
| `activity` | GET | timeline |
| `download` | GET | `which=project\|deploy` or `version_id=<n>` |

---

## Security model & warnings

- **No authentication by design.** Anyone who knows (or guesses) a project UUID
  has **full** control: read files, edit, upload, deploy, roll back, delete.
  This is acceptable on a trusted **LAN** or for throwaway demos.
  **Do not expose this app to the public internet** without putting it behind a
  reverse proxy that adds authentication (HTTP basic auth, VPN, Cloudflare
  Access, etc.).
- Project IDs are **128-bit random UUIDv4** values (32 hex digits). They are
  not enumerable, but obscurity is not a security boundary.
- All filesystem paths from the client are sanitised through `safe_resolve()`,
  which strips `..` traversal and refuses to escape the project's storage or
  deploy folders.
- The `data/` and `storage/` directories hold project data — the bundled
  `.htaccess` blocks `data/` under Apache. Make sure your web server does not
  serve either directory directly.

---

## Troubleshooting

| Symptom | Fix |
|---------|-----|
| `Database connection failed` | Check `config.php` DB_* and that `schema.sql` was imported. |
| "Cannot access or create storage/deploy folder" | Use absolute paths; ensure the PHP user has read/write. |
| Version ZIPs missing | PHP `zip` extension not enabled. In Laragon: `php.ini` → `extension=zip`. |
| Big files fail in editor | The inline editor caps at `MAX_EDIT_BYTES` (2 MiB). Raise it in `config.php` if needed. |
| Drop upload fails for large sets | Check `MAX_DROP_TOTAL` in `config.php` (default 256 MB). Adjust PHP `upload_max_filesize` and `post_max_size` if needed. |

---

Built with plain PHP, MySQL, vanilla CSS & JS. No frameworks, no CDNs.
