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
 *    loan agreement in their dashboard. A loan to a TEAM account is Active at once. Staff can remind a member who
 *    has not accepted yet (remindToAcknowledge, or several at once with remindManyToAcknowledge).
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
        'laptop'    => ['label' => 'Laptop',            'code' => 'LAP', 'ship' => false],
        'projector' => ['label' => 'Projector',         'code' => 'PRJ', 'ship' => false],
        'audio'     => ['label' => 'Audio gear',        'code' => 'AUD', 'ship' => false],
        'camera'    => ['label' => 'Camera',            'code' => 'CAM', 'ship' => false],
        'tripod'    => ['label' => 'Tripod/stand',    'code' => 'TRI', 'ship' => false],
        'power'     => ['label' => 'Power/surge guard', 'code' => 'PWR', 'ship' => false],
        'cable'     => ['label' => 'Cable',   'code' => 'CBL', 'ship' => false],
        'other'     => ['label' => 'Other',             'code' => 'OTH', 'ship' => false],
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
            "SELECT a.tag, a.type, a.make_model, a.acquired_on, a.status, a.images_json, l.holder_type, p.wikimedia_username
               FROM assets a
               LEFT JOIN asset_loans l ON l.open_asset_id = a.id
               LEFT JOIN member_profile p ON p.member_id = l.holder_member_id AND p.username_verified_at IS NOT NULL
              WHERE a.visibility = 'public' AND a.status NOT IN ('Retired','Lost') ORDER BY a.type, a.tag"
        )->fetchAll(PDO::FETCH_ASSOC);
        return array_map([$this, 'publicRow'], $rows);
    }

    public function publicOne(string $tag): ?array
    {
        $st = $this->pdo->prepare(
            "SELECT a.tag, a.type, a.make_model, a.acquired_on, a.status, a.images_json, l.holder_type, p.wikimedia_username
               FROM assets a
               LEFT JOIN asset_loans l ON l.open_asset_id = a.id
               LEFT JOIN member_profile p ON p.member_id = l.holder_member_id AND p.username_verified_at IS NOT NULL
              WHERE a.tag = :t AND a.visibility = 'public' AND a.status NOT IN ('Retired','Lost')"
        );
        $st->execute([':t' => $tag]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? $this->publicRow($r) : null;
    }

    /** The public "who has it" line: Wikimedia username only, never a name, email or Member ID. '' when nobody has it. */
    private static function custodianLine(array $r): string
    {
        $type = $r['holder_type'] ?? null;
        if ($type === 'team') return 'Held by DCW Team';
        if ($type !== 'member') return '';
        $username = trim(str_replace('_', ' ', (string) ($r['wikimedia_username'] ?? '')));
        return $username !== '' ? 'Current custodian: ' . $username : 'Held by a member';
    }

    private function publicRow(array $r): array
    {
        $imgs = AssetImages::decode($r['images_json'] ?? null);
        return [
            'tag' => (string) $r['tag'], 'type' => (string) $r['type'], 'type_label' => self::typeLabel((string) $r['type']),
            'name' => (string) $r['make_model'], 'year' => $r['acquired_on'] ? substr((string) $r['acquired_on'], 0, 4) : '',
            'available' => $r['status'] === 'In stock',
            'custodian' => self::custodianLine($r),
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
        $nm = $this->memberNames(array_filter([$l['holder_member_id'], $l['picker_member_id'] ?? null]));
        $l['holder_name'] = $l['holder_member_id'] ? ($nm[$l['holder_member_id']] ?? '') : '';
        $l['picker_name'] = !empty($l['picker_member_id']) ? ($nm[$l['picker_member_id']] ?? '') : '';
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
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $names = $this->memberNames(array_filter(array_column($rows, 'picker_member_id')));
        foreach ($rows as &$r) {
            $r['picker_name'] = $r['picker_member_id'] ? ($names[$r['picker_member_id']] ?? '') : '';
            // The member only ever sees "DCW". Staff identities never leave this class for a member page.
            unset($r['handover_by'], $r['recall_requested_by'], $r['received_by']);
        }
        unset($r);
        return $rows;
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
        // A handover for an approved borrow request: the member was already checked when they asked and when staff approved.
        $reqId = (int) ($in['request_id'] ?? 0);
        if ($reqId > 0) {
            if ($mid === '') return ['ok' => false, 'error' => 'A borrow request is for a member.'];
            $override = true;
        }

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
            $req = null;
            if ($reqId > 0) {   // lock order is always gadget first, then request
                $rs = $this->pdo->prepare('SELECT * FROM asset_requests WHERE id = :id FOR UPDATE');
                $rs->execute([':id' => $reqId]);
                $req = $rs->fetch(PDO::FETCH_ASSOC) ?: null;
                if (!$req || $req['status'] !== 'Approved' || (int) $req['asset_id'] !== $assetId || strtoupper((string) $req['member_id']) !== $mid) {
                    $this->pdo->rollBack();
                    return ['ok' => false, 'error' => 'This handover does not match an approved request for this member.'];
                }
            }
            if ($a['status'] !== 'In stock' && !($req && $a['status'] === 'Reserved')) {
                $this->pdo->rollBack();
                return ['ok' => false, 'error' => $a['status'] === 'Reserved'
                    ? 'This gadget is reserved for a borrow request. Use the handover on that request.'
                    : 'Only a gadget that is in stock can be issued.'];
            }

            $isMember = $mid !== '';
            $this->pdo->prepare(
                'INSERT INTO asset_loans (asset_id, request_id, holder_type, holder_member_id, holder_email, purpose, status, open_asset_id, open_member_id,
                        issued_on, due_back_on, condition_at_issue, accessories, handover_by, agreement_version, agreement_ack_at)
                 VALUES (:a, :rq, :ht, :hm, :he, :p, :s, :oa, :om, :io, :db, :c, :acc, :by, :av, :aa)'
            )->execute([
                ':a' => $assetId, ':rq' => $req ? (int) $req['id'] : null, ':ht' => $isMember ? 'member' : 'team', ':hm' => $isMember ? $mid : null, ':he' => $isMember ? null : $email,
                ':p' => $purpose, ':s' => $isMember ? 'Awaiting acknowledgement' : 'Active', ':oa' => $assetId, ':om' => $isMember ? $mid : null,
                ':io' => $today, ':db' => $due, ':c' => $cond, ':acc' => $acc !== '' ? $acc : null, ':by' => $actor,
                ':av' => null, ':aa' => null,
            ]);
            $loanId = (int) $this->pdo->lastInsertId();
            if ($req) $this->pdo->prepare("UPDATE asset_requests SET status = 'Issued', open_member_id = NULL WHERE id = :id")->execute([':id' => (int) $req['id']]);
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

    // ---- Reminders to accept the agreement ---------------------------------------------------------
    //
    // A member who was handed a gadget but has not accepted the loan agreement can be reminded by staff, one at a
    // time (the gadget page) or several at once (ticked on the Loans list). The reminder email says only "DCW" and
    // never names the staff member. Each reminder is written to asset_events ('ack_reminded', with the staff
    // member as actor, for the audit trail) so the staff pages can show "Last reminded ...". The same member cannot be
    // reminded again within ACK_REMIND_COOLDOWN_HOURS, which also stops a double click from sending two emails.

    public const ACK_REMIND_BULK_MAX       = 25;   // most members one bulk action may remind (each is an email)
    public const ACK_REMIND_COOLDOWN_HOURS = 24;

    /**
     * When each of these loans was last reminded: [loan id => 'Y-m-d H:i:s' (UTC)]. Loans never reminded are absent.
     * @param list<int|string> $loanIds
     * @return array<int,string>
     */
    public function lastAckReminders(array $loanIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $loanIds))));
        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $st = $this->pdo->prepare("SELECT loan_id, MAX(created_at) AS last_at FROM asset_events WHERE event = 'ack_reminded' AND loan_id IN ($in) GROUP BY loan_id");
            $st->execute($chunk);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int) $r['loan_id']] = (string) $r['last_at'];
        }
        return $out;
    }

    /** Remind one member to accept the loan agreement. @return array{ok:bool, error?:string, emailed?:bool} */
    public function remindToAcknowledge(int $loanId, string $actor): array
    {
        $l = $this->getLoan($loanId);
        if (!$l) return ['ok' => false, 'error' => 'That loan no longer exists.'];
        if ($l['holder_type'] !== 'member') return ['ok' => false, 'error' => 'A team account does not need to accept an agreement.'];
        if ($l['status'] !== 'Awaiting acknowledgement') return ['ok' => false, 'error' => 'This loan is not waiting for the member to accept the agreement.'];

        $last = $this->lastAckReminders([$loanId])[$loanId] ?? null;
        if ($last !== null) {
            $since = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->getTimestamp()
                   - (new DateTimeImmutable($last, new DateTimeZone('UTC')))->getTimestamp();
            if ($since < self::ACK_REMIND_COOLDOWN_HOURS * 3600) {
                return ['ok' => false, 'error' => 'The member was already reminded in the last ' . self::ACK_REMIND_COOLDOWN_HOURS . ' hours.'];
            }
        }

        $issued = date('j M Y', strtotime((string) $l['issued_on']));
        $ok = $this->mailMember((string) $l['holder_member_id'], 'sendAssetAckReminder', [(string) $l['tag'], (string) $l['make_model'], $issued]);
        if (!$ok) return ['ok' => false, 'error' => 'The email could not be sent. Please try again later.'];

        $this->event((int) $l['asset_id'], $loanId, 'ack_reminded', 'Reminder to accept the agreement emailed to ' . $l['holder_member_id'], $actor);
        $this->audit($actor, 'assets.remind_ack', (string) $l['tag'], (string) $l['holder_member_id']);
        return ['ok' => true, 'emailed' => true];
    }

    /**
     * Remind several members at once. Loans that cannot be reminded are skipped with a reason.
     * @param list<int> $loanIds
     * @return array{done:int, skipped:list<string>}
     */
    public function remindManyToAcknowledge(array $loanIds, string $actor): array
    {
        $done = 0; $skipped = [];
        foreach (array_slice(array_values(array_unique(array_map('intval', $loanIds))), 0, self::ACK_REMIND_BULK_MAX) as $id) {
            $l = $this->getLoan($id);
            $label = $l ? (string) $l['tag'] : ('Loan #' . $id);
            $r = $this->remindToAcknowledge($id, $actor);
            if ($r['ok']) $done++;
            else $skipped[] = $label . ': ' . $r['error'];
        }
        return ['done' => $done, 'skipped' => $skipped];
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
                "UPDATE asset_loans SET status = 'Returned', open_asset_id = NULL, open_member_id = NULL, return_method = COALESCE(return_method, 'handover'),
                        returned_at = :n, received_by = :by, condition_at_return = :c, return_note = :note WHERE id = :id"
            )->execute([':n' => gmdate('Y-m-d H:i:s'), ':by' => $actor, ':c' => $cond, ':note' => $note !== '' ? $note : null, ':id' => $loanId]);
            $this->pdo->prepare('UPDATE assets SET status = :s, condition_now = :c' . ($outcome === 'Retired' ? ", visibility = 'hidden'" : '') . ' WHERE id = :id')
                ->execute([':s' => $outcome, ':c' => $cond, ':id' => $l['asset_id']]);
            $this->pdo->prepare('DELETE FROM asset_reports WHERE loan_id = :l AND submitted_at IS NULL')->execute([':l' => $loanId]);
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


    // ======================================================================================================
    // Phase 2: borrow requests
    // ======================================================================================================
    //
    // A signed-in member asks for ONE available public gadget. The gadget becomes Reserved at once, so nobody else
    // can ask for it. Staff approve, reject or ask for more information; an approved request is turned into a loan
    // by recording the handover (issue() with request_id). A member can have only one open request
    // (asset_requests.open_member_id is unique). Lock order is always gadget row first, then request row.

    public const REQUEST_OPEN          = ['Pending', 'Needs info', 'Approved'];
    public const APPROVED_HANDOVER_DAYS = 30;   // an approved request with no handover after this long expires
    public const INFO_REPLY_DAYS        = 14;   // a "needs info" request with no reply after this long expires
    public const MAX_LOAN_MONTHS        = 12;

    /** Gadgets a member could ask for: public and in stock. Carries the id (member pages only). */
    public function borrowable(): array
    {
        $rows = $this->pdo->query("SELECT id, tag, type, make_model, acquired_on, status, images_json FROM assets
                                    WHERE visibility = 'public' AND status = 'In stock' ORDER BY type, tag")->fetchAll(PDO::FETCH_ASSOC);
        return array_map(function ($r) { $p = $this->publicRow($r); $p['id'] = (int) $r['id']; return $p; }, $rows);
    }

    public function borrowableByTag(string $tag): ?array
    {
        foreach ($this->borrowable() as $g) if ($g['tag'] === $tag) return $g;
        return null;
    }

    private function newTracking(string $prefix): string
    {
        $chars = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
        $id = $prefix . '-';
        for ($i = 0; $i < 8; $i++) $id .= $chars[random_int(0, strlen($chars) - 1)];
        return $id;
    }

    public function getRequest(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT r.*, a.tag, a.make_model, a.type, a.status AS asset_status FROM asset_requests r JOIN assets a ON a.id = r.asset_id WHERE r.id = :id');
        $st->execute([':id' => $id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if ($r) $r['member_name'] = $this->memberNames([$r['member_id']])[$r['member_id']] ?? '';
        return $r ?: null;
    }

    /** One of a member's own requests, by tracking ID. Never another member's. */
    public function requestForMember(string $tracking, string $memberId): ?array
    {
        $st = $this->pdo->prepare('SELECT id FROM asset_requests WHERE tracking_id = :t AND member_id = :m');
        $st->execute([':t' => $tracking, ':m' => strtoupper(trim($memberId))]);
        $id = $st->fetchColumn();
        return $id ? $this->getRequest((int) $id) : null;
    }

    public function requestsForMember(string $memberId): array
    {
        $st = $this->pdo->prepare('SELECT r.*, a.tag, a.make_model, a.type FROM asset_requests r JOIN assets a ON a.id = r.asset_id WHERE r.member_id = :m ORDER BY r.id DESC');
        $st->execute([':m' => strtoupper(trim($memberId))]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) unset($r['decided_by']);   // staff identity is for staff only
        unset($r);
        return $rows;
    }

    /** The approved request a Reserved gadget is waiting on, with the member's name, or null. */
    public function requestForAsset(int $assetId): ?array
    {
        $st = $this->pdo->prepare("SELECT id FROM asset_requests WHERE asset_id = :a AND status IN ('Pending','Needs info','Approved') ORDER BY id DESC LIMIT 1");
        $st->execute([':a' => $assetId]);
        $id = $st->fetchColumn();
        return $id ? $this->getRequest((int) $id) : null;
    }

    /** The conversation on a request. For a member ($forMember) the reviewer's name or email is removed. */
    public function requestMessages(int $requestId, bool $forMember = false): array
    {
        $st = $this->pdo->prepare('SELECT sender, author, body, created_at FROM asset_request_messages WHERE request_id = :r ORDER BY id');
        $st->execute([':r' => $requestId]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        if ($forMember) foreach ($rows as &$r) unset($r['author']);
        unset($r);
        return $rows;
    }

    /** Staff list. $filter 'open' (default) or 'all'. */
    public function requestsList(string $filter = 'open'): array
    {
        $sql = 'SELECT r.*, a.tag, a.make_model, a.type FROM asset_requests r JOIN assets a ON a.id = r.asset_id'
             . ($filter === 'all' ? '' : " WHERE r.status IN ('Pending','Needs info','Approved')")
             . " ORDER BY (r.status = 'Pending') DESC, r.id DESC LIMIT 300";
        $rows = $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        $names = $this->memberNames(array_column($rows, 'member_id'));
        foreach ($rows as &$r) $r['member_name'] = $names[$r['member_id']] ?? '';
        unset($r);
        return $rows;
    }

    /** Requests waiting for a first decision (staff badge). */
    public function pendingRequestCount(): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM asset_requests WHERE status = 'Pending'")->fetchColumn();
    }

    /**
     * A member asks to borrow a gadget. Everything is checked here, never taken from the browser.
     * $in: purpose, needed_from, expected_return (Y-m-d).
     * @return array{ok:bool, error?:string, tracking_id?:string}
     */
    public function createRequest(string $memberId, int $assetId, array $in): array
    {
        $mid = strtoupper(trim($memberId));
        $purpose = trim((string) ($in['purpose'] ?? ''));
        if ($purpose === '' || mb_strlen($purpose) > 1000) return ['ok' => false, 'error' => 'Say what you will use the gadget for (up to 1000 characters).'];

        $today = $this->today();
        $from = trim((string) ($in['needed_from'] ?? ''));
        $to   = trim((string) ($in['expected_return'] ?? ''));
        $df = DateTimeImmutable::createFromFormat('!Y-m-d', $from);
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $to);
        if (!$df || $df->format('Y-m-d') !== $from || $from < $today) return ['ok' => false, 'error' => 'Choose the date you need it from (today or later).'];
        if (!$dt || $dt->format('Y-m-d') !== $to || $to <= $from) return ['ok' => false, 'error' => 'Choose a return date after the date you need it.'];
        if ($to > $df->modify('+' . self::MAX_LOAN_MONTHS . ' months')->format('Y-m-d')) {
            return ['ok' => false, 'error' => 'A loan can be at most ' . self::MAX_LOAN_MONTHS . ' months. It can be renewed later.'];
        }

        $el = $this->memberEligibility($mid);
        if ($el['struck']) return ['ok' => false, 'error' => 'Gadgets cannot be requested from this account right now. Please talk to DCW Support.'];
        if ($el['holds']) return ['ok' => false, 'error' => 'You already hold a gadget. One gadget at a time.'];
        if ($el['basis'] === null) return ['ok' => false, 'error' => 'You do not meet a borrowing rule yet. ' . implode(' ', $el['reasons'])];

        for ($try = 0; $try < 5; $try++) {
            $tracking = $this->newTracking('AR');
            $this->pdo->beginTransaction();
            try {
                $st = $this->pdo->prepare('SELECT * FROM assets WHERE id = :id FOR UPDATE');
                $st->execute([':id' => $assetId]);
                $a = $st->fetch(PDO::FETCH_ASSOC);
                if (!$a || $a['visibility'] !== 'public' || $a['status'] !== 'In stock') {
                    $this->pdo->rollBack();
                    return ['ok' => false, 'error' => 'Sorry, this gadget is no longer available.'];
                }
                $this->pdo->prepare(
                    "INSERT INTO asset_requests (tracking_id, asset_id, member_id, purpose, needed_from, expected_return, eligibility_basis, status, open_member_id)
                     VALUES (:t, :a, :m, :p, :f, :r, :b, 'Pending', :m2)"
                )->execute([':t' => $tracking, ':a' => $assetId, ':m' => $mid, ':p' => $purpose, ':f' => $from, ':r' => $to, ':b' => $el['basis'], ':m2' => $mid]);
                $this->pdo->prepare("UPDATE assets SET status = 'Reserved' WHERE id = :id")->execute([':id' => $assetId]);
                $this->event($assetId, null, 'requested', $tracking . ' by ' . $mid . ' (' . $el['basis'] . ')', $mid);
                $this->pdo->commit();
                return ['ok' => true, 'tracking_id' => $tracking];
            } catch (PDOException $e) {
                if ($this->pdo->inTransaction()) $this->pdo->rollBack();
                if (($e->errorInfo[1] ?? 0) === 1062) {
                    if (str_contains((string) ($e->errorInfo[2] ?? ''), 'open_member')) return ['ok' => false, 'error' => 'You already have an open request. Cancel it first if you want to ask for a different gadget.'];
                    continue;   // tracking ID clash: try another
                }
                $this->log('createRequest failed: ' . $e->getMessage());
                return ['ok' => false, 'error' => 'Could not save your request. Please try again.'];
            }
        }
        return ['ok' => false, 'error' => 'Could not save your request. Please try again.'];
    }

    /**
     * Close an open request and free the gadget. $to: Cancelled, Rejected or Expired. $onlyMember limits it to that
     * member's own request (null for staff and the daily job). Returns ['ok', 'error'?, 'request'?].
     */
    private function closeRequest(int $reqId, string $to, ?string $onlyMember, ?string $decidedBy, string $note, string $actor): array
    {
        $st = $this->pdo->prepare('SELECT asset_id FROM asset_requests WHERE id = :id');
        $st->execute([':id' => $reqId]);
        $assetId = (int) $st->fetchColumn();
        if ($assetId < 1) return ['ok' => false, 'error' => 'That request no longer exists.'];

        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('SELECT id FROM assets WHERE id = :id FOR UPDATE')->execute([':id' => $assetId]);
            $st = $this->pdo->prepare('SELECT * FROM asset_requests WHERE id = :id FOR UPDATE');
            $st->execute([':id' => $reqId]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
            if (!$r || !in_array($r['status'], self::REQUEST_OPEN, true)) { $this->pdo->rollBack(); return ['ok' => false, 'error' => 'That request is already closed.']; }
            if ($onlyMember !== null && strtoupper((string) $r['member_id']) !== strtoupper($onlyMember)) { $this->pdo->rollBack(); return ['ok' => false, 'error' => 'That request is not yours.']; }

            $this->pdo->prepare('UPDATE asset_requests SET status = :s, open_member_id = NULL, decided_by = :by, decided_at = :at, decision_note = :n WHERE id = :id')
                ->execute([':s' => $to, ':by' => $decidedBy, ':at' => gmdate('Y-m-d H:i:s'), ':n' => $note !== '' ? mb_substr($note, 0, 1000) : null, ':id' => $reqId]);
            $this->pdo->prepare("UPDATE assets SET status = 'In stock' WHERE id = :id AND status = 'Reserved'")->execute([':id' => $assetId]);
            $this->event($assetId, null, 'request_' . strtolower($to), $r['tracking_id'] . ($note !== '' ? ': ' . mb_substr($note, 0, 200) : ''), $actor);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->log('closeRequest failed: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not update the request.'];
        }
        return ['ok' => true, 'request' => $r];
    }

    /** The member withdraws their own open request. */
    public function cancelRequest(int $reqId, string $memberId): array
    {
        $mid = strtoupper(trim($memberId));
        return $this->closeRequest($reqId, 'Cancelled', $mid, null, '', $mid);
    }

    /** The member answers a "needs info" question. The request goes back to Pending. */
    public function memberReply(int $reqId, string $memberId, string $body): array
    {
        $mid = strtoupper(trim($memberId));
        $body = trim($body);
        if ($body === '' || mb_strlen($body) > 1000) return ['ok' => false, 'error' => 'Write your answer (up to 1000 characters).'];
        $st = $this->pdo->prepare("UPDATE asset_requests SET status = 'Pending' WHERE id = :id AND member_id = :m AND status = 'Needs info'");
        $st->execute([':id' => $reqId, ':m' => $mid]);
        if ($st->rowCount() !== 1) return ['ok' => false, 'error' => 'This request is not waiting for an answer from you.'];
        $this->pdo->prepare("INSERT INTO asset_request_messages (request_id, sender, author, body) VALUES (:r, 'member', :a, :b)")->execute([':r' => $reqId, ':a' => $mid, ':b' => $body]);
        return ['ok' => true];
    }

    /**
     * Staff decide on a request: 'approve', 'reject' (note required) or 'info' (note = the question, required).
     * Nobody decides their own request. The member is emailed (the email never contains the note; they read it signed in).
     * Approving checks the borrowing rules again; $override lets staff approve anyway.
     */
    public function staffDecide(int $reqId, string $decision, string $note, string $actor, bool $override = false): array
    {
        $req = $this->getRequest($reqId);
        if (!$req) return ['ok' => false, 'error' => 'That request no longer exists.'];
        if (!in_array($req['status'], ['Pending', 'Needs info'], true)) return ['ok' => false, 'error' => 'That request is already ' . strtolower($req['status']) . '.'];
        $note = trim($note);

        $st = $this->pdo->prepare('SELECT 1 FROM members WHERE member_id = :m AND LOWER(email) = :e LIMIT 1');
        $st->execute([':m' => $req['member_id'], ':e' => strtolower(trim($actor))]);
        if ($st->fetchColumn() !== false) return ['ok' => false, 'error' => 'You cannot decide your own request. Ask another reviewer.'];

        $mid = (string) $req['member_id'];
        if ($decision === 'approve') {
            $el = $this->memberEligibility($mid);
            if ($el['struck']) return ['ok' => false, 'error' => 'This member is struck off, so the request cannot be approved.'];
            if ($el['basis'] === null && !$override) return ['ok' => false, 'error' => 'This member no longer meets a borrowing rule. Tick "Approve anyway" if you are sure.'];
            $u = $this->pdo->prepare("UPDATE asset_requests SET status = 'Approved', decided_by = :by, decided_at = :at, decision_note = :n WHERE id = :id AND status IN ('Pending','Needs info')");
            $u->execute([':by' => $actor, ':at' => gmdate('Y-m-d H:i:s'), ':n' => $note !== '' ? mb_substr($note, 0, 1000) : null, ':id' => $reqId]);
            if ($u->rowCount() !== 1) return ['ok' => false, 'error' => 'That request was just decided by someone else.'];
            $this->event((int) $req['asset_id'], null, 'request_approved', $req['tracking_id'], $actor);
            $kind = 'approved';
        } elseif ($decision === 'reject') {
            if ($note === '') return ['ok' => false, 'error' => 'Give a reason. The member reads it.'];
            $r = $this->closeRequest($reqId, 'Rejected', null, $actor, $note, $actor);
            if (!$r['ok']) return $r;
            $kind = 'rejected';
        } elseif ($decision === 'info') {
            if ($note === '' || mb_strlen($note) > 1000) return ['ok' => false, 'error' => 'Write the question for the member (up to 1000 characters).'];
            $u = $this->pdo->prepare("UPDATE asset_requests SET status = 'Needs info' WHERE id = :id AND status IN ('Pending','Needs info')");
            $u->execute([':id' => $reqId]);
            if ($u->rowCount() < 1) $this->pdo->prepare("UPDATE asset_requests SET updated_at = :n WHERE id = :id")->execute([':n' => gmdate('Y-m-d H:i:s'), ':id' => $reqId]);
            $this->pdo->prepare("INSERT INTO asset_request_messages (request_id, sender, author, body) VALUES (:r, 'reviewer', :a, :b)")->execute([':r' => $reqId, ':a' => $actor, ':b' => $note]);
            $this->event((int) $req['asset_id'], null, 'request_info', $req['tracking_id'], $actor);
            $kind = 'info';
        } else {
            return ['ok' => false, 'error' => 'Unknown decision.'];
        }
        $this->audit($actor, 'assets.request_' . $kind, (string) $req['tracking_id'], $mid);
        $emailed = $this->mailMember($mid, 'sendAssetRequestUpdate', [(string) $req['tracking_id'], $kind]);
        return ['ok' => true, 'emailed' => $emailed];
    }

    /** Daily job: free gadgets held for requests that went nowhere. Emails the member. Returns how many were closed. */
    public function expireStale(): int
    {
        $n = 0;
        $rows = $this->pdo->query(
            "SELECT id, member_id, tracking_id FROM asset_requests
              WHERE (status = 'Approved'   AND decided_at < (UTC_TIMESTAMP() - INTERVAL " . self::APPROVED_HANDOVER_DAYS . " DAY))
                 OR (status = 'Needs info' AND updated_at < (UTC_TIMESTAMP() - INTERVAL " . self::INFO_REPLY_DAYS . " DAY))"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $c = $this->closeRequest((int) $r['id'], 'Expired', null, null, 'No reply or handover in time', 'system');
            if ($c['ok']) { $n++; $this->mailMember((string) $r['member_id'], 'sendAssetRequestUpdate', [(string) $r['tracking_id'], 'expired']); }
        }
        return $n;
    }

    // ======================================================================================================
    // Phase 2: quarterly reports
    // ======================================================================================================
    //
    // On the first day of each calendar quarter (Jan, Apr, Jul, Oct) the daily job opens a report for every ACTIVE loan
    // to a member that existed before the quarter began. Owner-held loans are skipped (live role check), and a report
    // already open for someone who has since become an owner is deleted. The member has REPORT_DAYS to answer.
    // Reminders go out once each: when the report opens, 7 days before it is due, on the due date, 7 and 14 days late.
    // At 14 days late staff get one alert. Team-account loans have no portal and are not asked for reports.
    // The unique keys (asset_reports: loan, period; asset_reminders: loan, kind, ref) make the job safe to run twice.

    public const REPORT_DAYS  = 14;
    public const USAGE_LEVELS = ['Not used', 'Occasionally', 'Regularly', 'Daily'];
    private const STAGES = ['report_open', 'report_due_soon', 'report_due', 'report_late_7', 'report_late_14'];
    private const STAGE_MAIL = ['report_open' => 'open', 'report_due_soon' => 'soon', 'report_due' => 'due', 'report_late_7' => 'late', 'report_late_14' => 'late'];

    /** @return array{period:string, start:string} the calendar quarter a date falls in */
    public static function quarterOf(DateTimeImmutable $d): array
    {
        $q = (int) ceil(((int) $d->format('n')) / 3);
        return ['period' => $d->format('Y') . '-Q' . $q, 'start' => $d->setDate((int) $d->format('Y'), ($q - 1) * 3 + 1, 1)->format('Y-m-d')];
    }

    public function getReport(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT r.*, l.holder_type, l.holder_member_id, l.asset_id, l.status AS loan_status, l.condition_at_issue, a.tag, a.make_model
                                     FROM asset_reports r JOIN asset_loans l ON l.id = r.loan_id JOIN assets a ON a.id = l.asset_id WHERE r.id = :id');
        $st->execute([':id' => $id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if ($r && $r['holder_member_id']) $r['holder_name'] = $this->memberNames([$r['holder_member_id']])[$r['holder_member_id']] ?? '';
        return $r ?: null;
    }

    /** A member's own reports, newest first. */
    public function reportsForMember(string $memberId): array
    {
        $st = $this->pdo->prepare("SELECT r.*, a.tag, a.make_model FROM asset_reports r JOIN asset_loans l ON l.id = r.loan_id JOIN assets a ON a.id = l.asset_id
                                    WHERE l.holder_type = 'member' AND l.holder_member_id = :m ORDER BY r.id DESC");
        $st->execute([':m' => strtoupper(trim($memberId))]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Staff list. $filter: 'attention' (submitted and flagged but not reviewed, or overdue), 'open' (not submitted yet),
     * 'all'. Each row has 'overdue' (bool).
     */
    public function reportsList(string $filter = 'attention'): array
    {
        $today = $this->today();
        $where = ['attention' => '(r.submitted_at IS NOT NULL AND r.flagged = 1 AND r.reviewed_at IS NULL) OR (r.submitted_at IS NULL AND r.due_on < :t)',
                  'open' => 'r.submitted_at IS NULL', 'all' => '1=1'][$filter] ?? '1=1';
        $st = $this->pdo->prepare("SELECT r.*, l.holder_member_id, a.tag, a.make_model, a.id AS asset_id FROM asset_reports r
                                    JOIN asset_loans l ON l.id = r.loan_id JOIN assets a ON a.id = l.asset_id
                                   WHERE $where ORDER BY r.due_on ASC, r.id DESC LIMIT 300");
        $st->execute($filter === 'attention' ? [':t' => $today] : []);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $names = $this->memberNames(array_filter(array_column($rows, 'holder_member_id')));
        foreach ($rows as &$r) {
            $r['holder_name'] = $names[$r['holder_member_id']] ?? '';
            $r['overdue'] = $r['submitted_at'] === null && (string) $r['due_on'] < $today;
        }
        unset($r);
        return $rows;
    }

    /** Reports that need staff: flagged and unreviewed, or overdue. For the dashboard badge. */
    public function reportAttentionCount(): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM asset_reports r WHERE (r.submitted_at IS NOT NULL AND r.flagged = 1 AND r.reviewed_at IS NULL)
                                      OR (r.submitted_at IS NULL AND r.due_on < :t)');
        $st->execute([':t' => $this->today()]);
        return (int) $st->fetchColumn();
    }

    /** The member's report for this loan that is still to be filled in, or null. */
    public function openReportForLoan(int $loanId): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM asset_reports WHERE loan_id = :l AND submitted_at IS NULL ORDER BY id DESC LIMIT 1');
        $st->execute([':l' => $loanId]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * A member submits their own report. $in: used_where, usage_level, evidence_url (optional), condition_now,
     * still_needed ('yes'|'no'), notes (optional). It is flagged for staff when the gadget is damaged or needs repair,
     * is no longer needed, or was not used.
     */
    public function submitReport(int $reportId, string $memberId, array $in): array
    {
        $mid = strtoupper(trim($memberId));
        $r = $this->getReport($reportId);
        if (!$r || $r['holder_type'] !== 'member' || strtoupper((string) $r['holder_member_id']) !== $mid || $r['loan_status'] !== 'Active' || $r['submitted_at'] !== null) {
            return ['ok' => false, 'error' => 'This report is not waiting for you.'];
        }
        $where = trim((string) ($in['used_where'] ?? ''));
        if ($where === '' || mb_strlen($where) > 1000) return ['ok' => false, 'error' => 'Say where and how you used the gadget (up to 1000 characters).'];
        $level = (string) ($in['usage_level'] ?? '');
        if (!in_array($level, self::USAGE_LEVELS, true)) return ['ok' => false, 'error' => 'Choose how often you used it.'];
        $cond = (string) ($in['condition_now'] ?? '');
        if (!in_array($cond, self::CONDITIONS, true)) return ['ok' => false, 'error' => 'Choose its condition now.'];
        $need = (string) ($in['still_needed'] ?? '');
        if (!in_array($need, ['yes', 'no'], true)) return ['ok' => false, 'error' => 'Say whether you still need it.'];
        $url = trim((string) ($in['evidence_url'] ?? ''));
        if ($url !== '' && (!preg_match('#^https?://\S+$#i', $url) || mb_strlen($url) > 500)) return ['ok' => false, 'error' => 'The link must start with http:// or https://.'];
        $notes = trim((string) ($in['notes'] ?? ''));
        if (mb_strlen($notes) > 1000) return ['ok' => false, 'error' => 'The notes are too long.'];

        $flagged = in_array($cond, ['Needs repair', 'Damaged'], true) || $need === 'no' || $level === 'Not used';
        $st = $this->pdo->prepare(
            'UPDATE asset_reports SET submitted_at = :n, used_where = :w, usage_level = :u, evidence_url = :e, condition_now = :c,
                    still_needed = :sn, notes = :no, flagged = :f WHERE id = :id AND submitted_at IS NULL'
        );
        $st->execute([':n' => gmdate('Y-m-d H:i:s'), ':w' => $where, ':u' => $level, ':e' => $url !== '' ? $url : null, ':c' => $cond,
                      ':sn' => $need === 'yes' ? 1 : 0, ':no' => $notes !== '' ? $notes : null, ':f' => $flagged ? 1 : 0, ':id' => $reportId]);
        if ($st->rowCount() !== 1) return ['ok' => false, 'error' => 'This report was already submitted.'];
        $this->event((int) $r['asset_id'], (int) $r['loan_id'], 'report', $r['period'] . ': ' . $level . ', ' . $cond . ($flagged ? ' (flagged)' : ''), $mid);
        return ['ok' => true, 'flagged' => $flagged];
    }

    /** Staff mark a submitted report as looked at. */
    public function reviewReport(int $reportId, string $actor): array
    {
        $st = $this->pdo->prepare('UPDATE asset_reports SET reviewed_by = :by, reviewed_at = :n WHERE id = :id AND submitted_at IS NOT NULL AND reviewed_at IS NULL');
        $st->execute([':by' => $actor, ':n' => gmdate('Y-m-d H:i:s'), ':id' => $reportId]);
        return $st->rowCount() === 1 ? ['ok' => true] : ['ok' => false, 'error' => 'That report is not waiting for review.'];
    }

    // ---- The daily job ---------------------------------------------------------------------------

    /** Open this quarter's reports. Safe to run any number of times. @return array{created:int, cancelled:int} */
    public function createDueReports(): array
    {
        $today = new DateTimeImmutable('today', new DateTimeZone('Asia/Kolkata'));
        $q = self::quarterOf($today);
        // Normally quarter start + 14 days. The first run in a quarter that has already begun gets a full window.
        $due = max((new DateTimeImmutable($q['start']))->modify('+' . self::REPORT_DAYS . ' days'), $today->modify('+' . self::REPORT_DAYS . ' days'))->format('Y-m-d');
        $created = $cancelled = 0;

        $ins = $this->pdo->prepare('INSERT IGNORE INTO asset_reports (loan_id, period, due_on) VALUES (:l, :p, :d)');
        $del = $this->pdo->prepare('DELETE FROM asset_reports WHERE loan_id = :l AND submitted_at IS NULL');
        $loans = $this->pdo->query("SELECT * FROM asset_loans WHERE status = 'Active' AND holder_type = 'member'")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($loans as $l) {
            if ($this->holderIsExempt($l)) { $del->execute([':l' => $l['id']]); $cancelled += $del->rowCount(); continue; }
            if ((string) $l['issued_on'] >= $q['start']) continue;   // issued this quarter: first report next quarter
            $ins->execute([':l' => $l['id'], ':p' => $q['period'], ':d' => $due]);
            $created += $ins->rowCount();
        }
        return ['created' => $created, 'cancelled' => $cancelled];
    }

    /**
     * Send the reminder each open report has reached, once. If the job was down for days only the latest stage is
     * emailed (earlier ones are recorded without an email). A failed email is retried the next day, except the last
     * stage, which is also the staff escalation.
     * @return array{sent:int, escalations:list<array>}
     */
    public function sendReminders(): array
    {
        $todayStr = $this->today();
        $today = new DateTimeImmutable($todayStr);
        $rows = $this->pdo->query(
            "SELECT r.id, r.loan_id, r.period, r.due_on, l.holder_member_id, a.tag, a.make_model
               FROM asset_reports r JOIN asset_loans l ON l.id = r.loan_id JOIN assets a ON a.id = l.asset_id
              WHERE r.submitted_at IS NULL AND l.status = 'Active' AND l.holder_type = 'member'"
        )->fetchAll(PDO::FETCH_ASSOC);

        $have = $this->pdo->prepare('SELECT kind FROM asset_reminders WHERE loan_id = :l AND ref = :r');
        $claim = $this->pdo->prepare('INSERT IGNORE INTO asset_reminders (loan_id, kind, ref, sent_at) VALUES (:l, :k, :r, :n)');
        $drop = $this->pdo->prepare('DELETE FROM asset_reminders WHERE loan_id = :l AND kind = :k AND ref = :r');
        $names = $this->memberNames(array_column($rows, 'holder_member_id'));
        $sent = 0; $escal = [];

        foreach ($rows as $r) {
            $due = new DateTimeImmutable((string) $r['due_on']);
            $idx = 0;
            if ($today >= $due->modify('-7 days'))  $idx = 1;
            if ($today >= $due)                     $idx = 2;
            if ($today >= $due->modify('+7 days'))  $idx = 3;
            if ($today >= $due->modify('+14 days')) $idx = 4;

            $have->execute([':l' => $r['loan_id'], ':r' => $r['period']]);
            $done = array_flip($have->fetchAll(PDO::FETCH_COLUMN));
            $top = self::STAGES[$idx];
            $topClaimed = false;
            for ($i = 0; $i <= $idx; $i++) {
                $k = self::STAGES[$i];
                if (isset($done[$k])) continue;
                $claim->execute([':l' => $r['loan_id'], ':k' => $k, ':r' => $r['period'], ':n' => gmdate('Y-m-d H:i:s')]);
                if ($k === $top && $claim->rowCount() === 1) $topClaimed = true;
            }
            if (!$topClaimed) continue;

            $ok = $this->mailMember((string) $r['holder_member_id'], 'sendAssetReportReminder',
                                    [(string) $r['tag'], self::STAGE_MAIL[$top], date('j M Y', strtotime((string) $r['due_on']))]);
            if ($ok) $sent++;
            elseif ($idx < 4) $drop->execute([':l' => $r['loan_id'], ':k' => $top, ':r' => $r['period']]);
            if ($idx === 4) {
                $escal[] = ['tag' => (string) $r['tag'], 'gadget' => (string) $r['make_model'], 'member_id' => (string) $r['holder_member_id'],
                            'name' => $names[$r['holder_member_id']] ?? '', 'due' => date('j M Y', strtotime((string) $r['due_on']))];
            }
        }
        return ['sent' => $sent, 'escalations' => $escal];
    }

    /** Emails of support reviewers and owners (for the one staff alert a day). */
    private function staffEmails(): array
    {
        return $this->pdo->query(
            "SELECT DISTINCT u.email FROM admin_users u
              WHERE EXISTS (SELECT 1 FROM admin_user_roles r WHERE r.admin_id = u.id AND r.role IN ('support_reviewer','owner'))
                 OR (u.role IN ('support_reviewer','owner') AND NOT EXISTS (SELECT 1 FROM admin_user_roles r2 WHERE r2.admin_id = u.id))
              ORDER BY u.email"
        )->fetchAll(PDO::FETCH_COLUMN);
    }

    /** Everything the daily cron runs, in order. @return array<string,int> counts for the log line */
    public function dailyJob(): array
    {
        $out = ['requests_expired' => $this->expireStale()];
        $r = $this->createDueReports();
        $out['reports_opened'] = $r['created'];
        $out['reports_cancelled'] = $r['cancelled'];
        $rem = $this->sendReminders();
        $out['reminders_sent'] = $rem['sent'];
        $out['escalations'] = count($rem['escalations']);
        $rr = $this->sendRecallReminders();
        $out['recall_reminders'] = $rr['sent'];
        $out['recall_final'] = count($rr['final']);
        if ($rr['final']) {
            try {
                require_once __DIR__ . '/../includes/mailer.php';
                $owners = $this->ownerEmails();
                if ($owners) Mailer::sendAssetStaffRecallAlert($owners, $rr['final']);
            } catch (Throwable $e) {
                $this->log('owner recall alert failed: ' . $e->getMessage());
            }
        }
        if ($rem['escalations']) {
            try {
                require_once __DIR__ . '/../includes/mailer.php';
                $emails = $this->staffEmails();
                if ($emails) Mailer::sendAssetStaffAlert($emails, $rem['escalations']);
            } catch (Throwable $e) {
                $this->log('staff alert failed: ' . $e->getMessage());
            }
        }
        return $out;
    }


    // ======================================================================================================
    // Phase 3: recalls, lost on loan, returns, export
    // ======================================================================================================
    //
    // Staff recall a gadget (reason + due date, 7 days by default). The gadget becomes "Return requested". The member
    // is emailed and sees a banner in My gadgets, where they exchange short messages with "the DCW team" about the
    // handover. Staff record the return with receive() as before.
    // Reminders: 2 days before the due date, the day after, and 7 days after (that last one also alerts the owners).
    // A recall can be cancelled. Every type is handover-only today (TYPES[..]['ship'] = false).
    // DCW does not cover courier costs, so no type allows shipping today; handovers happen in person (at a Mehfil-e-Wiki, not at an online Conversation Hour).

    public const RECALL_REASONS = [
        'inactive'      => 'Not in active use',
        'no_report'     => 'Quarterly report not submitted',
        'project_ended' => 'Project or event ended',
        'reallocation'  => 'Needed elsewhere',
        'repair'        => 'Needs repair or inspection',
    ];
    public const RECALL_DEFAULT_DAYS = 7;
    public const RECALL_MAX_DAYS     = 60;
    private const RECALL_STAGES = ['recall_due_soon', 'recall_late', 'recall_final'];
    private const RECALL_MAIL   = ['recall_due_soon' => 'soon', 'recall_late' => 'late', 'recall_final' => 'final'];

    /** Staff start a recall on an active loan. @return array{ok:bool, error?:string, emailed?:?bool} */
    public function recall(int $loanId, string $reason, string $dueOn, string $note, string $actor): array
    {
        if (!isset(self::RECALL_REASONS[$reason])) return ['ok' => false, 'error' => 'Choose the reason for the recall.'];
        $today = $this->today();
        $dueOn = trim($dueOn);
        if ($dueOn === '') {
            $dueOn = (new DateTimeImmutable($today))->modify('+' . self::RECALL_DEFAULT_DAYS . ' days')->format('Y-m-d');
        } else {
            $d = DateTimeImmutable::createFromFormat('!Y-m-d', $dueOn);
            if (!$d || $d->format('Y-m-d') !== $dueOn || $dueOn < $today || $dueOn > (new DateTimeImmutable($today))->modify('+' . self::RECALL_MAX_DAYS . ' days')->format('Y-m-d')) {
                return ['ok' => false, 'error' => 'Choose a return date from today up to ' . self::RECALL_MAX_DAYS . ' days away.'];
            }
        }
        $note = mb_substr(trim($note), 0, 500);

        $l0 = $this->getLoan($loanId);
        if (!$l0) return ['ok' => false, 'error' => 'That loan no longer exists.'];
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('SELECT id FROM assets WHERE id = :id FOR UPDATE')->execute([':id' => $l0['asset_id']]);
            $st = $this->pdo->prepare('SELECT * FROM asset_loans WHERE id = :id FOR UPDATE');
            $st->execute([':id' => $loanId]);
            $l = $st->fetch(PDO::FETCH_ASSOC);
            if (!$l || $l['status'] !== 'Active') { $this->pdo->rollBack(); return ['ok' => false, 'error' => 'Only an active loan can be recalled.']; }
            if ($l['recall_requested_at'] !== null) { $this->pdo->rollBack(); return ['ok' => false, 'error' => 'This gadget has already been recalled.']; }

            $this->pdo->prepare('UPDATE asset_loans SET recall_reason = :r, recall_requested_at = :n, recall_requested_by = :by, recall_due_on = :d WHERE id = :id')
                ->execute([':r' => $reason, ':n' => gmdate('Y-m-d H:i:s'), ':by' => $actor, ':d' => $dueOn, ':id' => $loanId]);
            $this->pdo->prepare("UPDATE assets SET status = 'Return requested' WHERE id = :id AND status = 'Issued'")->execute([':id' => $l0['asset_id']]);
            $this->pdo->prepare('INSERT IGNORE INTO asset_reminders (loan_id, kind, ref, sent_at) VALUES (:l, :k, :r, :n)')
                ->execute([':l' => $loanId, ':k' => 'recall_notice', ':r' => $dueOn, ':n' => gmdate('Y-m-d H:i:s')]);
            $this->event((int) $l0['asset_id'], $loanId, 'recalled', self::RECALL_REASONS[$reason] . ', due back ' . $dueOn . ($note !== '' ? '. ' . $note : ''), $actor);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->log('recall failed: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not start the recall.'];
        }
        $this->audit($actor, 'assets.recall', (string) $l0['tag'], self::RECALL_REASONS[$reason] . ', due ' . $dueOn);
        $emailed = null;
        if ($l0['holder_type'] === 'member') {
            $emailed = $this->mailMember((string) $l0['holder_member_id'], 'sendAssetRecall',
                [(string) $l0['tag'], (string) $l0['make_model'], date('j M Y', strtotime($dueOn)), self::RECALL_REASONS[$reason]]);
        }
        return ['ok' => true, 'emailed' => $emailed];
    }

    /** Staff withdraw a recall. The gadget goes back to "Issued". */
    public function cancelRecall(int $loanId, string $actor): array
    {
        $l0 = $this->getLoan($loanId);
        if (!$l0) return ['ok' => false, 'error' => 'That loan no longer exists.'];
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('SELECT id FROM assets WHERE id = :id FOR UPDATE')->execute([':id' => $l0['asset_id']]);
            $u = $this->pdo->prepare("UPDATE asset_loans SET recall_reason = NULL, recall_requested_at = NULL, recall_requested_by = NULL, recall_due_on = NULL,
                    return_method = NULL, return_tracking = NULL, handover_proposal = NULL, picker_member_id = NULL, pickup_note = NULL, pickup_set_at = NULL
                    WHERE id = :id AND status = 'Active' AND recall_requested_at IS NOT NULL");
            $u->execute([':id' => $loanId]);
            if ($u->rowCount() !== 1) { $this->pdo->rollBack(); return ['ok' => false, 'error' => 'There is no recall to cancel.']; }
            $this->pdo->prepare("UPDATE assets SET status = 'Issued' WHERE id = :id AND status = 'Return requested'")->execute([':id' => $l0['asset_id']]);
            $this->pdo->prepare("DELETE FROM asset_reminders WHERE loan_id = :l AND kind LIKE 'recall\\_%'")->execute([':l' => $loanId]);
            $this->event((int) $l0['asset_id'], $loanId, 'recall_cancelled', '', $actor);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->log('cancelRecall failed: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not cancel the recall.'];
        }
        $this->audit($actor, 'assets.recall_cancel', (string) $l0['tag'], '');
        return ['ok' => true];
    }

    /** Staff close a loan because the gadget was lost or never came back. The gadget becomes Lost and leaves the public register. */
    public function markLost(int $loanId, string $note, string $actor): array
    {
        $note = trim($note);
        if ($note === '' || mb_strlen($note) > 1000) return ['ok' => false, 'error' => 'Say what happened (up to 1000 characters).'];
        $l0 = $this->getLoan($loanId);
        if (!$l0) return ['ok' => false, 'error' => 'That loan no longer exists.'];
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('SELECT id FROM assets WHERE id = :id FOR UPDATE')->execute([':id' => $l0['asset_id']]);
            $u = $this->pdo->prepare("UPDATE asset_loans SET status = 'Returned', open_asset_id = NULL, open_member_id = NULL, returned_at = :n, received_by = :by, return_note = :note
                                       WHERE id = :id AND status <> 'Returned'");
            $u->execute([':n' => gmdate('Y-m-d H:i:s'), ':by' => $actor, ':note' => 'Lost or not returned: ' . mb_substr($note, 0, 950), ':id' => $loanId]);
            if ($u->rowCount() !== 1) { $this->pdo->rollBack(); return ['ok' => false, 'error' => 'That loan is already closed.']; }
            $this->pdo->prepare("UPDATE assets SET status = 'Lost', visibility = 'hidden' WHERE id = :id")->execute([':id' => $l0['asset_id']]);
            $this->pdo->prepare('DELETE FROM asset_reports WHERE loan_id = :l AND submitted_at IS NULL')->execute([':l' => $loanId]);
            $this->event((int) $l0['asset_id'], $loanId, 'lost', mb_substr($note, 0, 400), $actor);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->log('markLost failed: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not record it.'];
        }
        $this->audit($actor, 'assets.lost', (string) $l0['tag'], mb_substr($note, 0, 200));
        return ['ok' => true];
    }

    /** Recalls past their due date, for the staff badge. */
    public function overdueRecallCount(): int
    {
        $st = $this->pdo->prepare("SELECT COUNT(*) FROM asset_loans WHERE status = 'Active' AND recall_requested_at IS NOT NULL AND recall_due_on < :t");
        $st->execute([':t' => $this->today()]);
        return (int) $st->fetchColumn();
    }

    /**
     * Daily: remind members of recalled gadgets, once each: 2 days before the due date, the day after, and 7 days after
     * (the last also goes to the owners). Only the latest stage is emailed if the job was down.
     * @return array{sent:int, final:list<array>}
     */
    public function sendRecallReminders(): array
    {
        $today = new DateTimeImmutable($this->today());
        $rows = $this->pdo->query(
            "SELECT l.id, l.holder_member_id, l.recall_due_on, l.recall_reason, a.tag, a.make_model
               FROM asset_loans l JOIN assets a ON a.id = l.asset_id
              WHERE l.status = 'Active' AND l.recall_requested_at IS NOT NULL AND l.holder_type = 'member'"
        )->fetchAll(PDO::FETCH_ASSOC);

        $have = $this->pdo->prepare('SELECT kind FROM asset_reminders WHERE loan_id = :l AND ref = :r');
        $claim = $this->pdo->prepare('INSERT IGNORE INTO asset_reminders (loan_id, kind, ref, sent_at) VALUES (:l, :k, :r, :n)');
        $drop = $this->pdo->prepare('DELETE FROM asset_reminders WHERE loan_id = :l AND kind = :k AND ref = :r');
        $names = $this->memberNames(array_column($rows, 'holder_member_id'));
        $sent = 0; $final = [];

        foreach ($rows as $r) {
            $due = new DateTimeImmutable((string) $r['recall_due_on']);
            $idx = -1;
            if ($today >= $due->modify('-2 days')) $idx = 0;
            if ($today >  $due)                    $idx = 1;
            if ($today >= $due->modify('+7 days')) $idx = 2;
            if ($idx < 0) continue;

            $ref = (string) $r['recall_due_on'];
            $have->execute([':l' => $r['id'], ':r' => $ref]);
            $done = array_flip($have->fetchAll(PDO::FETCH_COLUMN));
            $top = self::RECALL_STAGES[$idx];
            $topClaimed = false;
            for ($i = 0; $i <= $idx; $i++) {
                $k = self::RECALL_STAGES[$i];
                if (isset($done[$k])) continue;
                $claim->execute([':l' => $r['id'], ':k' => $k, ':r' => $ref, ':n' => gmdate('Y-m-d H:i:s')]);
                if ($k === $top && $claim->rowCount() === 1) $topClaimed = true;
            }
            if (!$topClaimed) continue;

            $ok = $this->mailMember((string) $r['holder_member_id'], 'sendAssetRecallReminder',
                                    [(string) $r['tag'], self::RECALL_MAIL[$top], date('j M Y', strtotime($ref))]);
            if ($ok) $sent++;
            elseif ($idx < 2) $drop->execute([':l' => $r['id'], ':k' => $top, ':r' => $ref]);
            if ($idx === 2) {
                $final[] = ['tag' => (string) $r['tag'], 'gadget' => (string) $r['make_model'], 'member_id' => (string) $r['holder_member_id'],
                            'name' => $names[$r['holder_member_id']] ?? '', 'due' => date('j M Y', strtotime($ref))];
            }
        }
        return ['sent' => $sent, 'final' => $final];
    }

    /** Emails of owners only (the final recall notice). */
    private function ownerEmails(): array
    {
        return $this->pdo->query(
            "SELECT DISTINCT u.email FROM admin_users u
              WHERE EXISTS (SELECT 1 FROM admin_user_roles r WHERE r.admin_id = u.id AND r.role = 'owner')
                 OR (u.role = 'owner' AND NOT EXISTS (SELECT 1 FROM admin_user_roles r2 WHERE r2.admin_id = u.id))
              ORDER BY u.email"
        )->fetchAll(PDO::FETCH_COLUMN);
    }


    // ---- Recall conversation and pickup ------------------------------------------------------------
    //
    // After a recall the holder and "the DCW team" can exchange short messages about the handover. Staff names and
    // emails are stored (audit) but never returned for a member: recallMessages() removes the author unless $forMember
    // is false, and every email says "the DCW team". Staff can also ask another member to collect the gadget (assignPickup):
    // that sends ONE email to the holder and the collector together, so they can agree a time. Both then see each
    // other's email address; staff must confirm this on the form.

    public const RECALL_MSG_MAX = 40;

    /** Messages about a recall. $forMember (default) removes the staff author. */
    public function recallMessages(int $loanId, bool $forMember = true): array
    {
        $st = $this->pdo->prepare('SELECT sender, author, body, created_at FROM asset_loan_messages WHERE loan_id = :l ORDER BY id');
        $st->execute([':l' => $loanId]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        if ($forMember) foreach ($rows as &$r) unset($r['author']);
        unset($r);
        return $rows;
    }

    /** An active, recalled loan to a member (with the gadget's tag and name), or null. */
    private function recalledMemberLoan(int $loanId): ?array
    {
        $l = $this->getLoan($loanId);
        return ($l && $l['status'] === 'Active' && $l['recall_requested_at'] !== null && $l['holder_type'] === 'member') ? $l : null;
    }

    /** The holder writes to the DCW team about the handover. Only their own recalled loan. */
    public function memberRecallMessage(int $loanId, string $memberId, string $body): array
    {
        $mid = strtoupper(trim($memberId));
        $body = trim($body);
        if ($body === '' || mb_strlen($body) > 1000) return ['ok' => false, 'error' => 'Write your message (up to 1000 characters).'];
        $l = $this->recalledMemberLoan($loanId);
        if (!$l || strtoupper((string) $l['holder_member_id']) !== $mid) return ['ok' => false, 'error' => 'This gadget has not been recalled.'];
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM asset_loan_messages WHERE loan_id = :l');
        $st->execute([':l' => $loanId]);
        if ((int) $st->fetchColumn() >= self::RECALL_MSG_MAX) return ['ok' => false, 'error' => 'There are a lot of messages already. Please talk to DCW Support.'];

        $this->pdo->prepare("INSERT INTO asset_loan_messages (loan_id, sender, author, body) VALUES (:l, 'member', :a, :b)")->execute([':l' => $loanId, ':a' => $mid, ':b' => $body]);
        $this->pdo->prepare('UPDATE asset_loans SET handover_proposal = :h WHERE id = :id')->execute([':h' => mb_substr($body, 0, 300), ':id' => $loanId]);
        $this->event((int) $l['asset_id'], $loanId, 'recall_message', 'The holder wrote', $mid);
        return ['ok' => true];
    }

    /** Staff reply to the holder. The member is emailed that there is a reply (no text, no name). */
    public function staffRecallMessage(int $loanId, string $body, string $actor): array
    {
        $body = trim($body);
        if ($body === '' || mb_strlen($body) > 1000) return ['ok' => false, 'error' => 'Write your reply (up to 1000 characters).'];
        $l = $this->recalledMemberLoan($loanId);
        if (!$l) return ['ok' => false, 'error' => 'There is no recalled loan to a member here.'];
        $this->pdo->prepare("INSERT INTO asset_loan_messages (loan_id, sender, author, body) VALUES (:l, 'staff', :a, :b)")->execute([':l' => $loanId, ':a' => $actor, ':b' => $body]);
        $this->event((int) $l['asset_id'], $loanId, 'recall_reply', 'Staff replied', $actor);
        $emailed = $this->mailMember((string) $l['holder_member_id'], 'sendAssetRecallReply', [(string) $l['tag']]);
        return ['ok' => true, 'emailed' => $emailed];
    }

    /** Recalled loans where the holder wrote last and staff have not replied. For the staff badge. */
    public function recallRepliesWaitingCount(): int
    {
        return (int) $this->pdo->query(
            "SELECT COUNT(*) FROM asset_loans l WHERE l.status = 'Active' AND l.recall_requested_at IS NOT NULL
                AND (SELECT m.sender FROM asset_loan_messages m WHERE m.loan_id = l.id ORDER BY m.id DESC LIMIT 1) = 'member'"
        )->fetchColumn();
    }

    /**
     * Staff ask another member to collect a recalled gadget. $note says when and where. One email goes to the holder
     * and the collector TOGETHER (they can reply to all). The holder also sees the plan in My gadgets as a message from
     * "the DCW team"; no staff identity is included anywhere.
     * @return array{ok:bool, error?:string, emailed?:bool}
     */
    public function assignPickup(int $loanId, string $pickerId, string $note, string $actor): array
    {
        $pid = strtoupper(trim($pickerId));
        $note = trim($note);
        if (!MemberMessageModel::isMemberId($pid)) return ['ok' => false, 'error' => 'Enter the Member ID of the person who will collect it.'];
        if ($note === '' || mb_strlen($note) > 300) return ['ok' => false, 'error' => 'Say when and where (up to 300 characters).'];
        $l = $this->recalledMemberLoan($loanId);
        if (!$l) return ['ok' => false, 'error' => 'There is no recalled loan to a member here.'];
        if ($pid === strtoupper((string) $l['holder_member_id'])) return ['ok' => false, 'error' => 'The holder cannot collect their own gadget.'];

        $mm = new MemberMessageModel();
        $picker = $mm->recipientFor($pid);
        $holder = $mm->recipientFor((string) $l['holder_member_id']);
        if (!$picker || !$holder) return ['ok' => false, 'error' => 'No member has that Member ID.'];
        if ($picker['struck']) return ['ok' => false, 'error' => 'That member is struck off and cannot be asked.'];
        if (!filter_var($picker['email'], FILTER_VALIDATE_EMAIL) || !filter_var($holder['email'], FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'error' => 'One of the two members has no valid email address on file.'];
        }

        $this->pdo->beginTransaction();
        try {
            $u = $this->pdo->prepare("UPDATE asset_loans SET picker_member_id = :p, pickup_note = :n, pickup_set_at = :t
                                       WHERE id = :id AND status = 'Active' AND recall_requested_at IS NOT NULL");
            $u->execute([':p' => $pid, ':n' => $note, ':t' => gmdate('Y-m-d H:i:s'), ':id' => $loanId]);
            if ($u->rowCount() < 1 && (string) ($l['picker_member_id'] ?? '') !== $pid) { $this->pdo->rollBack(); return ['ok' => false, 'error' => 'Could not save the pickup.']; }
            $this->pdo->prepare("INSERT INTO asset_loan_messages (loan_id, sender, author, body) VALUES (:l, 'staff', :a, :b)")
                ->execute([':l' => $loanId, ':a' => $actor, ':b' => 'Pickup arranged. ' . ($picker['name'] !== '' ? $picker['name'] : 'A DCW member') . ' will collect it. ' . $note]);
            $this->event((int) $l['asset_id'], $loanId, 'pickup_assigned', 'Collector ' . $pid . ': ' . mb_substr($note, 0, 200), $actor);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->log('assignPickup failed: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not save the pickup.'];
        }
        $this->audit($actor, 'assets.pickup', (string) $l['tag'], 'Collector ' . $pid);

        $emailed = false;
        try {
            require_once __DIR__ . '/../includes/mailer.php';
            $emailed = (bool) Mailer::sendAssetPickup($holder['email'], $holder['name'], $picker['email'], $picker['name'], (string) $l['tag'], (string) $l['make_model'],
                $l['recall_due_on'] ? date('j M Y', strtotime((string) $l['recall_due_on'])) : '', $note);
        } catch (Throwable $e) {
            $this->log('pickup email failed: ' . $e->getMessage());
        }
        return ['ok' => true, 'emailed' => $emailed];
    }

    /** Staff remove the collector (the thread keeps the history). */
    public function clearPickup(int $loanId, string $actor): array
    {
        $l = $this->getLoan($loanId);
        if (!$l) return ['ok' => false, 'error' => 'That loan no longer exists.'];
        $u = $this->pdo->prepare('UPDATE asset_loans SET picker_member_id = NULL, pickup_note = NULL, pickup_set_at = NULL WHERE id = :id AND picker_member_id IS NOT NULL');
        $u->execute([':id' => $loanId]);
        if ($u->rowCount() !== 1) return ['ok' => false, 'error' => 'There is no pickup to clear.'];
        $this->event((int) $l['asset_id'], $loanId, 'pickup_cleared', '', $actor);
        return ['ok' => true];
    }

    // ---- Export ----------------------------------------------------------------------------------

    /** The last $n calendar quarters, newest first, e.g. ['2027-Q1', '2026-Q4', ...]. */
    public static function recentQuarters(int $n = 8): array
    {
        $d = new DateTimeImmutable('today', new DateTimeZone('Asia/Kolkata'));
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $q = self::quarterOf($d);
            $out[] = $q['period'];
            $d = (new DateTimeImmutable($q['start']))->modify('-1 day');
        }
        return $out;
    }

    /**
     * Rows for a CSV download. $kind: 'reports' (one quarter), 'loans' (every loan) or 'inventory' (every gadget).
     * Staff only: it includes member names, serial numbers and costs.
     * @return array{filename:string, headers:list<string>, rows:list<list<string>>}|null null for an unknown kind or quarter
     */
    public function exportRows(string $kind, string $period = ''): ?array
    {
        $yn = fn($v) => $v === null ? '' : ($v ? 'Yes' : 'No');
        if ($kind === 'reports') {
            if (!preg_match('/^\d{4}-Q[1-4]$/', $period)) return null;
            $st = $this->pdo->prepare('SELECT r.*, l.holder_member_id, a.tag, a.make_model, a.type FROM asset_reports r
                                         JOIN asset_loans l ON l.id = r.loan_id JOIN assets a ON a.id = l.asset_id WHERE r.period = :p ORDER BY a.tag');
            $st->execute([':p' => $period]);
            $data = $st->fetchAll(PDO::FETCH_ASSOC);
            $names = $this->memberNames(array_column($data, 'holder_member_id'));
            $rows = [];
            foreach ($data as $r) {
                $rows[] = [$r['tag'], $r['make_model'], self::typeLabel((string) $r['type']), (string) $r['holder_member_id'], $names[$r['holder_member_id']] ?? '',
                           $r['period'], (string) $r['due_on'], (string) ($r['submitted_at'] ?? ''), (string) ($r['usage_level'] ?? ''), (string) ($r['condition_now'] ?? ''),
                           $yn($r['still_needed']), (string) ($r['evidence_url'] ?? ''), (string) ($r['used_where'] ?? ''), (string) ($r['notes'] ?? ''),
                           $r['submitted_at'] ? $yn($r['flagged']) : '', (string) ($r['reviewed_by'] ?? '')];
            }
            return ['filename' => 'gadget-reports-' . $period . '.csv',
                    'headers' => ['Tag', 'Gadget', 'Type', 'Member ID', 'Member', 'Quarter', 'Due', 'Submitted (UTC)', 'How often used', 'Condition now', 'Still needed',
                                  'Evidence link', 'Where and how used', 'Notes', 'Flagged', 'Reviewed by'], 'rows' => $rows];
        }
        if ($kind === 'loans') {
            $data = $this->pdo->query('SELECT l.*, a.tag, a.make_model, a.type FROM asset_loans l JOIN assets a ON a.id = l.asset_id ORDER BY l.id')->fetchAll(PDO::FETCH_ASSOC);
            $names = $this->memberNames(array_filter(array_column($data, 'holder_member_id')));
            $rows = [];
            foreach ($data as $r) {
                $holder = $r['holder_type'] === 'member' ? (string) $r['holder_member_id'] : (string) $r['holder_email'];
                $rows[] = [$r['tag'], $r['make_model'], self::typeLabel((string) $r['type']), $r['holder_type'], $holder, $names[$r['holder_member_id']] ?? '',
                           (string) $r['status'], (string) $r['issued_on'], (string) ($r['due_back_on'] ?? ''), (string) $r['condition_at_issue'], (string) ($r['accessories'] ?? ''),
                           (string) ($r['agreement_ack_at'] ?? ''), (string) ($r['recall_reason'] ? self::RECALL_REASONS[$r['recall_reason']] ?? $r['recall_reason'] : ''),
                           (string) ($r['recall_due_on'] ?? ''), (string) ($r['returned_at'] ?? ''), (string) ($r['condition_at_return'] ?? ''), (string) ($r['return_note'] ?? '')];
            }
            return ['filename' => 'gadget-loans.csv',
                    'headers' => ['Tag', 'Gadget', 'Type', 'Holder type', 'Holder', 'Member', 'Status', 'Issued', 'Due back', 'Condition at issue', 'Accessories',
                                  'Agreement accepted (UTC)', 'Recall reason', 'Recall due', 'Returned (UTC)', 'Condition on return', 'Return note'], 'rows' => $rows];
        }
        if ($kind === 'inventory') {
            $data = $this->pdo->query('SELECT * FROM assets ORDER BY type, tag')->fetchAll(PDO::FETCH_ASSOC);
            $rows = [];
            foreach ($data as $r) {
                $rows[] = [$r['tag'], self::typeLabel((string) $r['type']), $r['make_model'], (string) ($r['serial_no'] ?? ''), (string) ($r['acquired_on'] ?? ''),
                           $r['cost_paise'] === null ? '' : number_format(((int) $r['cost_paise']) / 100, 2, '.', ''), (string) ($r['funding'] ?? ''),
                           $r['condition_now'], $r['status'], $r['visibility']];
            }
            return ['filename' => 'gadget-inventory.csv',
                    'headers' => ['Tag', 'Type', 'Make and model', 'Serial number', 'Date acquired', 'Cost (INR)', 'Funding', 'Condition', 'Status', 'Public'], 'rows' => $rows];
        }
        return null;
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
