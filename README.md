# DCW Engage

DCW Engage is the engagement portal for Deoband Community Wikimedia (DCW). It brings together public program forms, membership, member services and rewards, and staff workflows for reviewing and administering them.

- **Live portal:** <https://engage.dcwwiki.org/>
- **License:** MIT

## Contents

- [What the portal does](#what-the-portal-does)
- [Roles and access](#roles-and-access)
- [Technology](#technology)
- [Repository layout](#repository-layout)
- [Local setup](#local-setup)
- [Optional integrations](#optional-integrations)
- [Scheduled jobs and maintenance](#scheduled-jobs-and-maintenance)
- [Tests and CI](#tests-and-ci)
- [Security and contributing](#security-and-contributing)

## What the portal does

### Public site

- **Home page:** open and upcoming contests (and results for 14 days after publishing; also on the member dashboard), open programs, feedback forms, membership, upcoming events from dcwwiki.org, latest DCW YouTube videos, member counts and a random selection of members.
- **Wikiquote contests** (English and Urdu): like writing contests, but counting the quotes a participant adds that have a source (a `**` line or a reference). Organisers set the minimum quotes for new and expanded pages, higher levels, and the minimum introduction of a new page. Needs `migrations/074_quote_contests.sql`.
- **Sent back applications:** a membership applicant asked to fix their name can edit it from the emailed link; the email address stays fixed.
- **Emails to members** (one or many) use the same wikitext as forms.
- **Status tracking (`/track`):** look up an application by tracking ID. It also shows award-confirmation status and swag courier details where relevant.
- **Member directory (`/members`):** verified Wikimedia usernames and clubs of current members and alumni. It is not indexed by search engines, and members can opt out.
- **Member Wikimedia activity (`/members/activity`):** public activity figures by username, never real names.
- **Gadget register (`/asset_register`):** DCW gadgets with availability and type filters, and a page for each gadget.
- **Card checks:** QR codes on membership cards (`/card/{token}`) and event participation cards (`/event-card/{token}`) open a verification page with limited details.

### Forms and applications

- Form builder with short text, paragraph, email, dropdown, checkbox and file upload questions, grouped into optional sections. A section can be shown only when a dropdown answer matches.
- Form kinds: program application, scholarship or fellowship, swag, and feedback. Membership forms are identified by their URL slug.
- Per-form description, banner image, success message, deadline, notification addresses, on/off switch and "link only" (unlisted) option, with preview before publishing.
- Guests verify their email before submitting; signed-in members skip this step.
- Short answer and paragraph questions can have a minimum and maximum length. Both are checked in the browser and on the server, and not when saving a draft.
- Errors appear under each field, with a summary at the top of the form.
- Drafts and emailed resume/edit links, with one application per email address per form.
- File uploads (PDF, JPG, PNG, DOC, DOCX; up to 10 MB each), served only after an access check. The extension must match the detected content. Files are not virus-scanned.
- Feedback forms have no drafts or tracking IDs. Staff can read responses, reply by email and delete them.
- A dropdown, radio or multiple-choice question can send alerts to extra addresses for particular answers. In the builder, write one answer per line under **Alert emails by answer**: `Answer = name@example.org, other@example.org`. They are added to the form's own alert emails. Alerts include the applicant's name and email address, so list only people who should see them.
- Longer forms can show one titled section per step, with Back, Next and a progress bar. Turn it on per form with "Show one section per step" in the builder. It is still a single form, so drafts, uploads and validation work the same, and without JavaScript it shows as one page. Feedback forms are not affected.
- Conditional sections can be chained: choosing a club can show a section with that club's calls, and choosing a call can show further questions. Hiding a section also hides everything that depends on it.

### Application review

- One queue for program, scholarship and swag applications: mark under review, accept, reject, send back as a draft, discard or restore, including in bulk.
- Status emails, internal organizer notes, history and CSV export.
- **Scholarships and fellowships:** preview and send award and decline letters. Awardees use a private `/confirm/{token}` link to accept or decline and answer logistics questions (answers are encrypted). Staff can send reminders and record declines.
- **Swag:** mark accepted applications dispatched with courier and consignment details, and email the applicant.
- With one program selected, the queue can also be filtered by the answer to a dropdown, radio or multiple-choice question (for example, one club). The filter is part of the page address, so bookmark it to keep it.
- **Application stats** (`/admin/stats`, organizers and owners) totals each program's applications: applied, waiting, accepted, rejected, discarded and never submitted. It holds counts only, so it stays after personal data is scrubbed. Deleting a form removes its numbers.

### Membership

- Join and renewal forms for the DCW community, Wiki Club AMU, Wiki Club Jamia and the Photographers Club, starting at `/membership`.
- A member can renew several chapters in one cycle: create a renewal form per chapter (`membership-renewal-<chapter>-<year>`, for example `membership-renewal-amu-2026`). Without one, renewal uses the shared form.
- Review queue scoped to a coordinator's chapters: approve, reject, ask for more information, resend emails, and link or correct Member IDs. Changing a Member ID moves the member's profile, strikes, tickets, cards, attendance, points, loans and contest records with it, or stops with a clear message if both IDs already have records.
- One Member ID per person across chapters, with one-year membership terms.
- Wikimedia username verification, profile titles, and striking off or reinstating members.
- Membership cards with QR verification and PDF download.
- Public directory overview for staff, including who has opted out.

### Member portal

- Sign in with Member ID and password, recover a forgotten password or Member ID, and stay signed in on trusted devices for up to six months (sign out one device or all).
- Dashboard with memberships, draft and past applications, open programs, points and services.
- Profile and Wikimedia username, "My Wikimedia activity", membership card, certificates (if configured) and applications history.
- Points, goodies, Internet Support, reimbursements, gadgets, contests, support conversations and technical problem reports (below).
- **Repeat events:** one reimbursement claim per member for each event name and date, so a recurring event can be claimed every time it is held.

### Points and goodies

- Members earn non-expiring points. They can claim points for activities (within 30 days, up to 5 open claims) and view their points history.
- Staff award points singly or in bulk (including Conversation Hour awards), review claims, correct or take back points, and manage activities.
- Awards of 150 points or more by a non-owner need a second reviewer. Nobody can decide their own claim.
- Goodies catalogue with pictures, sizes, optional stock and order limits; cart-based redemption; fulfilment, dispatch, cancellation and partial refunds.

### Internet Support

- Members request help paying for a data pack. Eligibility uses either technical-contributor status, or attendance at the last 3 Conversation Hours together with 80+ manual edits in the past month.
- Reviewers approve (optionally a different amount), reject, discard or ask for more information.
- Finance records the recharge or its failure, and the member uploads a receipt, which finance accepts or returns.
- Receipt PDFs for closed requests.

### Reimbursements

- Members file itemised claims with receipts, within 5 days of the event. UPI is available for claims up to ₹800; bank details are encrypted.
- Reviewers approve (with a reason if the amount differs), reject, discard or send the claim back. Unanswered send-backs close after 7 days.
- If a payment fails because the payout details are wrong, a reviewer can ask the applicant for corrected UPI or bank details. The claim then returns for re-approval with its approved amount kept.
- Finance marks claims paid or failed and generates payment-confirmation PDFs.

### Gadgets

- Inventory with photos, status, history, reports and CSV export.
- Members request to borrow, accept the loan agreement, and submit quarterly usage reports.
- Staff approve requests, hand over, receive returns, send agreement reminders, review reports and handle defaults or losses.
- Recalls with reminders, private member/staff conversations, and optional pickup by another member.

### Contests

- Organizers create contests for supported Wikimedia wikis, with size rules, scoring and a jury (`/admin/contests`).
- Anyone can read `/contests`. Participants join as verified members or through Wikimedia sign-in, add pages, and follow the results.
- Entries are measured by the readable words a participant added during the contest. Removing text does not lower the count, moved sentences do not count, and in an edited sentence only the new words count. References, templates and tables are left out.
- Every entry needs at least one reference added by the participant: a `<ref>` tag (new or reused by name) or an `{{sfn}}`-style footnote.
- Scoring is per article. Organizers set the minimum words and score for new and for expanded pages, and up to five higher levels for each. Needs `migrations/040_contest_score_tiers.sql`.
- Jurors accept or reject entries. An entry whose count changes goes back to pending.
- The review queue groups entries by submitter, collapsed, with one row per entry, with search, filters and sorting. Decisions save without a reload and the next pending entry opens. Organizers can undo a decision.
- Organizers publish winners with cash, voucher and/or points rewards. Finance handles prizes at `/finance/contest-prizes`.
- Publishing emails each winner. Where prize details are needed, the email has a private 30-day link, so no sign-in is needed. For a winner with no email address, an organizer can make the link and send it themselves. Needs `migrations/036_contest_claims.sql`.
- Voucher winners choose Amazon or Flipkart. Finance can download a PDF receipt for each paid prize; it keeps the masked UPI ID or the voucher email, and the full payment reference. Needs `migrations/037_contest_voucher_receipts.sql`.

### Project ledger

A project starts as an application at `/finance/projects/applications`: organisers and owners write the budget and targets and mark it as submitted to WMF, and owners record the decision. Approval creates the project with its budget lines and targets filled in; this is the only way to add one. A project from before applications is asked for one, filled in from its report. Needs `migrations/071_project_applications.sql`. A project closes twice: financially when the CA report is accepted (locks Finance) and procedurally when the activity report is approved (locks Metrics and keeps its figures); with both it is completed, and owners can reopen either. The application has one exchange rate and records the approval date (`migrations/073_application_approved_on.sql`); a report converts each expense at its own rate. Needs `migrations/072_project_closure.sql`. Each funded project has one report at `/finance/projects`, with Finance and Metrics tabs. Finance and owners track the money there.

- **Project:** total approved, dates with extension history, references and a Google Drive folder link.
- **Budget:** an amount per category before TDS (1% project, 10% staff), with the after-TDS amount, spent and remaining, and reallocations between categories.
- **Past projects:** an ended project can be recorded by its totals: approved (before TDS), TDS deducted, bank interest, spent and returned to IIIT-H. Underspend that was not returned is kept, and a later past project can record how much of its spending came from it (with Program Officer approval). For a project that crosses New Year, the amount spent in the later year can be given. In spending by year, staff and communications expenses dated 1 January count in the year before. Needs `migrations/075_past_project_totals.sql` and `076_past_project_carry.sql` and `078_past_project_tds.sql`.
- **Held underspend:** on a past project, record when underspend was spent, on what activity, how much and which program officer approved it. The rest stays on hold. If a project's total spent already includes it, choose that project so that it is not counted twice. Needs `migrations/077_underspend_uses.sql`.
- **Projects page:** running and upcoming projects are at the top. Past projects are folded, green when everything is accounted for, amber with underspend on hold and red when overspent. A leftover that cannot be used can be dismissed, which clears the project without counting as spending. Needs `migrations/079_underspend_dismissed.sql`.
- **Fund requests:** asked for with the activity's first and last day, in any category open to requests, whatever its budget has left. Requesters are not shown funding projects: a request is filed under the project running on the activity's first day, and finance can move it. Finance chooses the approved dates and may approve before the money is in the bank. Finance can also write and decide applications and reopen a closed ledger. Needs `migrations/080_dated_fund_requests.sql`.
- **Wiki missions:** organisers (`/admin/missions`) set small Wikidata and Commons edits in English, Urdu, Kashmiri or Arabic, and can find items by theme or from a Wikipedia or Commons category. Members (`/member/missions`) edit on the wikis and press **Check my edits**. A reviewer accepts an edit at least 7 days later, which awards its points; reverted edits do not count. Needs `migrations/081_wiki_missions.sql`.
- **Money in:** releases entered as the amount received after TDS, and bank interest, which can be used on project-related activities and is not part of the grant.
- **Expenses:** serial number, category, amounts in INR and USD, and receipt status (Pending, Uploaded to Drive or Not available). Entries are voided, never deleted. A CSV sheet can be imported.
- **Tidy list page:** the new project form and the category list open from their own buttons.
- **Balance:** "Available now" is money received after TDS, plus bank interest (usable on project-related activities), less spending.
- **Project metrics** (the Metrics tab of a project at `/finance/projects`, owners and organisers): choose the dates and press **Fetch from the wikis**. Members with a verified username are checked, and DCW contest entries (members or not) are included. Editors are people who created or improved a content page or entered a contest; participants are editors, the names listed and attendees without a username. Commons counts files uploaded. English, Arabic, Hindi, Urdu and Kashmiri Wikipedia, Commons, Wikidata and English and Urdu Wikiquote are read; the translatewiki.net figure is entered by hand. Usernames whose edits are mostly unrelated can be left out per project; they still count as participants, and their contest entries count. There is a CSV of the pages. Nothing runs on a schedule. Needs `migrations/070_project_metrics.sql`.
- **Exports:** CA pack (ZIP) and WMF expense CSV.
- **Dashboard:** finance and owners see the money of projects running today (India time). Upcoming and ended projects stay on `/finance/projects`.

The **Reserved** tab holds back money in the bank for a planned activity (name, amount, date). "Available now" leaves it out. An expense can be paid from a reservation, and one that would use reserved money asks for confirmation. Closing a reservation frees the rest. Organisers ask for money at `/admin/fund-requests` for an activity and date, giving the reason, with an amount against each budget line it needs, from a project that is running today; finance reserves each line (the amount can be changed) or declines on the Reserved tab, and the organiser is emailed the details and next steps. CA fees, administration, communications and staff lines cannot be requested; change this per project under Budget, Categories of this project. A line with no budget left in the project is not offered. Each project keeps its own category list; new projects start with the standard ones. Needs `migrations/069_project_categories.sql`. Needs `migrations/067_project_reservations.sql`.

Receipts, bank statements and approvals are kept in the project's Drive folder; Engage does not control who can open it. Files uploaded before this change stay in `uploads/finance/`, so keep backing it up. Needs the PHP `zip` extension and, on an existing database, `migrations/041_project_ledger.sql`, `042_project_approved_total.sql`, `043_project_interest.sql` and `044_project_drive_folder.sql`, in that order.

The staff workspace (`/admin/dashboard`) opens with the project ledger, then every section, listed in groups (People, Programs, Resources, Support) with waiting counts. Choosing one shows that section alone, at an address such as `/admin/dashboard#assets`.

Membership review has its sections as tabs across the top and keeps only open applications in its queue. Accepted people are listed under Members, one row each with chapters, Member ID, expiry and a card PDF link (also linked from the dashboard's Members and records), and rejected applications under the Rejected filter.

### Events, community records and support

- **Event cards:** create events, add or import participants with roles, preview cards and download a print file.
- **Community records:** Conversation Hour attendance and the technical contributors list.
- **Member support:** members raise questions, suggestions and complaints; DCW Support replies, assigns and sets status.
- **Email a member:** send a message with an optional PDF, named by document type, without revealing the member's address. Basic formatting (bold, italic, lists, links) is supported, with a live preview and a Preview button that shows the exact email.
- **Email many members (owners only, `/admin/email-bulk`):** preview and queue one message to all active members or one chapter, optionally narrowed to chosen members (filter, select all or none), with an optional PDF named for each member. A cron job sends it slowly in the background; queued messages can be cancelled and progress is shown on the page. The PDF is kept only until the message is done or cancelled.
- **Technical issues:** staff and members report problems; the technical team triages them and runs portal diagnostics.

## Roles and access

An account can hold several roles. Owners can reach every staff area (some self-review restrictions still apply).

| Role | Main areas |
| --- | --- |
| `owner` | Everything, plus team management, audit log, chapter theme preview and bulk email |
| `organizer` | Forms, application and feedback review, contests, event cards, member activity |
| `finance` | Payment queue, closed requests, receipts, contest prizes, project ledger |
| `support_reviewer` | Reimbursement and Internet Support review, goodies, gadgets, email a member |
| `member_support` ("DCW Support") | Member support conversations |
| `membership_reviewer` | Membership review, cards, forms, public directory, community records, member activity |
| `membership_coordinator` | Membership review and forms for assigned chapters |
| `technical_manager` | Technical issues and diagnostics |

Each team member has a name, set on the invitation, the Team page or Account security. Team emails greet them by it and workspace pages show it in place of the email address. Records and logs still store the address. Needs `migrations/048_staff_names.sql`.

Staff join by emailed invitation. Owners manage roles and chapter assignments at `/admin/team`.

### Staff sign-in security

- Two-factor sign-in (authenticator app plus 10 single-use recovery codes) is required for owners and finance, and optional for others at `/admin/security`.
- Owners and finance stay signed in on a remembered device for 30 days at most. A remembered device skips the code step.
- Team changes and two-factor resets ask for the password (and code) again after 15 minutes. So do payments, contest prizes and bulk email, except on a remembered device, where they ask after 15 days without one of these actions. Needs `migrations/039_remember_confirmed_at.sql`.
- Admin sign-in, application tracking and Member ID recovery are rate-limited by account and IP.

## Technology

- PHP 8.2 or newer, using PDO
- MySQL 8.0+ or MariaDB 10.4+
- Composer dependencies: PHPMailer (7.5.2 or newer, for its security fixes) for email and mPDF for PDF generation
- HTML, CSS, and vanilla JavaScript; a PHP front controller handles application routes
- One shared page frame, menu and stylesheet for public, member, admin and finance pages (see [docs/UI.md](docs/UI.md)). Signed-in pages get a side menu and an accessibility script (`assets/js/a11y.js`).
- Apache with `mod_rewrite` and `.htaccess` support for the provided rewrite and access-control rules

## Repository layout

```text
.
├── .github/       # GitHub Actions workflows and templates
├── assets/        # Frontend assets
├── bin/           # Administrative and maintenance CLI tools
├── cron/          # Scheduled privacy and retention jobs
├── docs/          # Project notes and database-related documentation
├── includes/      # Initialization, configuration, auth, database, mail and shared services
├── migrations/    # Upgrade scripts for existing databases
├── models/        # Application and domain logic (large ones are split into trait files beside them; large pages keep their parts in a folder of the same name)
├── tests/         # Unit, browser and end-to-end checks
├── uploads/       # User-uploaded files; served only through an access-checked route
├── views/         # Public, member, admin, finance and form pages
├── composer.json
├── database.sql   # Complete schema for a fresh database
└── index.php      # Front controller (route table in includes/router.php)
```

## Local setup

### Requirements

Install PHP 8.2+, Composer, and MySQL 8.0+ or MariaDB 10.4+. PHP needs the `pdo_mysql`, `mbstring`, `gd`, `curl`, `openssl`, `fileinfo` and `simplexml` extensions. For Apache deployments, enable `mod_rewrite` and allow the repository's `.htaccess` rules to run.

### 1. Install dependencies

```bash
git clone https://github.com/Deoband-Community-Wikimedia/dcw-engage.git
cd dcw-engage
composer install
```

### 2. Configure the application

Copy the configuration template and edit it for your environment:

```bash
cp includes/config.example.php includes/config.php
```

Set the application URL and environment, database credentials, SMTP settings, and security secrets in `includes/config.php`. The same file holds the membership card signer, Wikimedia OAuth and WhatsApp group link settings. Use strong, unique secrets for `field_encryption_key` and `otp_secret`; configure the field-encryption key as a base64-encoded 32-byte key (`field_encryption_key` is empty in the example on purpose; generate one with `php -r "echo base64_encode(random_bytes(32)), PHP_EOL;"`, and `/admin/tech-diagnostics` shows whether the key in use is valid). Keep `config.php` private and never commit it. The example configuration is not suitable for production unchanged.

Two settings under `security` control sign-in and browser protections: `two_factor_required` (default `true`) and `csp_mode` (`report-only` by default, `enforce` or `off`). In report-only mode, violations are logged to `app_errors.log` as `CSP violation` lines. Switch to `enforce` once the log is clean.

Email-dependent features—including verification, invitations, password recovery, and notifications—require working SMTP settings.

### 3. Create and initialize the database

Create an empty database, then import the complete schema:

```bash
mysql -u root -p your_database_name < database.sql
```

A fresh installation needs `database.sql` only. Do **not** run the files in `migrations/` on a new database; they are for upgrading older installations. Database settings and credentials are configured in `includes/config.php`.

### 4. Create the first owner account

No administrator is seeded in the database. Create the first owner from the command line:

```bash
php bin/create_admin.php admin@example.com
```

### 5. Start the application

For local development, PHP's built-in server can use the front controller as its router:

```bash
php -S localhost:8000 index.php
```

Then visit `http://localhost:8000/`. Useful routes include:

| Route | Purpose |
| --- | --- |
| `/membership`, `/members`, `/members/activity` | Membership, directory, public activity |
| `/track`, `/contests`, `/asset_register` | Status lookup, contests, gadget register |
| `/{form-slug}` | A published form |
| `/member/login`, `/member/dashboard` | Member sign-in and dashboard |
| `/member/support`, `/member/talk` | Internet Support and reimbursement; support conversations |
| `/member/goodies`, `/member/gadgets` | Points and goodies; gadget loans |
| `/admin/login`, `/admin/dashboard` | Staff sign-in and dashboard |
| `/admin/form_manager`, `/admin/builder` | Forms |
| `/admin/application-review`, `/admin/membership-review`, `/admin/feedback-review` | Review queues |
| `/admin/reimbursements/review`, `/admin/internet-review` | Support request review |
| `/admin/goodies`, `/admin/assets`, `/admin/contests`, `/admin/event-cards` | Program administration |
| `/finance` | Combined payment queue |
| `/finance/projects` | Project reports |

The full route list is in `includes/router.php`.

Code finds files on disk through `includes/paths.php`, not `DOCUMENT_ROOT`. A staged plan for serving the site from a `public/` folder (on hold) is in [docs/PUBLIC_WEB_ROOT.md](docs/PUBLIC_WEB_ROOT.md).

For production, deploy behind a web server configured to use the repository's rewrite and access-control rules. Do not expose configuration, SQL files, internal PHP directories, or uploaded files directly. The `/file` route checks access before returning uploaded content. It finds the application that holds a file through the `application_files` table; if files go missing from that index, `php bin/backfill_application_files.php` rebuilds it.

### Releases

A push to `main` runs all the checks in `verify.yml`, then uploads over FTP. The upload does not run migrations and does not check for them: when a release adds a file to `migrations/`, apply it on production (`php bin/migrate.php up` where you have a shell). Pages that need the new tables fail until you do.

## Optional integrations

- **Certificates:** copy `includes/certs_db.example.php` to `includes/certs_db.php` and configure read-only credentials for the certificates database (view definition in `docs/member_certificates_view.sql`). Without it, the member certificates section has no data.
- **What's on events:** read from the public DCW wiki API. Copy `includes/events_db.example.php` to `includes/events_db.php` only to change the API URL or Cargo table.
- **Wikimedia sign-in for contests:** set `wikimedia_oauth` `client_id` and `client_secret` in `config.php`. The callback defaults to `<app.url>/contests/callback`.

These real configuration files are gitignored. Never commit credentials.

## Scheduled jobs and maintenance

Run these from the CLI through the host's scheduler, after reviewing each script and your retention requirements.

| Script | Suggested frequency | What it does |
| --- | --- | --- |
| `cron/asset_daily.php` | Daily | Closes stale borrow requests, handles usage reports, recall reminders and alerts, and deletes old recall chats |
| `cron/fetch_wiki_activity.php` | Nightly | Refreshes activity for members with verified usernames |
| `cron/fetch_contests.php` | Regularly while contests run | Refreshes participants' contest pages |
| `cron/scrub_pii.php` | Daily | Scrubs Accepted and Rejected applications after 6 months and Dispatched ones after 30 days (never membership), removes orphaned uploads and clears old goodies delivery details. Run `php cron/scrub_pii.php --dry-run` first: it prints what a real run would do and changes nothing. With `privacy.retention_rules` on, it also rejects applications awaiting the applicant for over 30 days and scrubs them 90 days later, scrubs never-submitted drafts on closed forms after 90 days and discarded applications after 6 months, and lists old New and Under Review ones |
| `cron/scrub_feedback.php` | Daily | Anonymises old feedback and clears its verification records |
| `cron/send_member_bulk.php` | Every 5 minutes | Sends queued bulk member emails, 30 per run (`BULK_PER_RUN`), retrying failures up to 3 times |
| `bin/expire_info_requests.php` | Daily | Closes unanswered sent-back reimbursements |
| `bin/purge_receipts.php` | Hourly | Deletes receipts of paid claims after finance confirms download |

Other tools: `bin/create_admin.php` (create an owner or reset a password), `bin/reset_2fa.php` (reset a lost two-factor device), `bin/backfill_tracking_ids.php` and `bin/backfill_applicant_names.php` (one-off data repairs; the latter supports `--dry-run`).

**Upgrading an existing database.** `php bin/migrate.php` lists pending migrations and `php bin/migrate.php up` runs them. Back up the database first: a failed file cannot be rolled back.

First time only: run by hand any migration below that you have not run yet, then `php bin/migrate.php baseline`, which records every file as applied without running it. On a fresh install from `database.sql`, run `baseline` right away.

Before the baseline, run any of these you have not run yet, once each, in this order (apply older files in `migrations/` first if your installation predates them):

Migration files are numbered in the order they run; give a new one the next number. Delete old-named copies from a server that still has them.

- `migrations/001_reimbursement_info_requested_status.sql` ("Info Requested" reimbursement status)
- `migrations/028_application_history.sql` (application decision history)
- `migrations/029_remember_tokens.sql` ("Keep me signed in")
- `migrations/030_rate_limits.sql` (database-backed rate limits)
- `migrations/046_reimbursement_payment_fix.sql` (payout correction after a failed payment)
- `migrations/045_member_bulk_email.sql` (bulk email queue), then schedule `cron/send_member_bulk.php`
- `migrations/031_member_bulk_attachment.sql` (PDF on bulk email; adds columns to the table above)
- `migrations/033_member_bulk_optout.sql` (members who unsubscribed from announcements). Run `php bin/migrate.php up`. Until it is run, bulk email is not sent and cannot be queued, because every announcement carries an unsubscribe link (which also needs a valid `security.field_encryption_key`)
- `migrations/032_admin_2fa.sql` (two-factor sign-in for staff). Needs a valid `security.field_encryption_key`. Until it is run, two-factor simply does not run and `/admin/tech-diagnostics` says so. Owners and finance set it up at their next sign-in. A lost phone: an owner uses **Reset two-factor** on the Team page, or on the server `php bin/reset_2fa.php <email>`. Emergency off switch: `'two_factor_required' => false` in `config.php`.
- `migrations/034_application_files.sql` (index of uploaded files per application). Run `php bin/migrate.php up`, then `php bin/backfill_application_files.php` straight away: until the backfill finishes, older application files return "File not found". Before the migration, `/file` works as it did
- `migrations/035_review_filters.sql` (saved review filters).
- `migrations/039_remember_confirmed_at.sql` (remembers when a device last confirmed). Staff are asked for password and code again only on a new device or after 30 days without a sign-in or sensitive action.

Do not run migration or data-maintenance scripts blindly against production.

GitHub Actions workflows are in `.github/workflows/` (`verify.yml` and `deploy.yml`). Review the deployment workflow and required repository secrets before using it for a deployment.

## Tests and CI

`.github/workflows/verify.yml` runs on every pull request to `main`: unit tests and a PHP syntax check, PHPStan (level 0), `composer audit`, browser checks and end-to-end scripts. `deploy.yml` runs on every push to `main`.

To run the main checks locally (the tests need PHPUnit 9.6, the unit tests need `pdo_sqlite` and `zip`, the browser checks need Node):

```bash
phpunit -c tests/phpunit/unit.xml      # no database server needed
phpunit -c tests/phpunit/phpunit.xml   # database tests: see tests/phpunit/bootstrap.php
find . -type f -name '*.php' -not -path './vendor/*' -exec php -l {} \;
npm install --no-save jsdom@26.1.0
for t in tests/js/*_test.js; do node "$t"; done
```

The end-to-end scripts in `tests/e2e/` need MariaDB, Python with `requests`, and a **throwaway** database and checkout: `tests/e2e/setup.php` writes `includes/config.php` and refuses to overwrite an existing one. See the `end-to-end` job in `verify.yml` for the steps. `e2e_2fa.py` expects the 30-day rule: no re-check on a recently confirmed device.

## Security and contributing

Please read [SECURITY.md](SECURITY.md) before reporting security issues and [CONTRIBUTING.md](CONTRIBUTING.md) before submitting changes. Do not commit credentials, private configuration, production data, or uploaded files. Preserve the existing authorization, CSRF, prepared-statement, upload-validation, and data-retention protections when changing the application.

Page layout and styling conventions are in [docs/UI.md](docs/UI.md).
