<?php
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/audit.php';
require_once __DIR__ . '/../includes/mail/ContestMail.php';
require_once __DIR__ . '/ContestClaim.php';

/**
 * Stopping a participant from writing contests, and writing to participants. Who may call what is decided here
 * by the $staff flag: organisers and owners are staff, a juror is not.
 */
class ContestModeration
{
    /** Questions one person can be sent about one contest in a day, so nobody is flooded. */
    public const DAILY_LIMIT = 3;

    private PDO $db;
    /** @var callable(string $to, string $name, string $contest, string $subject, string $message, bool $staff, string $replyTo): bool */
    private $mailer;

    public function __construct(?PDO $db = null, ?callable $mailer = null)
    {
        $this->db = $db ?? DB::getInstance()->getConnection();
        $this->mailer = $mailer ?? [ContestMail::class, 'inquiry'];
    }

    private function q(string $sql, array $args = []): PDOStatement
    {
        $st = $this->db->prepare($sql);
        $st->execute($args);
        return $st;
    }

    /** The block that stops this person in this contest, or null. */
    public function blockFor(array $c, string $key, string $username): ?array
    {
        if (($c['type'] ?? '') === 'photo') return null;
        return $this->q('SELECT * FROM contest_blocks WHERE lifted_at IS NULL AND (member_id = ? OR username = ?)
                          AND (contest_id = ? OR (contest_id IS NULL AND ? > created_at)) ORDER BY contest_id IS NULL DESC LIMIT 1',
            [$key, str_replace('_', ' ', $username), $c['id'], $c['ends_at']])->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Everyone stopped in this contest, newest first. */
    public function blocked(array $c): array
    {
        return $this->q('SELECT * FROM contest_blocks WHERE lifted_at IS NULL AND (contest_id = ? OR (contest_id IS NULL AND ? > created_at))
                          ORDER BY id DESC', [$c['id'], $c['ends_at']])->fetchAll(PDO::FETCH_ASSOC);
    }

    private function participant(array $c, string $key): array
    {
        $p = $this->q('SELECT * FROM contest_participants WHERE contest_id = ? AND member_id = ?', [$c['id'], $key])->fetch(PDO::FETCH_ASSOC);
        if (!$p) throw new InvalidArgumentException('That person has not joined this contest.');
        return $p;
    }

    private function published(array $c): bool
    {
        return (bool) $this->q('SELECT COUNT(*) FROM contest_winners WHERE contest_id = ?', [$c['id']])->fetchColumn();
    }

    /** $everywhere (staff only) covers every writing contest, this one included. */
    public function block(array $c, string $key, $reason, bool $everywhere, string $by, bool $staff): void
    {
        $p = $this->participant($c, $key);
        $why = mb_substr(trim((string) $reason), 0, 500);
        if ($why === '') throw new InvalidArgumentException('Give a reason. Only organisers and the jury can see it.');
        if ($everywhere && !$staff) throw new InvalidArgumentException('Only organisers can stop someone in every contest.');
        if ($this->published($c)) throw new InvalidArgumentException('Results are published, so participants can no longer be disallowed here.');
        $now = $this->blockFor($c, $key, $p['username']);
        if ($now && !($everywhere && $now['contest_id'] !== null)) throw new InvalidArgumentException($p['username'] . ' is already disallowed.');
        $this->q('INSERT INTO contest_blocks (contest_id, member_id, username, reason, blocked_by, created_at) VALUES (?,?,?,?,?,?)',
            [$everywhere ? null : $c['id'], $key, str_replace('_', ' ', $p['username']), $why, $by, gmdate('Y-m-d H:i:s')]);
        AuditLog::activity('contest.participant_blocked', $c['slug'], $p['username'] . ($everywhere ? ' (all writing contests)' : '') . ': ' . $why, $by);
    }

    /** Staff can lift any block. A juror can lift only one that a juror placed on this contest. */
    public function lift(array $c, int $blockId, string $by, bool $staff): void
    {
        $b = null;
        foreach ($this->blocked($c) as $row) if ((int) $row['id'] === $blockId) $b = $row;
        if (!$b) throw new InvalidArgumentException('That block no longer exists.');
        if (!$staff && ($b['contest_id'] === null || strncmp($b['blocked_by'], 'jury:', 5) !== 0)) {
            throw new InvalidArgumentException('An organiser disallowed this person, so only an organiser can allow them again.');
        }
        if ($this->published($c)) throw new InvalidArgumentException('Results are published, so this can no longer change here.');
        $this->q('UPDATE contest_blocks SET lifted_at = ?, lifted_by = ? WHERE id = ?', [gmdate('Y-m-d H:i:s'), $by, $blockId]);
        AuditLog::activity('contest.participant_allowed', $c['slug'], $b['username'], $by);
    }

    public function messages(array $c, string $key): array
    {
        return $this->q('SELECT * FROM contest_messages WHERE contest_id = ? AND member_id = ? ORDER BY id DESC', [$c['id'], $key])->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Emails a participant. The sender never sees the address. Recorded only when the mail went out. */
    public function send(array $c, string $key, $subject, $message, string $by, bool $staff, string $replyTo = ''): void
    {
        $p = $this->participant($c, $key);
        $subject = mb_substr(trim(preg_replace('/\s+/u', ' ', (string) $subject)), 0, 150);
        $message = mb_substr(trim((string) $message), 0, 4000);
        if ($subject === '' || $message === '') throw new InvalidArgumentException('Enter a subject and a message.');
        $today = $this->q('SELECT COUNT(*) FROM contest_messages WHERE contest_id = ? AND member_id = ? AND created_at > ?',
            [$c['id'], $key, gmdate('Y-m-d H:i:s', time() - 86400)])->fetchColumn();
        if ($today >= self::DAILY_LIMIT) throw new InvalidArgumentException('This person has already been sent ' . self::DAILY_LIMIT . ' messages in the last day.');
        $to = (new ContestClaim())->emailFor($p);
        if ($to === '') throw new InvalidArgumentException('Engage has no email address for ' . $p['username'] . '. Use their talk page instead.');
        if (!($this->mailer)($to, $p['username'], $c['name'], $subject, $message, $staff, $replyTo)) {
            throw new InvalidArgumentException('The email could not be sent. Please try again later.');
        }
        $this->q('INSERT INTO contest_messages (contest_id, member_id, subject, body, sent_by, created_at) VALUES (?,?,?,?,?,?)',
            [$c['id'], $key, $subject, $message, $by, gmdate('Y-m-d H:i:s')]);
        AuditLog::activity('contest.participant_emailed', $c['slug'], $p['username'] . ': ' . $subject, $by);
    }
}
