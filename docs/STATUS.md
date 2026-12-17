# DCW Engage Project Status

**Last updated:** 17 December 2026  
**Environment:** Production (`engage.dcwwiki.org`) and local/staging development  
**Stack:** Custom PHP, MariaDB/MySQL, Apache/LiteSpeed, GitHub Actions CI/CD

## Overview

DCW Engage is the member, program, and operations portal for Deoband Community Wikimedia (DCW). It supports member onboarding and profiles, public program applications and reviews, points and goodies workflows, reimbursements and internet support, asset tracking, event/member cards, certificates, and automated background maintenance.

## Current Status by Area

### Core Platform, Auth, and Security
* **Authentication and sessions:** Member and admin login flows, password reset, email verification OTP (`EmailVerificationModel.php`), invite acceptance, and persistent remember-me tokens (`2026_12_06_remember_tokens.sql`, `includes/remember.php`).
* **Access control and privacy:** Role checks (`includes/require_role.php`), CSRF protection (`includes/csrf.php`), audit logging (`includes/audit.php`), app logging (`includes/app_log.php`), and PII/feedback scrubbing jobs (`cron/scrub_pii.php`, `cron/scrub_feedback.php`).
* **Database and migrations:** Base schema in `database.sql` with all migrations in `migrations/` applied, including Unicode collation updates (`2026_11_02_collation_unicode_ci.sql`), review index additions (`2026_11_13_review_indexes.sql`), application history (`2026-12-02_application_history.sql`), and remember tokens (`2026_12_06_remember_tokens.sql`).

### Members, Applications, and Community Records
* **Member portal and directory:** Member dashboards, profiles, member cards (`MemberCardModel.php`, `views/member/card_pdf.php`), public directory support (`PublicDirectoryModel.php`, `PublicDirectoryCache.php`), and member support tickets (`MemberTicketModel.php`).
* **Applications and awards:** Form builder and renderer (`views/admin/builder.php`, `views/forms/renderer.php`, `assets/js/builder.js`), application review (`views/admin/application_review.php`), application history (`2026-12-02_application_history.sql`), scholarship letters (`ScholarshipLetterModel.php`), award confirmations (`AwardConfirmationModel.php`), and Train-a-Wikipedian graduate tracking (`2026_10_27_taw_graduate.sql`).
* **Community records and gadgets:** Community records management (`CommunityRecordsModel.php`) and member gadgets (`views/member/gadgets.php`).

### Points, Goodies, and Contests
* **Points and claims:** Point tracking and claim workflows (`PointsModel.php`, `PointClaimModel.php`, `includes/points_ui.php`, `includes/points_claim_ui.php`).
* **Goodies and swag fulfillment:** Goodies catalog, cart, claims, stock, images, and dispatch/swag tracking (`migrations/2026_11_goodies_cart.sql`, `migrations/2026_11_goodies_claims.sql`, `migrations/2026_11_goodies_dispatch.sql`, `migrations/2026_11_04_swag_dispatch.sql`, `migrations/2026_11_05_goodies_images.sql`, `migrations/2026_11_05_goodies_stock.sql`, `views/admin/goodies.php`, `views/member/goodies.php`).
* **Contests and Wikimedia sync:** Edit and photo contests (`ContestModel.php`, `PhotoContestModel.php`, `ContestRewardModel.php`), OAuth contest helpers (`includes/wm_oauth.php`), and scheduled syncs (`cron/fetch_contests.php`, `cron/fetch_wiki_activity.php`).

### Finance, Reimbursements, and Assets
* **Reimbursements and internet support:** Reimbursement queues, receipts, extras, and info-request status updates (`ReimbursementModel.php`, `2026_09_27_reimbursements.sql`, `2026_10_21_reimbursement_extras.sql`, `2026-11-26_reimbursement_info_requested_status.sql`, `InternetSupportModel.php`, `views/finance/queue.php`).
* **Assets and event cards:** Asset registry, agreements, reports, exports, and daily asset cron (`AssetModel.php`, `includes/asset_agreement.php`, `cron/asset_daily.php`, `views/admin/assets.php`), alongside event card generation and verification (`EventCardModel.php`, `views/event_card_check.php`).

### Messaging, CLI Utilities, and Automation
* **Email notifications:** Dedicated mailers under `includes/mail/` (`ApplicationMail.php`, `AssetMail.php`, `CoreMail.php`, `InternetSupportMail.php`, `MemberMessageMail.php`, `MemberSupportMail.php`, `OrganizerAccountMail.php`, `PointsMail.php`, `ReimbursementMail.php`, `feedback_mailer.php`, `membership_mailer.php`).
* **CLI maintenance scripts (`bin/`):** `backfill_applicant_names.php`, `backfill_tracking_ids.php`, `create_admin.php`, `expire_info_requests.php`, and `purge_receipts.php`.
* **CI/CD:** Repository workflows in `.github/workflows/verify.yml` and `.github/workflows/deploy.yml`.

## Recent Changes (Late September to December 2026)

* Added reimbursement workflows, extras, and the `info_requested` status (`2026_09_27_reimbursements.sql` through `2026-11-26_reimbursement_info_requested_status.sql`).
* Expanded member, admin, finance, and support subsystems (late October 2026 migrations covering members, cards, support, internet support, tech issues, scholarship letters, and awards).
* Rolled out goodies cart, claims, stock, image handling, and dispatch/swag tracking in November 2026.
* Added `2026-12-02_application_history.sql` and `2026_12_06_remember_tokens.sql` in early December 2026, with all schema migrations applied.
