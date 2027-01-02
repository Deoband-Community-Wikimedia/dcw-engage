# DCW Engage: Status and Working Plan

Living document: what is built, what is in progress and what is left. See [README.md](../README.md) for feature detail and setup.

Last updated: 2026-12-27

Legend: ✅ built · 🟡 partial or waiting · ⬜ not started

"Built" means the code is in the repository. It does not mean every flow has been tested in production.

## Where we are

Engage has grown from a form builder into DCW's operations portal, covering public pages, applications, membership, a member portal, support and finance queues, gadgets, goodies, contests and events. The current focus is closing the December 2026 audit: privacy retention, style clean-up, tests and the checks that need a person.

## What is built

| Area | State | Includes |
|---|---|---|
| Public site | ✅ | Home, application tracking, member directory and activity, gadget register, membership and event card checks |
| Forms | ✅ | Builder with sections and conditional sections, file upload with drag and drop, email verification, per-field error messages, drafts and resume links, deadlines, link-only forms, notification addresses, preview, optional multi-step layout |
| Form kinds | ✅ | Program applications, scholarships and fellowships, swag, feedback, membership |
| Application review | ✅ | Single and bulk status changes, send back, notes, history, status emails, CSV export |
| Scholarships | ✅ | Award and decline letters, awardee confirmation, reminders |
| Swag | ✅ | Dispatch with courier details and email |
| Membership | ✅ | Join and renew for four chapters (one renewal form per chapter), scoped review, Member IDs that carry a member's records, cards with QR and PDF |
| Member portal | ✅ | Sign-in and recovery, dashboard, profile, Wikimedia activity, applications, certificates (needs configuration) |
| Points and goodies | ✅ | Claims, awards with second review, catalogue, cart, stock, fulfilment |
| Internet Support | ✅ | Eligibility, review, recharge, receipts |
| Reimbursements | ✅ | Itemised claims, review, payment, payout correction after a failed payment, receipt PDFs |
| Gadgets | ✅ | Inventory, borrowing, reports, recalls, pickup, defaults |
| Contests | ✅ | Writing contests with jury, leaderboard and rewards; photo contests with Commons import and jury rounds; winner emails, private prize links, Amazon or Flipkart vouchers, prize receipt PDFs |
| Events and records | ✅ | Event cards, Conversation Hour attendance, technical contributors |
| Support | ✅ | Member conversations, email a member with formatting (bold, italic, lists, links) and a live preview, bulk email queue with PDF and chosen recipients (owners), problem reports, diagnostics |
| Team and audit | ✅ | Invitations, multiple roles, chapter scoping, audit log, chapter themes |
| Staff sign-in security | ✅ | Two-factor (required for owners and finance), recovery codes, password confirmation before sensitive actions, database-backed rate limits |
| Automated checks | ✅ | On pull requests: PHP lint and tests, PHPStan (level 0), composer audit, browser checks, end-to-end scripts. The 2FA script follows the 30-day re-check rule |
| Project ledger | ✅ | Approved total, category budgets with TDS and reallocations, money received and bank interest, expenses with receipt status, Drive folder link, CA pack. Finance and owners only |
| Scheduled jobs | ✅ | Data scrubbing, contest and activity fetching, gadget reminders, reimbursement and receipt clean-up, bulk email sending |

### More detail

