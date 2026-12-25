<?php
/**
 * DCW Engage - contests shown on the home page and the member dashboard.
 *
 * Listed: contests an organiser has opened that have not ended (running or upcoming), then results published in
 * the last CONTEST_RESULTS_DAYS days. Drafts are never listed. Writing and photo contests share one table.
 * Never throws: if the list cannot be read, the section is left out.
 */
require_once __DIR__ . '/app_log.php';
require_once __DIR__ . '/dates.php';

const CONTEST_RESULTS_DAYS = 14;

/**
 * $memberId and $username (a VERIFIED Wikimedia username, or '') mark the contests this member has joined.
 * Each row: id, name, type, url, state (open|upcoming|results), kind, dates, when, joined.
 */
function contest_teasers(PDO $db, string $memberId = '', string $username = '', ?int $now = null): array
{
    $now = $now ?? time();
    $utc = fn(int $t): string => gmdate('Y-m-d H:i:s', $t);
    try {
        $st = $db->prepare("SELECT id, slug, name, type, starts_at, ends_at, wiki_page FROM contests WHERE status = 'open' AND ends_at >= ?");
        $st->execute([$utc($now)]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);

        // Running ones first (closing soonest), then upcoming ones (starting soonest).
        $key = fn(array $c): array => $c['starts_at'] <= $utc($now) ? [0, $c['ends_at']] : [1, $c['starts_at']];
        usort($rows, fn($a, $b) => $key($a) <=> $key($b));
    } catch (Throwable $e) {
        app_log_ignored('contest_teaser.php:live', $e);
        return [];
    }

    // The publish date is the audit log's 'contest.published' entry. A separate try: the list above still shows.
    try {
        $st = $db->prepare("SELECT c.id, c.slug, c.name, c.type, c.starts_at, c.ends_at, c.wiki_page, MAX(a.created_at) AS published_at
              FROM contests c JOIN audit_log a ON a.target = c.slug AND a.action = 'contest.published'
             WHERE c.status = 'closed' AND a.created_at >= ? AND EXISTS (SELECT 1 FROM contest_winners w WHERE w.contest_id = c.id)
             GROUP BY c.id, c.slug, c.name, c.type, c.starts_at, c.ends_at, c.wiki_page
             ORDER BY published_at DESC");
        $st->execute([$utc($now - CONTEST_RESULTS_DAYS * 86400)]);
        $rows = array_merge($rows, $st->fetchAll(PDO::FETCH_ASSOC));
    } catch (Throwable $e) {
        app_log_ignored('contest_teaser.php:results', $e);
    }

    // Joined: under the Member ID, or earlier with Wikimedia sign-in (a wm- key with the same username).
    $joined = [];
    if ($memberId !== '' && $rows) {
        try {
            $name = fn(string $n): string => mb_strtolower(trim(str_replace('_', ' ', $n)));
            $st = $db->prepare('SELECT contest_id, member_id, username FROM contest_participants WHERE contest_id IN ('
                . implode(',', array_fill(0, count($rows), '?')) . ')');
            $st->execute(array_column($rows, 'id'));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) {
                if ((string) $p['member_id'] === $memberId
                    || ($username !== '' && strncmp((string) $p['member_id'], 'wm-', 3) === 0 && $name((string) $p['username']) === $name($username))) {
                    $joined[(int) $p['contest_id']] = true;
                }
            }
        } catch (Throwable $e) {
            app_log_ignored('contest_teaser.php:joined', $e);
        }
    }

    return array_map(function (array $c) use ($now, $utc, $joined): array {
        $results = isset($c['published_at']);
        $state = $results ? 'results' : ($c['starts_at'] <= $utc($now) ? 'open' : 'upcoming');
        return [
            'id'     => (int) $c['id'],
            'name'   => (string) $c['name'],
            'wiki_page' => (string) ($c['wiki_page'] ?? ''),
            'type'   => (string) $c['type'],
            'url'    => '/contests?c=' . rawurlencode((string) $c['slug']),
            'state'  => $state,
            'kind'   => $c['type'] === 'photo' ? 'Photo contest' : 'Writing contest',
            'dates'  => ist_format($c['starts_at']) . ' to ' . ist_format($c['ends_at']),
            'when'   => $results ? 'Results published' : contest_teaser_when($state, (string) ($state === 'open' ? $c['ends_at'] : $c['starts_at']), $now),
            'joined' => isset($joined[(int) $c['id']]),
        ];
    }, $rows);
}

/** "3 days left", "Ends today", "Starts tomorrow", "Starts in 5 days". Calendar days in India time. */
function contest_teaser_when(string $state, string $at, int $now): string
{
    $ist = new DateTimeZone(IST_ZONE);
    $day = fn(DateTimeImmutable $d): DateTimeImmutable => new DateTimeImmutable($d->setTimezone($ist)->format('Y-m-d'), $ist);
    $days = (int) $day(new DateTimeImmutable('@' . $now))->diff($day(new DateTimeImmutable($at, new DateTimeZone('UTC'))))->days;
    if ($state === 'open') return $days === 0 ? 'Ends today' : $days . ($days === 1 ? ' day left' : ' days left');
    return $days === 0 ? 'Starts today' : ($days === 1 ? 'Starts tomorrow' : 'Starts in ' . $days . ' days');
}

/**
 * Leaves out wiki events that are the same thing as a listed contest, so it does not appear twice on the home page.
 * Matched on the contest's event page or its name, ignoring case, spaces and punctuation.
 */
function contest_teaser_without_duplicates(array $events, array $contests): array
{
    $key = fn(string $s): string => preg_replace('/[^\p{L}\p{M}\p{N}]+/u', '', mb_strtolower($s)) ?? '';
    $names = array_filter(array_merge(array_map(fn($c) => $key($c['name']), $contests),
        array_map(fn($c) => $key($c['wiki_page'] ?? ''), $contests)));
    return array_values(array_filter($events, fn($e) => !in_array($key((string) $e['title']), $names, true)));
}
