# Plan: a `public/` web root

Status: step 1 done. **Steps 2 and 3 are on hold:** on 2026-12-24 the hPanel menu for the subdomain offered only
"Manage DNS" and "Delete subdomain", with no way to change its folder. Do not delete the subdomain for this.
Revisit if Hostinger support can change the folder. Until then the `.htaccess` rules protect private files.

## Goal

Only files meant for browsers sit in the web root. Today the whole application does, and `.htaccess` rules keep
`includes/`, `models/`, `uploads/`, logs and SQL files private. If those rules are ever lost or ignored, private
files (above all uploads and logs) can be fetched by address.

## Target layout

```
<app folder>/            what FTP deploys into, as now
├── public/              document root
│   ├── index.php
│   ├── .htaccess
│   ├── robots.txt
│   └── assets/
├── includes/  models/  views/  config/  cron/  bin/  vendor/
└── uploads/  cache/  app_errors.log
```

Private folders do not move, so stored `uploads/...` values, cron commands and `includes/config.php` stay as they are.

## What depends on the layout

The first four rows are fixed (step 1). The rest belong to step 2.

| Where | Problem | Fix |
|---|---|---|
| `models/GoodyImages.php`, `models/AssetImages.php` | Picture folder is `DOCUMENT_ROOT/uploads/...`. With the new root, existing pictures vanish and new ones are saved inside `public/`, where a later deploy or clean-up may miss them | Use the app folder, not `DOCUMENT_ROOT` |
| `models/EventCardModel.php`, `models/MemberCardModel.php` | Read chapter logos from `assets/` on disk | `engage_public_dir()` |
| `views/admin/builder.php`, `views/forms/renderer.php`, `views/forms/resume.php` | `filemtime(__DIR__ . '/../../assets/js/...')` | `engage_asset()`, which already looks in `public/` |
| `includes/event_card_pdf.php`, `includes/member_card_template.php` | Read images from `assets/` on disk | `engage_public_dir()` |
| `index.php` | Includes are relative to the app folder; the local-server block serves `assets/` beside it | Move to `public/index.php` and adjust both |
| `.htaccess` | Routing and security headers live at the top level | Give `public/.htaccess` its own full copy; do not rely on the parent file |
| Tests, `verify.yml`, README | Paths to `assets/` and `index.php`; `php -S` command | `php -S localhost:8000 -t public public/index.php` |
| `deploy.yml` | Files removed from the repo are removed from the server | Never move and switch in one step (see below) |

## The server

Known (2026-12-24):

- Engage runs on the subdomain `engage.dcwwiki.org`, whose document root is `public_html/engage`, the app folder.
  Goody and gadget pictures are therefore in the app's own `uploads/`, and step 1 does not move them.
- The app folder is inside the main domain's `public_html`. hPanel redirects `dcwwiki.org/engage` to the subdomain.

Still to check before step 2:

1. Does that redirect cover every address under `/engage`, not only the folder itself? If not, redirect the main
   domain's requests to the subdomain in `.htaccess`. Changing the subdomain's document root would not close
   that route.
2. Can hPanel point the subdomain at `public_html/engage/public`? Do not remove and recreate the subdomain without
   planning for it.
3. Does the FTP account start in the app folder (`server-dir: ./`)? It should keep doing so.
4. Take a backup of the files (especially `uploads/`) and the database.

If the answer to 2 is no, see "If the document root cannot change".

## Steps (one PR each)

1. **Remove the layout assumptions.** Done. The first four rows of the table; no files moved.
2. **Add `public/`, keeping both roots working.** Move `assets/` and `robots.txt` into `public/`. Add
   `public/index.php` and `public/.htaccess`. The top-level `index.php` becomes one line that loads
   `public/index.php`, and the top-level `.htaccess` rewrites `/assets/...` and `/robots.txt` to `public/`.
   Deploy at a quiet time: assets may be briefly missing while FTP runs.
3. **Switch the document root in hPanel.** No code change. Check the list below.
4. **After a quiet week**, decide whether to keep the top-level `index.php` and rewrites. Keeping them is
   harmless and keeps the rollback.

**Rollback:** in step 3, set the document root back; both layouts work after step 2. In steps 1 and 2, revert the
PR and let the deploy finish.

## Checks after steps 2 and 3

- Home, one public form, member sign-in and staff sign-in load with styles.
- A form upload works, and the file opens from the review page through `/file`.
- Existing goody and gadget pictures show; a new one uploads.
- A member card, an event card and a receipt PDF generate.
- `/includes/config.php`, `/uploads/`, `/app_errors.log`, `/database.sql` and `/README.md` return 403 or 404.
  After step 2 only, `/README.md` may still load, as it does today.
- Cron jobs still run (their paths do not change).

## If the document root cannot change

The top-level `.htaccess` could send every request into `public/`. The code would still sit inside the web root and
still depend on `.htaccess`, so this gains little. A better use of the effort is to move `uploads/` and the error
log outside the web root, which protects the most sensitive files without any hosting setting.