| Item | State | Notes |
|---|---|---|
| Rating scale and radio fields | ✅ | Rating is a fixed 1 to 5 scale. Conditional sections still depend on dropdowns only |
| Nested dropdowns (Club → Active Call) | ✅ | Conditional sections can depend on a dropdown inside another conditional section. Each club has its own call dropdown in its own section |
| Alert emails by answer | ✅ | Per option on dropdown, radio and multiple-choice questions, added to the form's addresses. Not on feedback forms |
| Review queue filters by answer | ✅ | One program at a time; the address can be bookmarked |
| Saved filters inside Engage | ✅ | Per staff account, up to 20. Needs `migrations/035_review_filters.sql` |
| "File or link" either/or required rule | ✅ | Upload a file or share a link |
| Upload file names | ✅ | Older files keep their names |
| Rate limiting on public actions | ✅ | Admin sign-in, tracking and Member ID recovery are limited by account and IP; email codes (per address and IP), member emails and the live preview are capped. Member sign-in uses its own per-account lock. Contest entry checks, resume-link uploads and award receipts are capped |
| Unsubscribe link on bulk email | ✅ | Every announcement ends with a personal unsubscribe link and carries the `List-Unsubscribe` headers (one-click for Gmail and Yahoo). Members who unsubscribe are left out of later announcements, and checked again just before each send. Account emails and one-to-one messages are not affected. Needs `migrations/033_member_bulk_optout.sql` and a valid `security.field_encryption_key` |
| Strict style policy | ✅ | `style-src` needs the nonce. Only the email, event card and letter previews allow inline styles |
| PHPUnit | ✅ | All PHP tests run under PHPUnit: `tests/phpunit/unit/` (no database server) and `tests/phpunit/` (MariaDB) |
| Migration runner | ✅ | `bin/migrate.php`, run over SSH after a deploy. The deploy does not stop for new migrations |
| `application_files` table | ✅ | `/file` looks a file up by index. Needs `migrations/034_application_files.sql`, then `php bin/backfill_application_files.php`. Review search still reads the answer text with `LIKE`, which this table cannot replace |

## Recent changes

- ✅ Project ledger: every reservation has a budget category, and the Budget tab shows what is reserved in each. Needs `migrations/068_reservation_categories.sql`.
- ✅ Writing contests: the jury and organisers can disallow a participant (their entries stop counting) and email them through Engage. Needs `migrations/066_contest_moderation.sql`.
- ✅ The workspace opens on an overview of all sections instead of the Review tab; a section opens on its own and Back returns to the overview. The sidebar is gone.
- ✅ The overview lists sections as rows in three columns, below the project ledger. Goodies and Swag are under Resources.
- ✅ Membership review sections are tabs across the top, giving the list the full width.
- ✅ Simpler Members list in membership review: four columns, no clipped buttons, readable on a phone.
- ✅ Removed the 15-minute re-check: password and two-factor code are asked again only on a new device or after 30 days.
- ✅ Members and records has a Members entry for accepted members; rejected membership applications leave the queue and stay under the Rejected filter.
- ✅ Migration files are numbered in run order (`001_` onwards); the migration tool carries over what has already run.
- ✅ Team members have names: asked on invitations, editable on the Team page and Account security, used in team emails and shown where an address was. Needs `migrations/048_staff_names.sql`.
- ✅ Team confidentiality agreement: no workspace access until accepted; asked on the invitation page or at next sign-in; owners email pending members from the Team page. Needs `migrations/047_team_agreement.sql`.

