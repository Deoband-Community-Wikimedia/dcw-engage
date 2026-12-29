<?php
/**
 * DCW Engage - route table and matcher, used by index.php.
 *
 * To add a page, add one line to EXACT (fixed address) or PATTERNS (address with a token or ID). View paths are
 * relative to views/. Roles are NOT checked here: every view does its own sign-in and role check.
 * Anything not listed is treated as a form slug and goes to the form renderer.
 */
class Router
{
    private const EXACT = [
        // --- Public -------------------------------------------------------
        '/'                  => 'home.php',
        '/index.php'         => 'home.php',
        '/unsubscribe'       => 'unsubscribe.php',
        '/csp-report'        => 'csp_report.php',
        '/membership'        => 'membership.php',       // picks the right join or renewal form
        '/members'           => 'members.php',          // public directory, noindex, members can opt out
        '/members/activity'  => 'member_activity.php',
        '/asset_register'    => 'asset_register.php',   // gadget register
        '/track'             => 'track.php',            // status lookup for DCW- IDs; sends RB-/IS- to /member/request
        '/file'              => 'file.php',             // the only way to read uploads; checks who is asking
        // Contests are public to read; adding entries needs "Log in with Wikimedia", not a member login.
        // views/contests/auth.php reads the last part of $route.
        '/contests'          => 'contests.php',
        '/contests/login'    => 'contests/auth.php',
        '/contests/callback' => 'contests/auth.php',
        '/contests/logout'   => 'contests/auth.php',

        // --- Members (their own session, separate from /admin) ------------
        '/member/login'          => 'member/login.php',
        '/member/logout'         => 'member/logout.php',
        '/member/forgot'         => 'member/forgot.php',
        '/member/forgot-id'      => 'member/forgot_id.php',
        '/member/dashboard'      => 'member/dashboard.php',
        '/member/profile'        => 'member/profile.php',
        '/member/goodies'        => 'member/goodies.php',
        '/member/card'           => 'member/card.php',
        '/member/card/pdf'       => 'member/card_pdf.php',
        '/member/certificates'   => 'member/certificates.php',
        '/member/applications'   => 'member/applications.php',
        '/member/support'        => 'member/support.php',   // start an Internet Support or reimbursement request
        '/member/request'        => 'member/request.php',   // follow one (IS-... / RB-...)
        '/member/report-problem' => 'member/report-problem.php',
        '/member/talk'           => 'member/ticket_new.php',
        '/member/talk/ticket'    => 'member/ticket.php',
        '/member/gadgets'        => 'member/gadgets.php',
        '/member/contests'       => 'member/contests.php',  // old address: redirects to /contests

        // --- Staff. Keep these under /admin so Auth::isSafeNext() lets the login redirect bring people back. ---
        '/admin/login'                 => 'admin/login.php',
        '/admin/2fa'                   => 'admin/two_factor.php',
        '/admin/agreement'             => 'admin/agreement.php',       // accepted before anything else under /admin
        '/admin/security'              => 'admin/security.php',
        '/admin/logout'                => 'admin/logout.php',
        '/admin/forgot-password'       => 'admin/forgot_password.php',   // public: the visitor cannot sign in
        '/admin/reset-password'        => 'admin/reset_password.php',
        '/admin/accept-invite'         => 'admin/accept_invite.php',     // public: the invite token authorises it
        '/admin/team'                  => 'admin/team.php',
        '/admin/stats'                 => 'admin/stats.php',
        '/admin/audit'                 => 'admin/audit.php',
        '/admin/dashboard'             => 'admin/dashboard.php',
        '/admin/chapter-themes'        => 'admin/chapter-themes.php',
        '/admin/form_manager'          => 'admin/form_manager.php',
        '/admin/feedback-review'       => 'admin/feedback_review.php',
        '/admin/application-review'    => 'admin/application_review.php',
        '/admin/builder'               => 'admin/builder.php',
        '/admin/preview_form'          => 'admin/preview_form.php',
        '/admin/report-problem'        => 'admin/report-problem.php',
        '/admin/tech-diagnostics'      => 'admin/tech-diagnostics.php',
        '/admin/tech-issues'           => 'admin/tech-issues.php',
        '/admin/public-directory'      => 'admin/public_directory.php',
        '/admin/activity'              => 'admin/activity.php',
        '/admin/assets'                => 'admin/assets.php',
        '/admin/asset-requests'        => 'admin/asset_requests.php',
        '/admin/asset-reports'         => 'admin/asset_reports.php',
        '/admin/asset-export'          => 'admin/asset_export.php',
        '/admin/membership-review'     => 'admin/membership_review.php',
        '/admin/community-records'     => 'admin/community_records.php',
        '/admin/goodies'               => 'admin/goodies.php',
        '/admin/email-member'          => 'admin/email_member.php',
        '/admin/email-bulk'            => 'admin/email_bulk.php',
        '/admin/membership-card'       => 'admin/membership_card.php',
        '/admin/event-cards'           => 'admin/event_cards.php',
        '/admin/member-support'        => 'admin/member_support.php',
        '/admin/photo-contests'        => 'admin/photo_contests.php',
        '/admin/contests'              => 'admin/contests.php',
        '/admin/fund-requests'         => 'admin/fund_requests.php',
        '/admin/reimbursements/review' => 'admin/reimbursement_review.php',
        '/admin/internet-review'       => 'admin/internet_review.php',

        // --- Finance. Deliberately NOT under /admin (see require_role.php). ---
        '/finance'                         => 'finance/queue.php',
        '/finance/closed'                  => 'finance/closed.php',
        '/finance/contest-prizes'          => 'finance/contest_prizes.php',
        '/finance/projects'                => 'finance/projects.php',
        '/finance/projects/view'           => 'finance/project.php',
        // Old addresses: stubs that open the matching tab of queue.php / closed.php.
        '/finance/reimbursements'          => 'finance/reimbursement_queue.php',
        '/finance/reimbursements/paid'     => 'finance/reimbursement_paid.php',
        '/finance/internet-support'        => 'finance/internet_support.php',
        '/finance/internet-support/closed' => 'finance/internet_closed.php',
    ];

