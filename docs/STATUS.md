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
| Membership | ✅ | Join and renew for four chapters, scoped review, Member IDs, cards with QR and PDF |
| Member portal | ✅ | Sign-in and recovery, dashboard, profile, Wikimedia activity, applications, certificates (needs configuration) |
| Points and goodies | ✅ | Claims, awards with second review, catalogue, cart, stock, fulfilment |
| Internet Support | ✅ | Eligibility, review, recharge, receipts |
| Reimbursements | ✅ | Itemised claims, review, payment, receipt PDFs |
| Gadgets | ✅ | Inventory, borrowing, reports, recalls, pickup, defaults |
| Contests | ✅ | Writing contests with jury, leaderboard and rewards; photo contests with Commons import and jury rounds |
| Events and records | ✅ | Event cards, Conversation Hour attendance, technical contributors |
| Support | ✅ | Member conversations, email a member, problem reports, diagnostics |
| Team and audit | ✅ | Invitations, multiple roles, chapter scoping, audit log, chapter themes |
| Scheduled jobs | ✅ | Data scrubbing, contest and activity fetching, gadget reminders, reimbursement and receipt clean-up |

## Recent interface improvements

- ✅ Review cards shared by the public and admin contest pages (`includes/contest_review.php`); organisers can change decisions, jurors cannot.
- ✅ New jury queue design with progress bar and status filter.
- ✅ One admin contest list with "+ New contest".
- ✅ Grouped dashboard sidebar, distinct icons and a "Needs action" list.
- ✅ Photo contest admin in tabs (Overview, Images, Jury rounds, Rewards, Results).
- ✅ New public contest cards and photo contest page.
- ✅ Wikitext in contest rules, and clickable bare URLs (also affects form descriptions).
- ✅ Compact sidebar, wider dashboard and full-width form rows.

## To verify

- [ ] Save on each photo contest tab and confirm the tab is kept
- [ ] Accept and reject as organiser and as juror
- [ ] Vote and rank in a photo contest
- [ ] Dashboard and contest pages on desktop and mobile
- [ ] Email delivery on production, end to end

## Not built yet

| Item | State | Notes |
|---|---|---|
| Multi-step forms with progress | ⬜ | Sections show on one page |
| Rating scale and radio fields | ⬜ | Dropdown and checkboxes are available |
| Nested dropdowns (Club → Active Call) | ⬜ | Conditional sections cover only part of this |
| Custom inline validation on forms | 🟡 | No dedicated client-side validation layer |
| Malware scan on uploads | ⬜ | Uploads are not virus-scanned |
| Rate limiting on public actions | 🟡 | Email codes are limited; other public actions need an audit |
| Accessibility pass | ⬜ | |
| Consistent styling across all staff pages | 🟡 | Contest pages and dashboard done first |

## Suggested next steps

1. Deploy the interface changes, then work through "To verify".
2. Apply the same buttons, inputs, cards and headers to the remaining staff pages.
3. Scope multi-step and nested forms.
4. Audit upload safety and rate limiting.
