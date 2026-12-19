# DCW Engage: Status and Working Plan

Living document: what is built, what is in progress and what is left. See [README.md](../README.md) for feature detail and setup.

Last updated: 2026-12-18

Legend: ✅ built · 🟡 partial or waiting · ⬜ not started

"Built" means the code is in the repository. It does not mean every flow has been tested in production.

## Where we are

Engage has grown from a form builder into DCW's operations portal, covering public pages, applications, membership, a member portal, support and finance queues, gadgets, goodies, contests and events. The current focus is making it consistent and easy to use.

## What is built

| Area | State | Includes |
|---|---|---|
| Public site | ✅ | Home, application tracking, member directory and activity, gadget register, membership and event card checks |
| Forms | ✅ | Builder with sections and conditional sections, file upload with drag and drop, email verification, drafts and resume links, deadlines, link-only forms, notification addresses, preview |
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
| Support | ✅ | Member conversations, email a member with preview, bulk email queue (owners), problem reports, diagnostics |
| Team and audit | ✅ | Invitations, multiple roles, chapter scoping, audit log, chapter themes |
| Scheduled jobs | ✅ | Data scrubbing, contest and activity fetching, gadget reminders, reimbursement and receipt clean-up, bulk email sending |

## Recent changes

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
- ✅ Earlier: shared review cards for contests, jury queue design, photo contest tabs, grouped dashboard sidebar.

## Not built yet

| Item | State | Notes |
|---|---|---|
| Multi-step forms with progress | ⬜ | Sections show on one page |
| Rating scale and radio fields | ⬜ | Dropdown and checkboxes are available |
| Nested dropdowns (Club → Active Call) | ⬜ | Conditional sections cover only part of this |
| Custom inline validation on forms | 🟡 | No dedicated client-side validation layer |
| Malware scan on uploads | ⬜ | Uploads are not virus-scanned |
| Rate limiting on public actions | 🟡 | Admin sign-in, application tracking and Member ID recovery are limited in the database by account and by IP, so clearing cookies no longer resets them (`includes/rate_limiter.php`). Email codes are limited, member emails are capped per person per hour, bulk email is throttled. Member sign-in still uses its own per-account lock; other public actions need an audit |
| Unsubscribe link on bulk email | ⬜ | Bulk email goes to members only; check against the privacy policy |
| Wording cleanup | 🟡 | "Kindly" and "Notice:" are removed. Sentence case for headings, buttons and email subjects (several are in Title Case) is still to do |
| Accessibility: markup in individual views | 🟡 | Labels in the page markup are now linked to their fields (`for` and `id`), and captions for groups use `span.lbl` with `aria-labelledby`; `tests/label_lint_test.php` keeps it that way. Still open: `aria-invalid` and an error summary in the markup |
| Enforcing Content-Security-Policy | 🟡 | Inline event handlers are gone (`assets/js/ui.js`, `data-*` attributes). Still blocking enforcement: about 42 inline `<script>` blocks in 29 files, about 408 `style=` attributes and 5 `<style>` blocks in browser pages, and about 64 `.style` assignments in scripts. The header stays Report-Only until those are gone |
| Inline styles in individual views | 🟡 | Shared look is in place; some views still carry their own inline styles (goodies, membership review, member support) |

## Suggested next steps
1. Clean up inline styles view by view, starting with member support. Add `aria-invalid` and an error summary to the markup.
2. Sentence case for headings, buttons and email subjects.
3. Scope multi-step and nested forms.
4. Audit upload safety and rate limiting.