Project ledger (#434):

- ✅ Money in the bank can be reserved for planned activities; "available now" excludes it. Organisers can request it at `/admin/fund-requests` and are emailed the decision, with the details and next steps. Needs `migrations/067_project_reservations.sql`.
- ✅ Fund requests come only from a running project, and one request can cover several budget lines, each decided separately. A reason is compulsory. Only lines with budget left in the project are offered.
- ✅ Project closing: financial and procedural, each locking its tab; approval date (`migrations/073_application_approved_on.sql`). Needs `migrations/072_project_closure.sql`.
- ✅ Project applications: draft, submitted, approved or not funded; approval creates the ledger project. Needs `migrations/071_project_applications.sql`.
- ✅ Project reports: one page per project with Finance (finance, owners) and Metrics (organisers, owners) tabs; `/admin/metrics` redirects there.
- ✅ Project metrics: targets and results per project, for any past dates. Members’ content edits are fetched on demand; DCW contest entries are included; chosen usernames can be left out of wiki reading; Commons counts uploads; translatewiki.net is entered by hand. A long run carries on after a cut-off request.
- ✅ Each project has its own categories (Budget tab); the ledger page shows one card per project. Needs `migrations/069_project_categories.sql`.
- ✅ Money received is entered after TDS; the available balance shows on every tab and the dashboard.
- ✅ One Budget tab: a pre-TDS amount for every category, with after TDS, spent and remaining.
- ✅ Bank interest can be recorded and used on project-related activities, apart from the grant.
- ✅ Files are kept in a Google Drive folder per project instead of being uploaded; expenses have a receipt status and serial number; project details moved to a Settings tab.
- ✅ New project and Manage categories open from buttons on the ledger list; the Drive link box matches the other fields.
- ✅ Removed "Unused budget" from the Overview, as it counted TDS money that never arrives.
- ✅ The dashboard shows only projects running today (India time); upcoming and ended ones stay on the ledger page. A project that has not started reads "Starts in N days".
- Needs the project ledger files in `migrations/`, in number order.

Contest word counting:

- ✅ Contests count words added, so replacing poor text with referenced text counts in full. Back-to-back edits are compared as one. `contest_revision_words` is no longer used.

Account and contest work (#407):

- ✅ Staff can change their password on `/admin/security`.
- ✅ Remembered sign-in lasts 30 days for owners and finance, with a longer confirmation window for payments and bulk email.
- ✅ Contest winners are emailed on publish and can send prize details through a private link, without signing in.
- ✅ Winners choose Amazon or Flipkart for vouchers, and each paid prize has a receipt PDF.

Code health follow-up (#391):

- ✅ `AssetModel.php`, `PointsModel.php`, `ReimbursementModel.php` and the application review page are split into smaller files (code moved unchanged).
- ✅ `dcwwiki.org/engage/...` addresses are redirected to the subdomain, keeping the path and query string (`.htaccess`).
- ✅ Short answer and long answer questions can have a minimum and maximum length, set in the builder.

Since #357:

- ✅ The plain PHP test scripts are now PHPUnit tests in `tests/phpunit/unit/`; the "PHP Syntax Check" job runs them.
- ✅ `MemberModel.php`, the goodies admin page and the membership review page are split into smaller files (code moved unchanged), with `tests/phpunit/MemberTest.php`.
- ✅ `InternetSupportModel.php` is split into submission, review, send-back and finance parts (code moved unchanged), with `tests/phpunit/InternetSupportTest.php`.
- ✅ Step 1 of the `public/` web root plan: picture folders and asset files are found without relying on the web root (`includes/paths.php`). No files moved.
- ✅ Multi-step forms: a per-form switch in the builder shows one titled section per step, with a progress bar (`assets/js/form-steps.js`). Off by default. Not yet tried on a phone or with a screen reader.
- ✅ Application stats page: totals per program that stay after scrubbing.
- ✅ Conditional sections can be chained (Club, then call, then questions about the call).
- ✅ The review queue can be filtered by an answer within a program.
- ✅ Alert emails can depend on the answer (for example a different organiser for each club).
- ✅ `/file` finds application uploads through the new `application_files` table instead of scanning every answer.
- ✅ Receipts on new reimbursement claims carry the tracking ID; PHPUnit tests; new passwords are checked against known breaches.
- ✅ Errors that are caught and ignored are no longer silent. `app_log_ignored()` writes every one to `app_errors.log` with the file and line that ignored it; a missing table or column is logged once an hour as `MIGRATION?` (before, a missing table left no trace).
- ✅ The older date formatter wrappers are gone: callers use `ist_format()`, `ist_datetime()` and `ist_label()` directly (`includes/dates.php`).

Pull requests #347 to #357:

- ✅ Live preview for email a member, PDF and chosen recipients for bulk email, and two-factor sign-in for staff (#347).
- ✅ Content-Security-Policy with a script nonce, a report endpoint and a markup lint (#348).
- ✅ Live preview is rate-limited (#349); repeated 404 log lines are sampled (#350).
- ✅ PHPMailer is at 7.5.3, clearing the advisory that failed `composer audit`.
- ✅ Database tests connect as `root` unless `ENGAGE_TEST_DB_USER` is set, including tests that open a second connection.
- ✅ The 2FA replay check resends the set-up code itself, so it no longer fails when a 30-second step passes mid-run.
- ✅ A membership application sent back to the applicant lets them correct their name.
- ✅ Emails to members use the same wikitext as forms, not Markdown.
- ✅ Marking a reimbursement paid or an internet recharge done adds it to a project's expenses.
- ✅ Past projects can be recorded by their totals, and Projects shows spending per year. Needs `migrations/075_past_project_totals.sql`.
- ✅ Past project totals take bank interest, underspend kept and used later, and the amount spent in the later year. Needs `migrations/076_past_project_carry.sql`.
- ✅ Held underspend of a past project is recorded as it is spent: date, activity, amount and approving program officer. Needs `migrations/077_underspend_uses.sql`.
- ✅ Past project totals take TDS deducted, which counts as neither spent nor available. Needs `migrations/078_past_project_tds.sql`.
- ✅ Projects shows running and upcoming first and folds past ones with a status colour; a leftover can be dismissed. Needs `migrations/079_underspend_dismissed.sql`.
- ✅ Finance has the finance and application actions and the dashboard tiles; fund requests carry from and to dates; closing controls tidied. Needs `migrations/080_dated_fund_requests.sql`.
- ✅ Wikiquote contests (English and Urdu): counts the sourced quotes a participant adds, with a minimum introduction for new pages. Needs `migrations/074_quote_contests.sql`.
- ✅ CI runs the browser checks (#351), composer audit (#352), PHPStan (#355) and the end-to-end scripts (#357).
- ✅ New application uploads carry the tracking ID (#353).
- ✅ Public forms show server-side errors under each field, with a summary (#354).
- ✅ Inline styles on the public form pages moved into `engage.css` (#356).

Audit follow-up (#314) and one shared layout (#255):

- ✅ One look for every page: `assets/css/shell.css` (solid header, flat cards and buttons, compact tables), one content width, a side menu on signed-in pages, and a Back link on every page that is not a top-level one.
- ✅ Accessibility script `assets/js/a11y.js`: links labels, hints and errors to their fields, announces messages and moves focus to the first error.
- ✅ Dashboard "Waiting longest" list for applications; Event cards action on the title line.
- ✅ Error pages (`engage_error()`) instead of bare `die()` text in views.
- ✅ Submit tokens are signed, so long queues no longer lose them.
- ✅ A recurring event can be claimed again: a claim is a duplicate only when both the event name and the event date match.
- ✅ Reimbursement five-day window uses the claim timezone, not UTC.
- ✅ Member ID changes move all of the member's records; renewal of more than one chapter; payout correction after a failed payment.
- ✅ Email preview, document type for attachment names, and the bulk email queue.
- ✅ `cron/scrub_pii.php --dry-run` (reports, changes nothing; unknown flags are refused) with tests for its redaction rules (`includes/pii_scrub.php`). Keep it off cron until a person has read a dry run on the live data.
- ✅ `app_errors.log` rotates at 5 MB and keeps the 5 newest rotated files (names still end in `.log`).
- ✅ `field_encryption_key` is empty in `config.example.php` and checked on `/admin/tech-diagnostics`.
- ✅ Dependabot (Composer and GitHub Actions) and a deploy allow-list that leaves docs, migrations, `database.sql` and the Composer manifests off the server.
- ✅ Wording: "Kindly" and the "Notice:" label are gone from pages and emails (plain instructions instead).
- ✅ The member sign-in page gives one message for a wrong password and for a locked account, so it no longer shows that a Member ID exists; a locked account also takes the same time to answer as a wrong password.
- ✅ Workflows run with a read-only `GITHUB_TOKEN` (`permissions: contents: read`).
- ✅ `/file` releases the session lock before it streams a receipt or an application file.
- ✅ `app_log()` folds every kind of line break (CRLF, CR, LF) into one line in unredacted dev lines too; the chapter names on `/membership` come from `MemberModel::CHAPTER_NAMES`; tests for attachment file names (`tests/phpunit/unit/MemberMessageTest.php`); form labels in `views/` are linked to their fields, with a markup check in `tests/phpunit/unit/LabelLintTest.php`.
- ✅ Browser validation failures show a message under each bad field and an error summary at the top of the form, and set `aria-invalid` (`assets/js/a11y.js`). Server-printed errors are left as they were. A hand-run check is in `tests/js/a11y_validation_test.js` (needs `jsdom`; not part of CI).
- ✅ Sentence case for email subjects, buttons and headings, with `tests/phpunit/unit/SentenceCaseTest.php` to keep it that way. Names and defined terms (DCW, Member ID, Conversation Hour) are on an allow-list in that test.
- ✅ One India-time helper, `includes/dates.php` (`ist_format()`, `ist_datetime()`, `ist_label()`). The older formatters call it, so there is one conversion. Empty or unreadable values now give an empty string instead of the current time. Community records showed the wrong day for `logged_at`, `added_at` and `removed_at` late in the UTC day; fixed (`tests/phpunit/unit/DatesTest.php`).
- ✅ Success screens say what happens next (`includes/next_steps.php`): application received, draft saved, feedback sent, edits saved, Internet Support and reimbursement requests, with a link to check status.
- ✅ Uploads: the extension has to match the file's detected content (a PNG renamed `.pdf` is refused), names with several dots are accepted, and stored names are `application_<tracking ID>_<field>_<random>` with no applicant name or Member ID (`tests/phpunit/unit/FileUploaderTest.php`).
- ✅ Email a member: `**bold**`, `*italic*`, bullet and numbered lines and `[text](https://…)` links, escaped before any mark is turned into HTML. The text part and the inbox preview line carry no marks. Toolbar buttons type the marks into the box and stay hidden without JavaScript (`tests/phpunit/unit/MemberMessageFormatTest.php`; hand-run `tests/js/email_toolbar_test.js`).
- ✅ Earlier: shared review cards for contests, jury queue design, photo contest tabs, grouped dashboard sidebar.

## Not built yet

| Item | State | Notes |
|---|---|---|
| Custom validation rules on forms | 🟡 | Browser and server errors show per field with a summary. The builder offers minimum and maximum length; there are no other custom rules. Not yet tried with screen readers |
| Malware scan on uploads | ⬜ | Planned for later. Content type and extension are checked; files are not virus-scanned |
| Encryption key rotation | ⬜ | Not planned for now |
| `public/` web root | 🟡 | [Plan](PUBLIC_WEB_ROOT.md) written and step 1 done. Moving files is on hold: hPanel showed no way to change the subdomain's folder. Internal folders are blocked by `.htaccess`. Tracked in #393 |

## Needs a person

**Devices and browsers**

- Multi-step forms on a phone and a desktop, before turning them on for a live program.
- Mobile upload and form flows on real devices.
- Validation summary in Chrome, Firefox and Safari (desktop and mobile), and once with a screen reader.
- Success screens and two-factor pages on real devices and with a screen reader.
- Application stats, saved filters and length rules in a real browser, desktop and phone.
- Account security forms on desktop and phone.
- Member menu: opens fully on screen with no sideways scrolling, closes on outside click and Esc, works by keyboard, and every link opens, including both sign-out options.
- Both contest results pages and the winner email on desktop and phone.

**Staging**

- Success screens: check the step wording against how reviewers and finance work.
- Team page "Reset two-factor", and the confirm step on a payment, a role change and a bulk email.
- `password123` is refused and a strong passphrase is accepted.
- Upload typical CVs and receipts (PDF and `.docx`) and confirm none is wrongly refused.
- Trusted device (owner or finance): restart the browser and make a payment; a team role change still asks after 15 minutes; signing out and changing password end the trust.
- Contests: publish a test contest and use the emailed link signed out; join with Wikimedia and confirm the winner email arrives.
- Prizes: choose a voucher, mark it sent and download the receipt; pay a UPI prize and check the masked ID on the receipt.

**Project ledger**

- Check every tab in a browser, on desktop and phone.
- Check the workspace overview and each section on desktop and phone, with owner and limited roles.
- Check the dashboard with a running, an upcoming and an ended project, and with none running.
- Add each project's Drive folder link and limit folder access to finance and owners.
- Confirm that entries marked "Uploaded to Drive" have their file there.

**Server and email**

- Run `php bin/backfill_application_files.php`.
- Resend the winner email for any voucher not yet sent, so the winner can choose one.
- Update mail filters that match the old Title Case subject lines.
- Email formatting in Gmail, Outlook and Apple Mail, including dark mode, and a bulk PDF through the real SMTP server.

## Decisions

- **Remembered devices and two-factor:** a remembered device skips the two-factor code. Remember-me lasts up to 6 months, or 30 days from sign-in for owners and finance. On a remembered device, payments and bulk email ask for the password again after 15 days without one of them. Team changes and two-factor resets always ask after 15 minutes.
- **Form storage:** forms share one database. Questions are stored in `forms.schema_json` and answers as JSON in `applications.form_data`. We do not plan a separate database per form. Uploaded files are indexed in `application_files`; finding a word in the answers still scans JSON with `LIKE`.

## Suggested next steps

1. Run the checks that need a person.
2. Watch the `CSP violation` log for a few days after the strict style policy is deployed.
3. Plan the malware scan (later).

**Security:** two-factor sign-in (authenticator app, recovery codes) is required for owners and finance and optional for others. Remember-me is 30 days for owners and finance; see Decisions for when the password is asked again. The Content-Security-Policy mode is set per server (`security.csp_mode`); the example configuration ships as `report-only`.
