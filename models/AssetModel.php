<?php
/**
 * DCW Engage - gadgets (assets): inventory, loans, borrowing eligibility.
 *
 * Phase 1: inventory, issue (handover), member acknowledgement, return, public register.
 * Tables for requests, reports, reminders and recalls already exist (assets_tables.sql) and are used from Phase 2.
 *
 * Rules this class enforces:
 *  - A gadget is on at most one open loan, and a member holds at most one gadget. Both are enforced by unique
 *    keys (asset_loans.open_asset_id / open_member_id), so a double click or two staff at once cannot break them.
 *  - A loan to a MEMBER starts as "Awaiting acknowledgement" and becomes Active only when the member accepts the
 *    loan agreement in their dashboard. A loan to a TEAM account is Active at once.
 *  - Issuing locks the gadget row. Retiring a gadget hides it from the public register.
 *  - The owner exemption (no quarterly report) is worked out live from roles: holderIsExempt().
 *  - Every change writes asset_events (append-only) and, for staff actions, the audit log.
 *
 * Borrowing eligibility (memberEligibility) is the first of: technical contributor, attended all of the last
 * sessions of the Conversation Hour (CommunityRecordsModel::eligibilityFor, the same rule as internet support),
 * or "shown as current" on the public members list (PublicDirectoryModel). A struck-off member never qualifies.
 */
require_once __DIR__ . '/../includes/app_log.php';
require_once __DIR__ . '/../includes/audit.php';
require_once __DIR__ . '/../includes/asset_agreement.php';
require_once __DIR__ . '/AssetImages.php';
require_once __DIR__ . '/MemberStrikeModel.php';
require_once __DIR__ . '/MemberMessageModel.php';
require_once __DIR__ . '/CommunityRecordsModel.php';
require_once __DIR__ . '/PublicDirectoryModel.php';

class AssetModel
{
    /** Gadget types: label, tag code, whether shipping a return is allowed. Laptops never ship. */
    public const TYPES = [
        'laptop'    => ['label' => 'Laptop',     'code' => 'LAP', 'ship' => false],
        'camera'    => ['label' => 'Camera',     'code' => 'CAM', 'ship' => false],
        'phone'     => ['label' => 'Phone',      'code' => 'PHN', 'ship' => false],
        'tablet'    => ['label' => 'Tablet',     'code' => 'TAB', 'ship' => false],
        'audio'     => ['label' => 'Audio gear', 'code' => 'AUD', 'ship' => false],
        'accessory' => ['label' => 'Accessory',  'code' => 'ACC', 'ship' => false],
        'other'     => ['label' => 'Other',      'code' => 'OTH', 'ship' => false],
    ];
    public const CONDITIONS = ['New', 'Good', 'Fair', 'Needs repair', 'Damaged'];
    public const STATUSES   = ['In stock', 'Reserved', 'Issued', 'Return requested', 'Under repair', 'Retired', 'Lost'];

