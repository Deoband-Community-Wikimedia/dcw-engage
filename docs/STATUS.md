# DCW Engage: Status and Working Plan

Living document: what is built, what is in progress and what is left. See [README.md](../README.md) for feature detail and setup.

Last updated: 2026-12-22

Legend: ✅ built · 🟡 partial or waiting · ⬜ not started

"Built" means the code is in the repository. It does not mean every flow has been tested in production.

## Where we are

Engage has grown from a form builder into DCW's operations portal, covering public pages, applications, membership, a member portal, support and finance queues, gadgets, goodies, contests and events. The current focus is closing the December 2026 audit: privacy retention, style clean-up, tests and the checks that need a person.

## What is built

| Area | State | Includes |
|---|---|---|
| Public site | ✅ | Home, application tracking, member directory and activity, gadget register, membership and event card checks |
| Forms | ✅ | Builder with sections and conditional sections, file upload with drag and drop, email verification, per-field error messages, drafts and resume links, deadlines, link-only forms, notification addresses, preview |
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
| Contests | ✅ | Writing contests with jury, leaderboard and rewards; photo contests with Commons import and jury rounds |
| Events and records | ✅ | Event cards, Conversation Hour attendance, technical contributors |
| Support | ✅ | Member conversations, email a member with formatting (bold, italic, lists, links) and a live preview, bulk email queue with PDF and chosen recipients (owners), problem reports, diagnostics |
| Team and audit | ✅ | Invitations, multiple roles, chapter scoping, audit log, chapter themes |
| Staff sign-in security | ✅ | Two-factor (required for owners and finance), recovery codes, password confirmation before sensitive actions, database-backed rate limits |
| Automated checks | ✅ | On pull requests: PHP lint and tests, PHPStan (level 0), composer audit, browser checks, end-to-end scripts |
| Scheduled jobs | ✅ | Data scrubbing, contest and activity fetching, gadget reminders, reimbursement and receipt clean-up, bulk email sending |

## Recent changes

Since #357:

- ✅ Receipts on new reimbursement claims carry the tracking ID; PHPUnit tests; new passwords are checked against known breaches.

Pull requests #347 to #357:

- ✅ Live preview for email a member, PDF and chosen recipients for bulk email, and two-factor sign-in for staff (#347).
- ✅ Content-Security-Policy with a script nonce, a report endpoint and a markup lint (#348).
- ✅ Live preview is rate-limited (#349); repeated 404 log lines are sampled (#350).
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
- ✅ `app_log()` folds every kind of line break (CRLF, CR, LF) into one line in unredacted dev lines too; the chapter names on `/membership` come from `MemberModel::CHAPTER_NAMES`; tests for attachment file names (`tests/member_message_test.php`); form labels in `views/` are linked to their fields, with a markup check in `tests/label_lint_test.php`.
- ✅ Browser validation failures show a message under each bad field and an error summary at the top of the form, and set `aria-invalid` (`assets/js/a11y.js`). Server-printed errors are left as they were. A hand-run check is in `tests/js/a11y_validation_test.js` (needs `jsdom`; not part of CI).
- ✅ Sentence case for email subjects, buttons and headings, with `tests/sentence_case_test.php` to keep it that way. Names and defined terms (DCW, Member ID, Conversation Hour) are on an allow-list in that test.
- ✅ One India-time helper, `includes/dates.php` (`ist_format()`, `ist_datetime()`, `ist_label()`). The older formatters call it, so there is one conversion. Empty or unreadable values now give an empty string instead of the current time. Community records showed the wrong day for `logged_at`, `added_at` and `removed_at` late in the UTC day; fixed (`tests/dates_test.php`).
- ✅ Success screens say what happens next (`includes/next_steps.php`): application received, draft saved, feedback sent, edits saved, Internet Support and reimbursement requests, with a link to check status.
- ✅ Uploads: the extension has to match the file's detected content (a PNG renamed `.pdf` is refused), names with several dots are accepted, and stored names are `application_<tracking ID>_<field>_<random>` with no applicant name or Member ID (`tests/file_uploader_test.php`).
- ✅ Email a member: `**bold**`, `*italic*`, bullet and numbered lines and `[text](https://…)` links, escaped before any mark is turned into HTML. The text part and the inbox preview line carry no marks. Toolbar buttons type the marks into the box and stay hidden without JavaScript (`tests/member_message_format_test.php`; hand-run `tests/js/email_toolbar_test.js`).
- ✅ Earlier: shared review cards for contests, jury queue design, photo contest tabs, grouped dashboard sidebar.

## Known gaps

| Item | State | Notes |
|---|---|---|
| Retention for drafts and unfinished applications | 🟡 | Built in `includes/retention.php`, off until `privacy.retention_rules` is set after a dry run. Membership applications are never scrubbed. No minimal archive record is defined |

## Not built yet

| Item | State | Notes |
|---|---|---|
| Multi-step forms with progress | ⬜ | Sections show on one page |
| Rating scale and radio fields | ⬜ | Dropdown and checkboxes are available |
| Nested dropdowns (Club → Active Call) | ⬜ | Conditional sections cover only part of this |
| Alert emails by answer | ⬜ | Alert addresses are set per form |
| Review queue filters by answer, saved filters | ⬜ | |
| "File or link" either/or required rule | ⬜ | |
| Custom validation rules on forms | 🟡 | Browser and server errors show per field with a summary. No rules beyond the built-in ones in the builder. Not yet tried with screen readers |
| Malware scan on uploads | ⬜ | Content type and extension are checked; files are not virus-scanned |
| Upload file names | ✅ | Older files keep their names |
| Rate limiting on public actions | 🟡 | Admin sign-in, tracking and Member ID recovery are limited by account and IP; email codes, member emails and the live preview are capped. Member sign-in uses its own per-account lock. Other public actions need a review |
| Unsubscribe link on bulk email | ⬜ | Bulk email goes to members only; check against the privacy policy |
| Inline styles | 🟡 | `style=` attributes moved to `assets/css/utilities.css`, or to `data-css` for values from PHP. 7 `<style>` blocks remain. `style-src` still allows inline (the email previews need it) |
| PHPUnit | ✅ | `tests/phpunit/` covers points, reimbursements, Member ID move, crypto, CSRF and retention |
| Migration runner | ⬜ | Migrations are run by hand |
| `application_files` table | ⬜ | `/file` access and review search still use `LIKE` on JSON answers |
| Encryption key rotation | ⬜ | Rotation must also cover two-factor secrets and recovery codes |
| `public/` web root | ⬜ | Internal folders are blocked by `.htaccess` |

## Needs a person

- Email formatting in Gmail, Outlook and Apple Mail, including dark mode, and a bulk PDF through the real SMTP server.
- Success screens, validation summary and two-factor pages on real devices and with a screen reader.
- Mobile upload and form flows.

## Open decisions

- Should a remembered device skip the two-factor code? It does now.
- Is "dedicated database per form" closed as designed (`forms.schema_json` and JSON answers)?

## Suggested next steps

1. Read a `scrub_pii.php --dry-run` on the live server, then switch on `privacy.retention_rules`.
2. Run the checks that need a person.
3. Give the previews their own policy, then drop `'unsafe-inline'` from `style-src`.
4. Decide on a malware scan.
5. Scope multi-step and nested forms.

**Security:** two-factor sign-in (authenticator app, recovery codes) is required for owners and finance and optional for others. Remember-me is 7 days for owners and finance. Payments, role changes and bulk email ask for the password again after 15 minutes. The Content-Security-Policy mode is set per server (`security.csp_mode`); the example configuration ships as `report-only`.