    /** regex => [view, name of the global the view reads the captured part from] */
    private const PATTERNS = [
        '#^/member/set-password/([a-f0-9]{64})$#'          => ['member/set_password.php', 'memberSetToken'],
        '#^/asset_register/(DCW-[A-Z]{3}-\d{3,5})$#'       => ['asset_register.php', 'gadgetTag'],
        '#^/card/([a-f0-9]{32})$#'                         => ['card_check.php', 'cardToken'],          // membership card QR
        '#^/event-card/([a-f0-9]{32})$#'                   => ['event_card_check.php', 'eventCardToken'],
        '#^/confirm/([a-f0-9]{64})$#'                      => ['forms/confirm.php', 'confirmToken'],    // award letter link
        '#^/resume/([a-zA-Z0-9_-]+)$#'                     => ['forms/resume.php', 'resumeToken'],
        '#^/finance/reimbursements/receipt/(\d+)$#'        => ['finance/reimbursement_receipt.php', 'reimbursementReceiptId'],
        '#^/finance/internet-support/receipt/(\d+)$#'      => ['finance/internet_receipt.php', 'internetReceiptId'],
        '#^/finance/contest-prizes/receipt/(\d+)$#'        => ['finance/contest_prize_receipt.php', 'contestReceiptId'],
    ];

    /** Captured values that the views expect as integers. */
    private const INTEGERS = ['reimbursementReceiptId', 'internetReceiptId', 'contestReceiptId'];

    /** Old public support addresses => the request type to preselect (null: none). */
    private const LEGACY_SUPPORT = ['/support' => null, '/reimbursement' => 'reimbursement', '/internet-support' => 'internet'];

    /**
     * Where to send an old address, or null if $route is not one. These are 302 while rolling out. A redirect turns
     * a POST into a GET, so no form may post to them.
     */
    public static function redirectFor(string $route, array $query): ?string
    {
        // Coordinators' chapters are now managed on the Team page.
        if ($route === '/admin/membership-access') return '/admin/team';

        if (!array_key_exists($route, self::LEGACY_SUPPORT)) return null;
        unset($query['verify']);
        if (self::LEGACY_SUPPORT[$route] !== null) $query['type'] = self::LEGACY_SUPPORT[$route];
        return '/member/support' . ($query ? '?' . http_build_query($query) : '');
    }

    /** @return array{0: string, 1: array<string, int|string>} view path under views/, and the globals to set */
    public static function match(string $route): array
    {
        if (isset(self::EXACT[$route])) return [self::EXACT[$route], []];

        foreach (self::PATTERNS as $pattern => [$view, $name]) {
            if (!preg_match($pattern, $route, $m)) continue;
            return [$view, [$name => in_array($name, self::INTEGERS, true) ? (int) $m[1] : $m[1]]];
        }

        // Not listed: the path is a form slug (e.g. /scholarship).
        return ['forms/renderer.php', ['formType' => trim($route, '/')]];
    }

    /** Every view the table can point at, for tests. */
    public static function views(): array
    {
        return array_values(array_unique(array_merge(
            array_values(self::EXACT),
            array_column(self::PATTERNS, 0),
            ['forms/renderer.php']
        )));
    }
}