    /** Status changes staff may make by hand (a gadget on loan must be received first). */
    private const MOVES = [
        'In stock'     => ['Under repair', 'Retired', 'Lost'],
        'Under repair' => ['In stock', 'Retired', 'Lost'],
        'Retired'      => ['In stock'],
        'Lost'         => ['In stock'],
    ];

    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? DB::getInstance()->getConnection();
    }

    public static function typeLabel(string $type): string
    {
        return self::TYPES[$type]['label'] ?? ucfirst($type);
    }

    public static function allowsShipping(string $type): bool
    {
        return !empty(self::TYPES[$type]['ship']);
    }

    private function today(): string
    {
        return (new DateTimeImmutable('today', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
    }

    // ---- Reading -------------------------------------------------------------------------------

    private function hydrate(?array $r): ?array
    {
        if (!$r) return null;
        $r['images'] = AssetImages::decode($r['images_json'] ?? null);
        return $r;
    }

    public function get(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM assets WHERE id = :id');
        $st->execute([':id' => $id]);
        return $this->hydrate($st->fetch(PDO::FETCH_ASSOC) ?: null);
    }

    /**
     * Inventory list. Filters: status, type, visibility, q (tag, make/model or serial number).
     * Each row also carries the open loan (loan_id, holder_type, holder_member_id, holder_email, loan_status)
     * and 'holder_name' for a member holder.
     */
    public function listAssets(array $f = []): array
    {
        $sql = 'SELECT a.*, l.id AS loan_id, l.holder_type, l.holder_member_id, l.holder_email, l.status AS loan_status
                  FROM assets a LEFT JOIN asset_loans l ON l.open_asset_id = a.id WHERE 1=1';
        $args = [];
        if (!empty($f['status']) && in_array($f['status'], self::STATUSES, true)) { $sql .= ' AND a.status = :s'; $args[':s'] = $f['status']; }
        if (!empty($f['type']) && isset(self::TYPES[$f['type']])) { $sql .= ' AND a.type = :t'; $args[':t'] = $f['type']; }
        if (!empty($f['visibility']) && in_array($f['visibility'], ['public', 'hidden'], true)) { $sql .= ' AND a.visibility = :v'; $args[':v'] = $f['visibility']; }
        $q = trim((string) ($f['q'] ?? ''));
        if ($q !== '') {
            $like = '%' . addcslashes($q, '\\%_') . '%';
            $sql .= ' AND (a.tag LIKE :q1 OR a.make_model LIKE :q2 OR a.serial_no LIKE :q3)';
            $args[':q1'] = $args[':q2'] = $args[':q3'] = $like;
        }
        $st = $this->pdo->prepare($sql . ' ORDER BY a.type, a.tag LIMIT 500');
        $st->execute($args);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $names = $this->memberNames(array_filter(array_column($rows, 'holder_member_id')));
        foreach ($rows as &$r) {
            $r['images'] = AssetImages::decode($r['images_json'] ?? null);
            $r['holder_name'] = $r['holder_member_id'] ? ($names[$r['holder_member_id']] ?? '') : '';
        }
        unset($r);
        return $rows;
    }

    /** Count of gadgets per status. */
    public function statusCounts(): array
    {
        $out = array_fill_keys(self::STATUSES, 0);
        foreach ($this->pdo->query('SELECT status, COUNT(*) AS n FROM assets GROUP BY status')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[$r['status']] = (int) $r['n'];
        }
        return $out;
    }

    public function awaitingAckCount(): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM asset_loans WHERE status = 'Awaiting acknowledgement'")->fetchColumn();
    }

    public function openLoanCount(): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM asset_loans WHERE status <> 'Returned'")->fetchColumn();
    }

    /** [MEMBER ID => full name], the Generic Community row first. */
    private function memberNames(array $ids): array
    {
        $ids = array_values(array_unique(array_map('strval', $ids)));
        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $st = $this->pdo->prepare("SELECT member_id, full_name FROM members WHERE member_id IN ($in) ORDER BY (chapter = 'generic') DESC, id ASC");
            $st->execute($chunk);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (!isset($out[$r['member_id']])) $out[$r['member_id']] = (string) $r['full_name'];
            }
        }
        return $out;
    }

    public function events(int $assetId, int $limit = 100): array
    {
        $st = $this->pdo->prepare('SELECT event, detail, actor, created_at FROM asset_events WHERE asset_id = :a ORDER BY id DESC LIMIT ' . max(1, $limit));
        $st->execute([':a' => $assetId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** What the public register may show, and nothing else. Public, and not Retired or Lost. */
    public function publicList(): array
    {
        $rows = $this->pdo->query(
            "SELECT tag, type, make_model, acquired_on, status, images_json FROM assets
              WHERE visibility = 'public' AND status NOT IN ('Retired','Lost') ORDER BY type, tag"
        )->fetchAll(PDO::FETCH_ASSOC);
        return array_map([$this, 'publicRow'], $rows);
    }

    public function publicOne(string $tag): ?array
    {
        $st = $this->pdo->prepare(
            "SELECT tag, type, make_model, acquired_on, status, images_json FROM assets
              WHERE tag = :t AND visibility = 'public' AND status NOT IN ('Retired','Lost')"
        );
        $st->execute([':t' => $tag]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? $this->publicRow($r) : null;
    }

    private function publicRow(array $r): array
    {
        $imgs = AssetImages::decode($r['images_json'] ?? null);
        return [
            'tag' => (string) $r['tag'], 'type' => (string) $r['type'], 'type_label' => self::typeLabel((string) $r['type']),
            'name' => (string) $r['make_model'], 'year' => $r['acquired_on'] ? substr((string) $r['acquired_on'], 0, 4) : '',
            'available' => $r['status'] === 'In stock',
            'images' => $imgs, 'cover' => $imgs[0]['file'] ?? '',
        ];
    }

    // ---- Adding and editing ----------------------------------------------------------------------

    /** Checks the details form. Returns the clean fields, or ['error' => ...]. */
    private function cleanAsset(array $in, bool $withType): array
    {
        $out = [];
        if ($withType) {
            $type = (string) ($in['type'] ?? '');
            if (!isset(self::TYPES[$type])) return ['error' => 'Choose the type of gadget.'];
            $out['type'] = $type;
        }
        $mm = trim((string) preg_replace('/\s+/u', ' ', (string) ($in['make_model'] ?? '')));
        if ($mm === '' || mb_strlen($mm) > 160) return ['error' => 'Enter the make and model (up to 160 characters).'];
        $out['make_model'] = $mm;

        $sn = trim((string) ($in['serial_no'] ?? ''));
        if (mb_strlen($sn) > 120) return ['error' => 'The serial number is too long.'];
        $out['serial_no'] = $sn !== '' ? $sn : null;

        $ao = trim((string) ($in['acquired_on'] ?? ''));
        if ($ao !== '') {
            $d = DateTimeImmutable::createFromFormat('!Y-m-d', $ao);
            if (!$d || $d->format('Y-m-d') !== $ao) return ['error' => 'Enter a valid date acquired.'];
        }
        $out['acquired_on'] = $ao !== '' ? $ao : null;

        $cost = str_replace([',', ' '], '', trim((string) ($in['cost'] ?? '')));
        if ($cost !== '') {
            if (!preg_match('/^\d{1,8}(\.\d{1,2})?$/', $cost)) return ['error' => 'Enter the cost in rupees, for example 45000.'];
            $out['cost_paise'] = (int) round(((float) $cost) * 100);
        } else {
            $out['cost_paise'] = null;
        }

        foreach (['funding' => 160, 'notes' => 1000] as $k => $max) {
            $v = trim((string) ($in[$k] ?? ''));
            if (mb_strlen($v) > $max) return ['error' => ucfirst($k) . ' is too long (up to ' . $max . ' characters).'];
            $out[$k] = $v !== '' ? $v : null;
        }

        $cond = (string) ($in['condition_now'] ?? 'Good');
        if (!in_array($cond, self::CONDITIONS, true)) return ['error' => 'Choose a condition.'];
        $out['condition_now'] = $cond;

        $out['visibility'] = (($in['visibility'] ?? 'hidden') === 'public') ? 'public' : 'hidden';
        return $out;
    }

    private function nextTag(string $type): string
    {
        $prefix = 'DCW-' . self::TYPES[$type]['code'] . '-';
        $st = $this->pdo->prepare('SELECT tag FROM assets WHERE tag LIKE :p');
        $st->execute([':p' => $prefix . '%']);
        $max = 0;
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $t) {
            if (preg_match('/-(\d+)$/', (string) $t, $m)) $max = max($max, (int) $m[1]);
        }
        return $prefix . str_pad((string) ($max + 1), 3, '0', STR_PAD_LEFT);
    }

    /** @return array{ok:bool, error?:string, id?:int, tag?:string} */
    public function createAsset(array $in, string $actor): array
    {
        $c = $this->cleanAsset($in, true);
        if (isset($c['error'])) return ['ok' => false, 'error' => $c['error']];
        $override = strtoupper(trim((string) ($in['tag_override'] ?? '')));
        if ($override !== '' && !preg_match('/^DCW-[A-Z]{3}-\d{3,5}$/', $override)) {
            return ['ok' => false, 'error' => 'A tag looks like DCW-LAP-008.'];
        }
        for ($try = 0; $try < 5; $try++) {
            $tag = $override !== '' ? $override : $this->nextTag($c['type']);
            try {
                $this->pdo->prepare(
                    'INSERT INTO assets (tag, type, make_model, serial_no, acquired_on, cost_paise, funding, notes, condition_now, visibility, created_by)
                     VALUES (:tag, :type, :mm, :sn, :ao, :cost, :fund, :notes, :cond, :vis, :by)'
                )->execute([
                    ':tag' => $tag, ':type' => $c['type'], ':mm' => $c['make_model'], ':sn' => $c['serial_no'], ':ao' => $c['acquired_on'],
                    ':cost' => $c['cost_paise'], ':fund' => $c['funding'], ':notes' => $c['notes'], ':cond' => $c['condition_now'],
                    ':vis' => $c['visibility'], ':by' => $actor,
                ]);
                $id = (int) $this->pdo->lastInsertId();
                $this->event($id, null, 'added', $c['make_model'], $actor);
                $this->audit($actor, 'assets.add', $tag, $c['make_model']);
                return ['ok' => true, 'id' => $id, 'tag' => $tag];
            } catch (PDOException $e) {
                if (($e->errorInfo[1] ?? 0) !== 1062) throw $e;
                if ($override !== '') return ['ok' => false, 'error' => 'That tag is already used by another gadget.'];
            }
        }
        return ['ok' => false, 'error' => 'Could not make a tag. Please try again.'];
    }

    /** @return array{ok:bool, error?:string} */
    public function updateAsset(int $id, array $in, string $actor): array
    {
        $old = $this->get($id);
        if (!$old) return ['ok' => false, 'error' => 'That gadget no longer exists.'];
        $c = $this->cleanAsset($in, false);
        if (isset($c['error'])) return ['ok' => false, 'error' => $c['error']];
        if (in_array($old['status'], ['Retired', 'Lost'], true)) $c['visibility'] = 'hidden';

        $this->pdo->prepare(
            'UPDATE assets SET make_model = :mm, serial_no = :sn, acquired_on = :ao, cost_paise = :cost, funding = :fund,
                    notes = :notes, condition_now = :cond, visibility = :vis WHERE id = :id'
        )->execute([':mm' => $c['make_model'], ':sn' => $c['serial_no'], ':ao' => $c['acquired_on'], ':cost' => $c['cost_paise'],
                    ':fund' => $c['funding'], ':notes' => $c['notes'], ':cond' => $c['condition_now'], ':vis' => $c['visibility'], ':id' => $id]);

        $changed = [];
        foreach (['make_model' => 'make/model', 'serial_no' => 'serial', 'acquired_on' => 'date acquired', 'cost_paise' => 'cost',
                  'funding' => 'funding', 'notes' => 'notes', 'condition_now' => 'condition', 'visibility' => 'visibility'] as $k => $label) {
            if ((string) ($old[$k] ?? '') !== (string) ($c[$k] ?? '')) $changed[] = $label;
        }
        if ($changed) {
            $detail = 'Changed: ' . implode(', ', $changed)
                    . ((string) $old['condition_now'] !== (string) $c['condition_now'] ? ' (' . $old['condition_now'] . ' to ' . $c['condition_now'] . ')' : '')
                    . ((string) $old['visibility'] !== (string) $c['visibility'] ? ' (now ' . $c['visibility'] . ')' : '');
            $this->event($id, null, 'edited', $detail, $actor);
            $this->audit($actor, 'assets.edit', (string) $old['tag'], $detail);
        }
        return ['ok' => true];
    }

    public function setImages(int $id, array $images, string $actor): void
    {
        $this->pdo->prepare('UPDATE assets SET images_json = :j WHERE id = :id')->execute([':j' => AssetImages::encode($images), ':id' => $id]);
        $this->event($id, null, 'photos', count($images) . ' picture(s)', $actor);
    }

    /** Move a gadget that is not on loan between stock, repair, retired and lost. */
    public function setStatus(int $id, string $to, string $note, string $actor): array
    {
        $this->pdo->beginTransaction();
        try {
            $st = $this->pdo->prepare('SELECT * FROM assets WHERE id = :id FOR UPDATE');
            $st->execute([':id' => $id]);
            $a = $st->fetch(PDO::FETCH_ASSOC);
            if (!$a) { $this->pdo->rollBack(); return ['ok' => false, 'error' => 'That gadget no longer exists.']; }
            if (!in_array($to, self::MOVES[$a['status']] ?? [], true)) {
                $this->pdo->rollBack();
                return ['ok' => false, 'error' => in_array($a['status'], ['Issued', 'Reserved', 'Return requested'], true)
                    ? 'This gadget is on loan or reserved. Record its return first.'
                    : 'That change is not allowed from "' . $a['status'] . '".'];
            }
            $hide = in_array($to, ['Retired', 'Lost'], true);
            $this->pdo->prepare('UPDATE assets SET status = :s' . ($hide ? ", visibility = 'hidden'" : '') . ' WHERE id = :id')
                ->execute([':s' => $to, ':id' => $id]);
            $note = mb_substr(trim($note), 0, 300);
            $this->event($id, null, 'status', $a['status'] . ' to ' . $to . ($note !== '' ? ': ' . $note : ''), $actor);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->log('setStatus failed: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not change the status.'];
        }
        $this->audit($actor, 'assets.status', (string) $a['tag'], $a['status'] . ' -> ' . $to);
        return ['ok' => true];
    }

    // ---- Who may borrow --------------------------------------------------------------------------

    /**
     * Borrowing rules for one Member ID. 'basis' is null when no rule is met. Fails closed: a lookup error
     * leaves 'basis' null and says so in 'reasons'.
     * @return array{basis:?string, struck:bool, holds:bool, reasons:list<string>}
     */
    public function memberEligibility(string $memberId): array
    {
        $mid = strtoupper(trim($memberId));
        $out = ['basis' => null, 'struck' => false, 'holds' => false, 'reasons' => []];

        $out['struck'] = (new MemberStrikeModel($this->pdo))->isStruck($mid);
        $st = $this->pdo->prepare('SELECT 1 FROM asset_loans WHERE open_member_id = :m LIMIT 1');
        $st->execute([':m' => $mid]);
        $out['holds'] = $st->fetchColumn() !== false;
        if ($out['struck']) $out['reasons'][] = 'This member is struck off.';
        if ($out['holds']) $out['reasons'][] = 'This member already holds a gadget (one per member).';

        try {
            $st = $this->pdo->prepare('SELECT wikimedia_username FROM member_profile WHERE member_id = :m AND username_verified_at IS NOT NULL');
            $st->execute([':m' => $mid]);
            $username = (string) ($st->fetchColumn() ?: '');

            $e = (new CommunityRecordsModel($this->pdo))->eligibilityFor($mid, $username);
            if (!empty($e['tech'])) {
                $out['basis'] = 'Technical contributor';
            } elseif (!empty($e['attended_ch'])) {
                $out['basis'] = 'Conversation Hour';
            } elseif ($username !== '') {
                $dir = (new PublicDirectoryModel($this->pdo))->cached();
                $key = trim(str_replace('_', ' ', $username));
                foreach ($dir['current'] as $p) {
                    if ($p['name'] === $key) { $out['basis'] = 'Active member'; break; }
                }
            }
            if ($out['basis'] === null) $out['reasons'][] = 'Not a technical contributor, has not attended the last Conversation Hour sessions, and is not shown as a current member on the public list.';
        } catch (Throwable $e) {
            $this->log('memberEligibility failed: ' . $e->getMessage());
            $out['reasons'][] = 'Eligibility could not be checked right now.';
        }
        return $out;
    }

    // ---- Loans -----------------------------------------------------------------------------------

    public function getLoan(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT l.*, a.tag, a.make_model, a.type FROM asset_loans l JOIN assets a ON a.id = l.asset_id WHERE l.id = :id');
        $st->execute([':id' => $id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** The open loan of a gadget (with 'holder_name' for a member holder), or null. */
    public function openLoan(int $assetId): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM asset_loans WHERE open_asset_id = :a LIMIT 1');
        $st->execute([':a' => $assetId]);
        $l = $st->fetch(PDO::FETCH_ASSOC);
        if (!$l) return null;
        $l['holder_name'] = $l['holder_member_id'] ? ($this->memberNames([$l['holder_member_id']])[$l['holder_member_id']] ?? '') : '';
        $l['exempt'] = $this->holderIsExempt($l);
        return $l;
    }

    /** Every loan of one gadget, newest first. */
    public function loanHistory(int $assetId): array
    {
        $st = $this->pdo->prepare('SELECT * FROM asset_loans WHERE asset_id = :a ORDER BY id DESC');
        $st->execute([':a' => $assetId]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $names = $this->memberNames(array_filter(array_column($rows, 'holder_member_id')));
        foreach ($rows as &$r) $r['holder_name'] = $r['holder_member_id'] ? ($names[$r['holder_member_id']] ?? '') : '';
        unset($r);
        return $rows;
    }

    /** All loans (or only open ones) for the staff "Loans" list. */
    public function loansList(bool $openOnly = true): array
    {
        $sql = 'SELECT l.*, a.tag, a.make_model, a.type FROM asset_loans l JOIN assets a ON a.id = l.asset_id'
             . ($openOnly ? " WHERE l.status <> 'Returned'" : '') . ' ORDER BY l.id DESC LIMIT 500';
        $rows = $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        $names = $this->memberNames(array_filter(array_column($rows, 'holder_member_id')));
        foreach ($rows as &$r) {
            $r['holder_name'] = $r['holder_member_id'] ? ($names[$r['holder_member_id']] ?? '') : '';
            $r['exempt'] = $r['status'] !== 'Returned' && $this->holderIsExempt($r);
        }
        unset($r);
        return $rows;
    }

    /** All loans of one member, newest first. */
    public function loansForMember(string $memberId): array
    {
        $st = $this->pdo->prepare(
            "SELECT l.*, a.tag, a.make_model, a.type FROM asset_loans l JOIN assets a ON a.id = l.asset_id
              WHERE l.holder_type = 'member' AND l.holder_member_id = :m ORDER BY l.id DESC"
        );
        $st->execute([':m' => strtoupper(trim($memberId))]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** True when this email belongs to a team account that holds the owner role (live from the role tables). */
    public function isOwnerEmail(string $email): bool
    {
        $st = $this->pdo->prepare(
            "SELECT 1 FROM admin_users u WHERE LOWER(u.email) = :e
                AND (EXISTS (SELECT 1 FROM admin_user_roles r WHERE r.admin_id = u.id AND r.role = 'owner')
                     OR (u.role = 'owner' AND NOT EXISTS (SELECT 1 FROM admin_user_roles r2 WHERE r2.admin_id = u.id)))
              LIMIT 1"
        );
        $st->execute([':e' => strtolower(trim($email))]);
        return $st->fetchColumn() !== false;
    }

    /**
     * Owner-held gadgets are exempt from quarterly reporting. A team holder is exempt when their account holds
     * the owner role; a member holder is exempt when a team account with the same email holds it.
     * Evaluated live, so a role change takes effect straight away.
     */
    public function holderIsExempt(array $loan): bool
    {
        try {
            if (($loan['holder_type'] ?? '') === 'team') return $this->isOwnerEmail((string) $loan['holder_email']);
            $st = $this->pdo->prepare("SELECT email FROM members WHERE member_id = :m ORDER BY (chapter = 'generic') DESC, id ASC LIMIT 1");
            $st->execute([':m' => (string) ($loan['holder_member_id'] ?? '')]);
            $email = (string) ($st->fetchColumn() ?: '');
            return $email !== '' && $this->isOwnerEmail($email);
        } catch (Throwable $e) {
            $this->log('holderIsExempt failed: ' . $e->getMessage());
            return false;
        }
    }

    /** Team accounts (emails), for the "issue to a team account" list. */
    public function teamEmails(): array
    {
        return $this->pdo->query('SELECT email FROM admin_users ORDER BY email')->fetchAll(PDO::FETCH_COLUMN);
    }

    /**
     * Record a handover. $in: holder_member_id OR holder_email, purpose, due_back_on (optional, default 12 months),
     * condition_at_issue, accessories. A member loan waits for the member's acceptance of the agreement.
     * $override lets staff issue to a member who meets no borrowing rule (struck-off members and members who
     * already hold a gadget are always refused).
     * @return array{ok:bool, error?:string, loan_id?:int, emailed?:?bool}
     */
    public function issue(int $assetId, array $in, string $actor, bool $override = false): array
    {
        $mid = strtoupper(trim((string) ($in['holder_member_id'] ?? '')));
        $email = strtolower(trim((string) ($in['holder_email'] ?? '')));
        if (($mid === '') === ($email === '')) return ['ok' => false, 'error' => 'Choose either a member (Member ID) or a team account, not both.'];

        $purpose = trim((string) ($in['purpose'] ?? ''));
        if ($purpose === '' || mb_strlen($purpose) > 1000) return ['ok' => false, 'error' => 'Say what the gadget is for (up to 1000 characters).'];
        $acc = trim((string) ($in['accessories'] ?? ''));
        if (mb_strlen($acc) > 500) return ['ok' => false, 'error' => 'The accessories list is too long.'];
        $cond = (string) ($in['condition_at_issue'] ?? '');
        if (!in_array($cond, self::CONDITIONS, true)) return ['ok' => false, 'error' => 'Choose the condition at handover.'];

        $today = $this->today();
        $due = trim((string) ($in['due_back_on'] ?? ''));
        if ($due === '') {
            $due = (new DateTimeImmutable($today))->modify('+1 year')->format('Y-m-d');
        } else {
            $d = DateTimeImmutable::createFromFormat('!Y-m-d', $due);
            if (!$d || $d->format('Y-m-d') !== $due || $due < $today) return ['ok' => false, 'error' => 'The return date must be today or later.'];
        }

        $recipient = null;
        if ($mid !== '') {
            $recipient = MemberMessageModel::isMemberId($mid) ? (new MemberMessageModel())->recipientFor($mid) : null;
            if (!$recipient) return ['ok' => false, 'error' => 'No member has that Member ID.'];
            $el = $this->memberEligibility($mid);
            if ($el['struck']) return ['ok' => false, 'error' => 'This member is struck off, so no gadget can be issued.'];
            if ($el['holds']) return ['ok' => false, 'error' => 'This member already holds a gadget. A member can hold one at a time.'];
            if ($el['basis'] === null && !$override) {
                return ['ok' => false, 'error' => 'This member does not meet a borrowing rule. Tick "Issue anyway" if you are sure.'];
            }
        } else {
            $st = $this->pdo->prepare('SELECT 1 FROM admin_users WHERE LOWER(email) = :e');
            $st->execute([':e' => $email]);
            if ($st->fetchColumn() === false) return ['ok' => false, 'error' => 'No team account has that email.'];
        }

        $this->pdo->beginTransaction();
        try {
            $st = $this->pdo->prepare('SELECT * FROM assets WHERE id = :id FOR UPDATE');
            $st->execute([':id' => $assetId]);
            $a = $st->fetch(PDO::FETCH_ASSOC);
            if (!$a) { $this->pdo->rollBack(); return ['ok' => false, 'error' => 'That gadget no longer exists.']; }
            if ($a['status'] !== 'In stock') { $this->pdo->rollBack(); return ['ok' => false, 'error' => 'Only a gadget that is in stock can be issued.']; }

            $isMember = $mid !== '';
            $this->pdo->prepare(
                'INSERT INTO asset_loans (asset_id, holder_type, holder_member_id, holder_email, purpose, status, open_asset_id, open_member_id,
                        issued_on, due_back_on, condition_at_issue, accessories, handover_by, agreement_version, agreement_ack_at)
                 VALUES (:a, :ht, :hm, :he, :p, :s, :oa, :om, :io, :db, :c, :acc, :by, :av, :aa)'
            )->execute([
                ':a' => $assetId, ':ht' => $isMember ? 'member' : 'team', ':hm' => $isMember ? $mid : null, ':he' => $isMember ? null : $email,
                ':p' => $purpose, ':s' => $isMember ? 'Awaiting acknowledgement' : 'Active', ':oa' => $assetId, ':om' => $isMember ? $mid : null,
                ':io' => $today, ':db' => $due, ':c' => $cond, ':acc' => $acc !== '' ? $acc : null, ':by' => $actor,
                ':av' => null, ':aa' => null,
            ]);
            $loanId = (int) $this->pdo->lastInsertId();
            $this->pdo->prepare("UPDATE assets SET status = 'Issued', condition_now = :c WHERE id = :id")->execute([':c' => $cond, ':id' => $assetId]);
            $this->event($assetId, $loanId, 'issued', 'To ' . ($isMember ? $mid : $email) . ($isMember ? ' (awaiting their acceptance)' : ''), $actor);
            $this->pdo->commit();
        } catch (PDOException $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            if (($e->errorInfo[1] ?? 0) === 1062) {
                return ['ok' => false, 'error' => str_contains((string) ($e->errorInfo[2] ?? ''), 'open_member')
                    ? 'This member already holds a gadget.' : 'This gadget is already on loan.'];
            }
            $this->log('issue failed: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not record the handover.'];
        }

        $this->audit($actor, 'assets.issue', (string) $a['tag'], 'To ' . ($mid !== '' ? $mid : $email));
        $emailed = null;
        if ($mid !== '') $emailed = $this->mailMember($mid, 'sendAssetIssued', [(string) $a['tag'], (string) $a['make_model']]);
        return ['ok' => true, 'loan_id' => $loanId, 'emailed' => $emailed];
    }

    /** The member accepts the agreement and confirms the handover. Only their own loan, only once. */
    public function acknowledge(int $loanId, string $memberId): array
    {
        $mid = strtoupper(trim($memberId));
        $st = $this->pdo->prepare(
            "UPDATE asset_loans SET status = 'Active', agreement_version = :v, agreement_ack_at = :n
              WHERE id = :id AND holder_type = 'member' AND holder_member_id = :m AND status = 'Awaiting acknowledgement'"
        );
        $st->execute([':v' => ASSET_AGREEMENT_VERSION, ':n' => gmdate('Y-m-d H:i:s'), ':id' => $loanId, ':m' => $mid]);
        if ($st->rowCount() !== 1) return ['ok' => false, 'error' => 'This loan is not waiting for your confirmation.'];
        $loan = $this->getLoan($loanId);
        if ($loan) $this->event((int) $loan['asset_id'], $loanId, 'acknowledged', 'Agreement v' . ASSET_AGREEMENT_VERSION . ' accepted', $mid);
        return ['ok' => true];
    }

    /**
     * Record the return of a gadget (handed back in person). $in: condition_at_return, outcome (In stock, Under repair
     * or Retired), note. A damaged gadget cannot go straight back to stock.
     */
    public function receive(int $loanId, array $in, string $actor): array
    {
        $cond = (string) ($in['condition_at_return'] ?? '');
        $outcome = (string) ($in['outcome'] ?? '');
        $note = mb_substr(trim((string) ($in['note'] ?? '')), 0, 1000);
        if (!in_array($cond, self::CONDITIONS, true)) return ['ok' => false, 'error' => 'Choose the condition on return.'];
        if (!in_array($outcome, ['In stock', 'Under repair', 'Retired'], true)) return ['ok' => false, 'error' => 'Choose what happens to the gadget next.'];
        if ($outcome === 'In stock' && in_array($cond, ['Needs repair', 'Damaged'], true)) {
            return ['ok' => false, 'error' => 'A gadget that needs repair or is damaged should go to "Under repair" or "Retired", not back to stock.'];
        }

        $this->pdo->beginTransaction();
        try {
            $st = $this->pdo->prepare('SELECT * FROM asset_loans WHERE id = :id FOR UPDATE');
            $st->execute([':id' => $loanId]);
            $l = $st->fetch(PDO::FETCH_ASSOC);
            if (!$l || $l['status'] === 'Returned') { $this->pdo->rollBack(); return ['ok' => false, 'error' => 'That loan is already closed.']; }

            $this->pdo->prepare(
                "UPDATE asset_loans SET status = 'Returned', open_asset_id = NULL, open_member_id = NULL, return_method = 'handover',
                        returned_at = :n, received_by = :by, condition_at_return = :c, return_note = :note WHERE id = :id"
            )->execute([':n' => gmdate('Y-m-d H:i:s'), ':by' => $actor, ':c' => $cond, ':note' => $note !== '' ? $note : null, ':id' => $loanId]);
            $this->pdo->prepare('UPDATE assets SET status = :s, condition_now = :c' . ($outcome === 'Retired' ? ", visibility = 'hidden'" : '') . ' WHERE id = :id')
                ->execute([':s' => $outcome, ':c' => $cond, ':id' => $l['asset_id']]);
            $this->event((int) $l['asset_id'], $loanId, 'received',
                'Condition on return: ' . $cond . ' (at issue: ' . $l['condition_at_issue'] . '). Now: ' . $outcome . ($note !== '' ? '. ' . $note : ''), $actor);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->log('receive failed: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not record the return.'];
        }

        $loan = $this->getLoan($loanId);
        $this->audit($actor, 'assets.receive', (string) ($loan['tag'] ?? ('#' . $loanId)), $cond . ' -> ' . $outcome);
        $emailed = null;
        if ($loan && $loan['holder_type'] === 'member') {
            $emailed = $this->mailMember((string) $loan['holder_member_id'], 'sendAssetReturned', [(string) $loan['tag'], (string) $loan['make_model']]);
        }
        return ['ok' => true, 'emailed' => $emailed];
    }

    // ---- Support -------------------------------------------------------------------------------

    private function event(int $assetId, ?int $loanId, string $event, string $detail, string $actor): void
    {
        try {
            $this->pdo->prepare('INSERT INTO asset_events (asset_id, loan_id, event, detail, actor) VALUES (:a, :l, :e, :d, :w)')
                ->execute([':a' => $assetId, ':l' => $loanId, ':e' => $event, ':d' => mb_substr($detail, 0, 500), ':w' => mb_substr($actor, 0, 255)]);
        } catch (Throwable $e) {
            $this->log('event failed: ' . $e->getMessage());
        }
    }

    private function audit(string $actor, string $action, string $target, string $detail): void
    {
        try {
            AuditLog::activity($action, $target, mb_substr($detail, 0, 500), $actor);
        } catch (Throwable $e) {
            $this->log('audit failed: ' . $e->getMessage());
        }
    }

    /** Email a member through the Mailer facade. The address is looked up here and never shown. Best effort. */
    private function mailMember(string $memberId, string $method, array $args): bool
    {
        try {
            require_once __DIR__ . '/../includes/mailer.php';
            if (!class_exists('Mailer') || !method_exists('Mailer', $method)) return false;
            $st = $this->pdo->prepare("SELECT email, full_name FROM members WHERE member_id = :m ORDER BY (chapter = 'generic') DESC, id ASC LIMIT 1");
            $st->execute([':m' => $memberId]);
            $m = $st->fetch(PDO::FETCH_ASSOC);
            if (!$m || trim((string) $m['email']) === '') return false;
            return (bool) Mailer::$method((string) $m['email'], (string) $m['full_name'], ...$args);
        } catch (Throwable $e) {
            $this->log('email ' . $method . ' failed: ' . $e->getMessage());
            return false;
        }
    }

    private function log(string $message): void
    {
        app_log('AssetModel: ' . $message);
    }
}
