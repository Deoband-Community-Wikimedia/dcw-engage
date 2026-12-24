<?php
/**
 * DCW Engage - gadgets (assets): inventory, loans, borrowing eligibility.
 *
 * Phase 1: inventory, issue (handover), member acknowledgement, return, public register.
 * Phase 2: borrow requests, quarterly reports, the daily job.
 * Phase 3: recalls, lost on loan, export.
 * Phase 3c (this file): the recall chat and pickups. Holder, picker and "the DCW team" share one thread per recall,
 *   custody can move from the holder to a picker, and no address is ever shared.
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
 * Recall chat and custody (new):
 *  - asset_recalls: one row per recall. asset_pickups: one row per collector DCW asks. asset_loan_messages belong to a recall.
 *  - Pickup: Assigned -> Accepted -> Collected -> Delivered (DCW received it). Or Declined / Cleared.
 *  - Custody moves ONLY when the picker confirms "collected" (with a condition). That sets asset_loans.custodian_member_id,
 *    frees the holder from the one-gadget rule (open_member_id = NULL) and stops the holder's reports. Staff can
 *    reverse a wrong confirmation until DCW receives the gadget.
 *  - Who sees what: staff see everything. The holder sees the recall's thread (not staff-only notes). A picker sees only the
 *    thread of their own current pickup. A later picker never sees an earlier pickup's messages.
 *  - Names: members see each other as the verified Wikimedia username, else first name. Staff are always "DCW team".
 *    Emails about the chat say only that there is a new message (throttled); no text, no name, no address.
 *  - Retention: chats are deleted 30 days after the recall closes (purgeChats(), in the daily job).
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

    /** [MEMBER ID => full name], the Generic Community row first. For STAFF pages only. */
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

    /**
     * What one member is called to another member: the verified Wikimedia username, else the first name, else "Member".
     * Never a full name, an email or a Member ID. [MEMBER ID => display name]
     */
    public function displayNames(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map(fn($v) => strtoupper(trim((string) $v)), $ids))));
        if (!$ids) return [];
        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $st = $this->pdo->prepare("SELECT member_id, wikimedia_username FROM member_profile WHERE username_verified_at IS NOT NULL AND member_id IN ($in)");
            $st->execute($chunk);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $u = trim(str_replace('_', ' ', (string) $r['wikimedia_username']));
                if ($u !== '') $out[strtoupper((string) $r['member_id'])] = $u;
            }
        }
        $full = [];
        foreach ($this->memberNames($ids) as $k => $v) $full[strtoupper((string) $k)] = $v;
        foreach ($ids as $id) {
            if (isset($out[$id])) continue;
            $fn = trim((string) ($full[$id] ?? ''));
            $out[$id] = $fn !== '' ? (preg_split('/\s+/u', $fn)[0] ?? 'Member') : 'Member';
        }
        return $out;
    }

    private function isStruck(string $memberId): bool
    {
        try {
            return (new MemberStrikeModel($this->pdo))->isStruck(strtoupper(trim($memberId)));
        } catch (Throwable $e) {
            $this->log('isStruck failed: ' . $e->getMessage());
            return true;   // fail closed
        }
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
            "SELECT a.tag, a.type, a.make_model, a.acquired_on, a.status, a.images_json, l.holder_type, l.custodian_member_id, p.wikimedia_username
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
            "SELECT a.tag, a.type, a.make_model, a.acquired_on, a.status, a.images_json, l.holder_type, l.custodian_member_id, p.wikimedia_username
               FROM assets a
               LEFT JOIN asset_loans l ON l.open_asset_id = a.id
               LEFT JOIN member_profile p ON p.member_id = l.holder_member_id AND p.username_verified_at IS NOT NULL
              WHERE a.tag = :t AND a.visibility = 'public' AND a.status NOT IN ('Retired','Lost')"
        );
        $st->execute([':t' => $tag]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? $this->publicRow($r) : null;
    }

    /**
     * The public "who has it" line. A holder's verified Wikimedia username only, never a name, email or Member ID.
     * While a picker has the gadget it says "Held by a member" with no username. '' when nobody has it.
     */
    private static function custodianLine(array $r): string
    {
        $type = $r['holder_type'] ?? null;
        if ($type === 'team') return 'Held by DCW Team';
        if ($type !== 'member') return '';
        if (!empty($r['custodian_member_id'])) return 'Held by a member';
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
        $out = ['basis' => null, 'struck' => false, 'defaulted' => false, 'holds' => false, 'reasons' => []];

        $out['struck'] = (new MemberStrikeModel($this->pdo))->isStruck($mid);
        $st = $this->pdo->prepare('SELECT 1 FROM asset_loans WHERE open_member_id = :m LIMIT 1');
        $st->execute([':m' => $mid]);
        $out['holds'] = $st->fetchColumn() !== false;
        $out['defaulted'] = $this->isDefaulted($mid);
        if ($out['struck']) $out['reasons'][] = 'This member is struck off.';
        if ($out['defaulted']) $out['reasons'][] = 'This member has a gadget in default, so no new loan can be made until the DCW team lifts it.';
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

    /**
     * The open loan of a gadget, for STAFF pages. Adds 'holder_name', 'exempt', 'custodian_name' (a picker who has it),
     * 'recall' (the open recall row or null), 'pickup' (the open pickup row or null), 'last_pickup' (the latest pickup,
     * open or not, so staff can see a decline), and 'picker_member_id' / 'picker_name' / 'pickup_note' from the open pickup.
     */
    public function openLoan(int $assetId): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM asset_loans WHERE open_asset_id = :a LIMIT 1');
        $st->execute([':a' => $assetId]);
        $l = $st->fetch(PDO::FETCH_ASSOC);
        if (!$l) return null;

        $rc = $this->openRecallRow((int) $l['id']);
        $pk = $rc ? $this->openPickupRow((int) $rc['id']) : null;
        $last = null;
        if ($rc) {
            $ls = $this->pdo->prepare('SELECT * FROM asset_pickups WHERE recall_id = :r ORDER BY id DESC LIMIT 1');
            $ls->execute([':r' => $rc['id']]);
            $last = $ls->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        $nm = $this->memberNames(array_filter([$l['holder_member_id'], $l['custodian_member_id'] ?? null, $pk['picker_member_id'] ?? null, $last['picker_member_id'] ?? null]));
        $l['holder_name'] = $l['holder_member_id'] ? ($nm[$l['holder_member_id']] ?? '') : '';
        $l['custodian_name'] = !empty($l['custodian_member_id']) ? ($nm[$l['custodian_member_id']] ?? '') : '';
        $l['recall'] = $rc;
        $l['default'] = $this->defaultFor((int) $l['id']);
        $l['pickup'] = $pk;
        $l['last_pickup'] = $last;
        $l['last_pickup_name'] = $last ? ($nm[$last['picker_member_id']] ?? '') : '';
        $l['picker_member_id'] = $pk['picker_member_id'] ?? null;
        $l['picker_name'] = $pk ? ($nm[$pk['picker_member_id']] ?? '') : '';
        $l['pickup_note'] = $pk['note'] ?? null;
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

    /** All loans (or only open ones) for the staff "Loans" list. Rows also carry 'custodian_name' when a picker has the gadget. */
    public function loansList(bool $openOnly = true): array
    {
        $sql = 'SELECT l.*, a.tag, a.make_model, a.type, (SELECT d.status FROM asset_defaults d WHERE d.loan_id = l.id) AS default_status FROM asset_loans l JOIN assets a ON a.id = l.asset_id'
             . ($openOnly ? " WHERE l.status <> 'Returned'" : '') . ' ORDER BY l.id DESC LIMIT 500';
        $rows = $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        $names = $this->memberNames(array_filter(array_merge(array_column($rows, 'holder_member_id'), array_column($rows, 'custodian_member_id'))));
        foreach ($rows as &$r) {
            $r['holder_name'] = $r['holder_member_id'] ? ($names[$r['holder_member_id']] ?? '') : '';
            $r['custodian_name'] = !empty($r['custodian_member_id']) ? ($names[$r['custodian_member_id']] ?? '') : '';
            $r['exempt'] = $r['status'] !== 'Returned' && $this->holderIsExempt($r);
        }
        unset($r);
        return $rows;
    }

    /**
     * All loans of one member (as holder), newest first, for the MEMBER's own page. Only the columns the page needs are
     * selected (no staff names, no handover_by, no picker Member ID). Extra keys:
     *   'with_picker'  true while a picker has confirmed collection ("DCW will receive it from them")
     *   'pickup'       the open pickup as the holder may see it: id, status, note, handed_over (bool), picker_name (display name); or null
     */
    public function loansForMember(string $memberId): array
    {
        $st = $this->pdo->prepare(
            "SELECT l.id, l.asset_id, l.holder_type, l.status, l.purpose, l.issued_on, l.due_back_on, l.condition_at_issue, l.accessories,
                    l.agreement_version, l.agreement_ack_at, l.recall_reason, l.recall_requested_at, l.recall_due_on, l.returned_at,
                    l.custodian_member_id, l.custody_since, a.tag, a.make_model, a.type
               FROM asset_loans l JOIN assets a ON a.id = l.asset_id
              WHERE l.holder_type = 'member' AND l.holder_member_id = :m ORDER BY l.id DESC"
        );
        $st->execute([':m' => strtoupper(trim($memberId))]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['with_picker'] = $r['status'] === 'Active' && !empty($r['custodian_member_id']);
            $r['pickup'] = null;
            if ($r['status'] !== 'Returned' && $r['recall_requested_at'] !== null) {
                $rc = $this->openRecallRow((int) $r['id']);
                $pk = $rc ? $this->openPickupRow((int) $rc['id']) : null;
                if ($pk) {
                    $dn = $this->displayNames([$pk['picker_member_id']]);
                    $r['pickup'] = ['id' => (int) $pk['id'], 'status' => (string) $pk['status'], 'note' => (string) $pk['note'],
                                    'handed_over' => $pk['handed_over_at'] !== null, 'picker_name' => $dn[strtoupper((string) $pk['picker_member_id'])] ?? 'A DCW member'];
                }
            }
            unset($r['custodian_member_id']);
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
            if ($el['defaulted']) return ['ok' => false, 'error' => 'This member has a gadget in default, so no gadget can be issued until the default is lifted.'];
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
     * Record the return of a gadget (handed back in person, by the holder or by the picker who collected it).
     * $in: condition_at_return, outcome (In stock, Under repair or Retired), note. A damaged gadget cannot go straight
     * back to stock. Closes the recall and marks a collected pickup as Delivered.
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

        $from = null;   // the picker, when the gadget came back through one
        $this->pdo->beginTransaction();
        try {
            $st = $this->pdo->prepare('SELECT * FROM asset_loans WHERE id = :id FOR UPDATE');
            $st->execute([':id' => $loanId]);
            $l = $st->fetch(PDO::FETCH_ASSOC);
            if (!$l || $l['status'] === 'Returned') { $this->pdo->rollBack(); return ['ok' => false, 'error' => 'That loan is already closed.']; }
            if (!empty($l['custodian_member_id'])) $from = strtoupper((string) $l['custodian_member_id']);

            $this->pdo->prepare(
                "UPDATE asset_loans SET status = 'Returned', open_asset_id = NULL, open_member_id = NULL, return_method = COALESCE(return_method, 'handover'),
                        returned_at = :n, received_by = :by, condition_at_return = :c, return_note = :note WHERE id = :id"
            )->execute([':n' => gmdate('Y-m-d H:i:s'), ':by' => $actor, ':c' => $cond, ':note' => $note !== '' ? $note : null, ':id' => $loanId]);
            $this->pdo->prepare('UPDATE assets SET status = :s, condition_now = :c' . ($outcome === 'Retired' ? ", visibility = 'hidden'" : '') . ' WHERE id = :id')
                ->execute([':s' => $outcome, ':c' => $cond, ':id' => $l['asset_id']]);
            $this->pdo->prepare('DELETE FROM asset_reports WHERE loan_id = :l AND submitted_at IS NULL')->execute([':l' => $loanId]);
            $this->closeRecallRecords($loanId, 'Completed', true, $actor);
            $this->event((int) $l['asset_id'], $loanId, 'received',
                'Condition on return: ' . $cond . ' (at issue: ' . $l['condition_at_issue'] . '). Now: ' . $outcome
                . ($from ? '. Received from the picker ' . $from : '') . ($note !== '' ? '. ' . $note : ''), $actor);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->log('receive failed: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not record the return.'];
        }

        $loan = $this->getLoan($loanId);
        $this->audit($actor, 'assets.receive', (string) ($loan['tag'] ?? ('#' . $loanId)), $cond . ' -> ' . $outcome . ($from ? ' (from picker ' . $from . ')' : ''));
        $emailed = null;
        if ($loan && $loan['holder_type'] === 'member') {
            $emailed = $this->mailMember((string) $loan['holder_member_id'], 'sendAssetReturned', [(string) $loan['tag'], (string) $loan['make_model']]);
        }
        if ($loan && $from) {
            $this->mailMember($from, 'sendAssetPickupUpdate', [(string) $loan['tag'], 'delivered', '']);
        }
        return ['ok' => true, 'emailed' => $emailed];
    }

    /**
     * Inside a transaction: close the recall row and the open pickup of a loan.
     * $delivered true (the gadget reached DCW): recall Completed, a Collected pickup becomes Delivered.
     * $delivered false (the loan was closed as lost): recall Completed, a Collected pickup stays Collected, others Cleared.
     */
    private function closeRecallRecords(int $loanId, string $recallStatus, bool $delivered, string $by): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $this->pdo->prepare("UPDATE asset_recalls SET status = :s, closed_at = :n WHERE loan_id = :l AND status = 'Open'")
            ->execute([':s' => $recallStatus, ':n' => $now, ':l' => $loanId]);
        $args = [':by' => $by, ':n2' => $now, ':l' => $loanId];
        $sql = 'UPDATE asset_pickups SET ';
        if ($delivered) { $sql .= "delivered_at = IF(status = 'Collected', :n1, delivered_at), "; $args[':n1'] = $now; }
        $sql .= "closed_by = :by, closed_at = :n2, open_recall_id = NULL, status = IF(status = 'Collected', '" . ($delivered ? 'Delivered' : 'Collected') . "', 'Cleared')"
              . ' WHERE loan_id = :l AND open_recall_id IS NOT NULL';
        $this->pdo->prepare($sql)->execute($args);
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
        if ($el['defaulted']) return ['ok' => false, 'error' => 'You cannot request a gadget while an earlier gadget is in default. Please write to DCW Support using Talk to DCW Support and explain what happened.'];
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
            if ($el['defaulted']) return ['ok' => false, 'error' => 'This member has a gadget in default, so the request cannot be approved.'];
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
    // already open for someone who has since become an owner is deleted. A loan that has been recalled, or that a picker
    // has collected, is skipped too (its holder's reporting duty is over). The member has REPORT_DAYS to answer.
    // Reminders go out once each: when the report opens, 7 days before it is due, on the due date, 7 and 14 days late.
    // At 14 days late staff get one alert (claimed separately, so it is sent once even if the member's email keeps failing).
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
            if (!empty($l['recall_requested_at']) || !empty($l['custodian_member_id'])) continue;   // recalled, or a picker has it
            if ($this->holderIsExempt($l)) { $del->execute([':l' => $l['id']]); $cancelled += $del->rowCount(); continue; }
            if ((string) $l['issued_on'] >= $q['start']) continue;   // issued this quarter: first report next quarter
            $ins->execute([':l' => $l['id'], ':p' => $q['period'], ':d' => $due]);
            $created += $ins->rowCount();
        }
        return ['created' => $created, 'cancelled' => $cancelled];
    }

    /** Claim one staff alert, once: true only the first time for this loan, kind and ref. */
    private function claimOnce(int $loanId, string $kind, string $ref): bool
    {
        $st = $this->pdo->prepare('INSERT IGNORE INTO asset_reminders (loan_id, kind, ref, sent_at) VALUES (:l, :k, :r, :n)');
        $st->execute([':l' => $loanId, ':k' => $kind, ':r' => mb_substr($ref, 0, 20), ':n' => gmdate('Y-m-d H:i:s')]);
        return $st->rowCount() === 1;
    }

    /**
     * Send the reminder each open report has reached, once. If the job was down for days only the latest stage is
     * emailed (earlier ones are recorded without an email). Loans that are recalled, or that a picker holds, get none.
     * A failed email is tried again the next day; the last stage is tried again for 3 days, then given up and written
     * to the app log. The staff alert at 14 days late is claimed on its own, so it goes out once whatever happens to
     * the member's email.
     * @return array{sent:int, escalations:list<array>}
     */
    public function sendReminders(): array
    {
        $todayStr = $this->today();
        $today = new DateTimeImmutable($todayStr);
        $rows = $this->pdo->query(
            "SELECT r.id, r.loan_id, r.period, r.due_on, l.holder_member_id, a.tag, a.make_model
               FROM asset_reports r JOIN asset_loans l ON l.id = r.loan_id JOIN assets a ON a.id = l.asset_id
              WHERE r.submitted_at IS NULL AND l.status = 'Active' AND l.holder_type = 'member'
                AND l.recall_requested_at IS NULL AND l.custodian_member_id IS NULL"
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

            if ($idx === 4 && $this->claimOnce((int) $r['loan_id'], 'report_late_14_staff', (string) $r['period'])) {
                $escal[] = ['tag' => (string) $r['tag'], 'gadget' => (string) $r['make_model'], 'member_id' => (string) $r['holder_member_id'],
                            'name' => $names[$r['holder_member_id']] ?? '', 'due' => date('j M Y', strtotime((string) $r['due_on']))];
            }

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
            if ($ok) { $sent++; continue; }
            if ($idx < 4 || $today < $due->modify('+17 days')) {
                $drop->execute([':l' => $r['loan_id'], ':k' => $top, ':r' => $r['period']]);   // try again tomorrow
            } else {
                $this->log('report reminder email to ' . $r['holder_member_id'] . ' (' . $r['tag'] . ', ' . $r['period'] . ') failed for 3 days; giving up');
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
        $chat = $this->chatEscalations();
        $flags = $this->defaultFlags();
        $out['default_flags'] = count($flags);
        $out['agreement_notices'] = $this->agreementUpdateNotices();
        $chat = array_merge($chat, $flags);
        $out['chat_alerts'] = count($chat);
        $out['chats_purged'] = $this->purgeChats();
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
        if ($chat) {
            try {
                require_once __DIR__ . '/../includes/mailer.php';
                $emails = $this->staffEmails();
                if ($emails) Mailer::sendAssetStaffChatAlert($emails, $chat);
            } catch (Throwable $e) {
                $this->log('staff chat alert failed: ' . $e->getMessage());
            }
        }
        return $out;
    }


    // ======================================================================================================
    // Phase 3: recalls, lost on loan, returns, export
    // ======================================================================================================
    //
    // Staff recall a gadget (reason + due date, 7 days by default). The gadget becomes "Return requested", an
    // asset_recalls row is opened, and the holder is emailed and sees a banner in My gadgets with the recall chat.
    // Staff can ask another member to collect it (assignPickup, below). Staff record the return with receive().
    // Reminders: 2 days before the due date, the day after, and 7 days after (that last one also alerts the owners).
    // They go to whoever has the gadget: the holder, or the picker once the picker has collected it.
    // A recall can be cancelled (not after a collection: reverse that first). Every type is handover-only today.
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

    private function openRecallRow(int $loanId): ?array
    {
        $st = $this->pdo->prepare("SELECT * FROM asset_recalls WHERE loan_id = :l AND status = 'Open' ORDER BY id DESC LIMIT 1");
        $st->execute([':l' => $loanId]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function openPickupRow(int $recallId): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM asset_pickups WHERE open_recall_id = :r LIMIT 1');
        $st->execute([':r' => $recallId]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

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
        $now = gmdate('Y-m-d H:i:s');
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('SELECT id FROM assets WHERE id = :id FOR UPDATE')->execute([':id' => $l0['asset_id']]);
            $st = $this->pdo->prepare('SELECT * FROM asset_loans WHERE id = :id FOR UPDATE');
            $st->execute([':id' => $loanId]);
            $l = $st->fetch(PDO::FETCH_ASSOC);
            if (!$l || $l['status'] !== 'Active') { $this->pdo->rollBack(); return ['ok' => false, 'error' => 'Only an active loan can be recalled.']; }
            if ($l['recall_requested_at'] !== null) { $this->pdo->rollBack(); return ['ok' => false, 'error' => 'This gadget has already been recalled.']; }

            $this->pdo->prepare('UPDATE asset_loans SET recall_reason = :r, recall_requested_at = :n, recall_requested_by = :by, recall_due_on = :d WHERE id = :id')
                ->execute([':r' => $reason, ':n' => $now, ':by' => $actor, ':d' => $dueOn, ':id' => $loanId]);
            $this->pdo->prepare("INSERT INTO asset_recalls (loan_id, reason, requested_at, requested_by, due_on) VALUES (:l, :r, :n, :by, :d)")
                ->execute([':l' => $loanId, ':r' => $reason, ':n' => $now, ':by' => $actor, ':d' => $dueOn]);
            $this->pdo->prepare("UPDATE assets SET status = 'Return requested' WHERE id = :id AND status = 'Issued'")->execute([':id' => $l0['asset_id']]);
            $this->pdo->prepare('INSERT IGNORE INTO asset_reminders (loan_id, kind, ref, sent_at) VALUES (:l, :k, :r, :n)')
                ->execute([':l' => $loanId, ':k' => 'recall_notice', ':r' => $dueOn, ':n' => $now]);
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
                [(string) $l0['tag'], (string) $l0['make_model'], date('j M Y', strtotime($dueOn)), self::RECALL_REASONS[$reason], (int) ($l0['agreement_version'] ?? 0) >= self::DEFAULT_MIN_AGREEMENT]);
        }
        return ['ok' => true, 'emailed' => $emailed];
    }

    /**
     * Staff withdraw a recall. The gadget goes back to "Issued". Refused once a picker has collected it (reverse that first).
     * The open pickup is cleared and the picker is told. The chat is kept until the retention job deletes it.
     */
    public function cancelRecall(int $loanId, string $actor): array
    {
        $l0 = $this->getLoan($loanId);
        if (!$l0) return ['ok' => false, 'error' => 'That loan no longer exists.'];
        $pickerToTell = null;
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('SELECT id FROM assets WHERE id = :id FOR UPDATE')->execute([':id' => $l0['asset_id']]);
            $st = $this->pdo->prepare('SELECT * FROM asset_loans WHERE id = :id FOR UPDATE');
            $st->execute([':id' => $loanId]);
            $l = $st->fetch(PDO::FETCH_ASSOC);
            if (!$l || $l['status'] !== 'Active' || $l['recall_requested_at'] === null) { $this->pdo->rollBack(); return ['ok' => false, 'error' => 'There is no recall to cancel.']; }
            if (!empty($l['custodian_member_id'])) {
                $this->pdo->rollBack();
                return ['ok' => false, 'error' => 'A picker has already collected the gadget. Reverse the collection first, or record the return.'];
            }
            $rc = $this->openRecallRow($loanId);
            $pk = $rc ? $this->openPickupRow((int) $rc['id']) : null;
            if ($pk) $pickerToTell = (string) $pk['picker_member_id'];

            $this->pdo->prepare("UPDATE asset_loans SET recall_reason = NULL, recall_requested_at = NULL, recall_requested_by = NULL, recall_due_on = NULL,
                    return_method = NULL, return_tracking = NULL, handover_proposal = NULL, picker_member_id = NULL, pickup_note = NULL, pickup_set_at = NULL
                    WHERE id = :id")->execute([':id' => $loanId]);
            $this->pdo->prepare("UPDATE assets SET status = 'Issued' WHERE id = :id AND status = 'Return requested'")->execute([':id' => $l0['asset_id']]);
            $this->pdo->prepare("DELETE FROM asset_reminders WHERE loan_id = :l AND kind LIKE 'recall\\_%'")->execute([':l' => $loanId]);
            $this->closeRecallRecords($loanId, 'Cancelled', false, $actor);
            $this->event((int) $l0['asset_id'], $loanId, 'recall_cancelled', '', $actor);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->log('cancelRecall failed: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not cancel the recall.'];
        }
        $this->audit($actor, 'assets.recall_cancel', (string) $l0['tag'], '');
        if ($pickerToTell) $this->mailMember($pickerToTell, 'sendAssetPickupUpdate', [(string) $l0['tag'], 'cancelled', '']);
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
            $this->closeRecallRecords($loanId, 'Completed', false, $actor);
            $with = !empty($l0['custodian_member_id']) ? ' (with the picker ' . strtoupper((string) $l0['custodian_member_id']) . ')' : '';
            $this->event((int) $l0['asset_id'], $loanId, 'lost', mb_substr($note, 0, 400) . $with, $actor);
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
     * Daily: remind whoever has a recalled gadget (the holder, or the picker once they have collected it), once each:
     * 2 days before the due date, the day after, and 7 days after. Only the latest stage is emailed if the job was down.
     * A recall made within 2 days of the due date skips the "soon" stage (the notice already gave the date).
     * The owners' alert at 7 days after is claimed on its own, so it goes out once. A failed email is tried again the next
     * day; the last stage for 3 days, then it is given up and logged.
     * @return array{sent:int, final:list<array>}
     */
    public function sendRecallReminders(): array
    {
        $today = new DateTimeImmutable($this->today());
        $rows = $this->pdo->query(
            "SELECT l.id, l.holder_member_id, l.custodian_member_id, l.recall_due_on, l.recall_reason, l.recall_requested_at, l.agreement_version, a.tag, a.make_model
               FROM asset_loans l JOIN assets a ON a.id = l.asset_id
              WHERE l.status = 'Active' AND l.recall_requested_at IS NOT NULL AND l.holder_type = 'member'"
        )->fetchAll(PDO::FETCH_ASSOC);

        $have = $this->pdo->prepare('SELECT kind FROM asset_reminders WHERE loan_id = :l AND ref = :r');
        $claim = $this->pdo->prepare('INSERT IGNORE INTO asset_reminders (loan_id, kind, ref, sent_at) VALUES (:l, :k, :r, :n)');
        $drop = $this->pdo->prepare('DELETE FROM asset_reminders WHERE loan_id = :l AND kind = :k AND ref = :r');
        $names = $this->memberNames(array_merge(array_column($rows, 'holder_member_id'), array_filter(array_column($rows, 'custodian_member_id'))));
        $sent = 0; $final = [];

        foreach ($rows as $r) {
            $due = new DateTimeImmutable((string) $r['recall_due_on']);
            $idx = -1;
            if ($today >= $due->modify('-2 days')) $idx = 0;
            if ($today >  $due)                    $idx = 1;
            if ($today >= $due->modify('+7 days')) $idx = 2;
            if ($idx < 0) continue;

            $ref = (string) $r['recall_due_on'];
            $target = !empty($r['custodian_member_id']) ? (string) $r['custodian_member_id'] : (string) $r['holder_member_id'];

            if ($idx === 2 && $this->claimOnce((int) $r['id'], 'recall_final_staff', $ref)) {
                $final[] = ['tag' => (string) $r['tag'], 'gadget' => (string) $r['make_model'], 'member_id' => $target,
                            'name' => ($names[$target] ?? '') . (!empty($r['custodian_member_id']) ? ' (collector)' : ''), 'due' => date('j M Y', strtotime($ref))];
            }

            $reqDay = new DateTimeImmutable(substr((string) $r['recall_requested_at'], 0, 10));
            if ($idx === 0 && $reqDay >= $due->modify('-2 days')) continue;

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

            $ok = $this->mailMember($target, 'sendAssetRecallReminder', [(string) $r['tag'], self::RECALL_MAIL[$top], date('j M Y', strtotime($ref)), empty($r['custodian_member_id']) && (int) $r['agreement_version'] >= self::DEFAULT_MIN_AGREEMENT]);
            if ($ok) { $sent++; continue; }
            if ($idx < 2 || $today < $due->modify('+10 days')) {
                $drop->execute([':l' => $r['id'], ':k' => $top, ':r' => $ref]);   // try again tomorrow
            } else {
                $this->log('recall reminder email to ' . $target . ' (' . $r['tag'] . ') failed for 3 days; giving up');
            }
        }
        return ['sent' => $sent, 'final' => $final];
    }

    // ---- Moving existing loans to the current agreement -------------------------------------------------
    //
    // A member's loan keeps the agreement version they accepted. A newer version binds them only if they accept it, so the
    // member gets a banner, a dashboard alert and one email, and accepts in one tap. Not accepting changes nothing about the
    // loan, except that clauses added since (the default clause) do not apply to it. A loan with an open recall is left alone:
    // accepting then would make the default clause apply to a recall that was already under way.
    // Accepting overwrites the loan's version and time, so the earlier acceptance is kept in asset_events.

    /** Active member loans still on an older agreement, with no recall open. Each row: id, tag, make_model, agreement_version. */
    public function agreementUpdateDue(string $memberId = ''): array
    {
        try {
            $sql = "SELECT l.id, l.holder_member_id, l.agreement_version, a.tag, a.make_model
                      FROM asset_loans l JOIN assets a ON a.id = l.asset_id
                     WHERE l.status = 'Active' AND l.holder_type = 'member' AND l.recall_requested_at IS NULL
                       AND COALESCE(l.agreement_version, 0) < :v";
            $args = [':v' => ASSET_AGREEMENT_VERSION];
            if ($memberId !== '') { $sql .= ' AND l.holder_member_id = :m'; $args[':m'] = strtoupper(trim($memberId)); }
            $st = $this->pdo->prepare($sql . ' ORDER BY l.id');
            $st->execute($args);
            return $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            $this->log('agreementUpdateDue failed: ' . $e->getMessage());
            return [];
        }
    }

    /** The holder accepts the current agreement for their own open loan (no recall open, older version). */
    public function reacceptAgreement(int $loanId, string $memberId): array
    {
        $mid = strtoupper(trim($memberId));
        $st = $this->pdo->prepare('SELECT agreement_version FROM asset_loans WHERE id = :id');
        $st->execute([':id' => $loanId]);
        $old = $st->fetchColumn();
        $st = $this->pdo->prepare(
            "UPDATE asset_loans SET agreement_version = :v, agreement_ack_at = :n
              WHERE id = :id AND holder_type = 'member' AND holder_member_id = :m AND status = 'Active'
                AND recall_requested_at IS NULL AND COALESCE(agreement_version, 0) < :v2"
        );
        $st->execute([':v' => ASSET_AGREEMENT_VERSION, ':v2' => ASSET_AGREEMENT_VERSION, ':n' => gmdate('Y-m-d H:i:s'), ':id' => $loanId, ':m' => $mid]);
        if ($st->rowCount() !== 1) return ['ok' => false, 'error' => 'There is no updated agreement to accept for this loan.'];
        $loan = $this->getLoan($loanId);
        if ($loan) $this->event((int) $loan['asset_id'], $loanId, 'agreement_updated', 'Agreement v' . (int) $old . ' replaced by v' . ASSET_AGREEMENT_VERSION . ', accepted by the holder', $mid);
        return ['ok' => true];
    }

    /** Daily: one email per loan per agreement version asking the holder to review and accept. Retried next day if the send fails. */
    public function agreementUpdateNotices(): int
    {
        $sent = 0;
        foreach ($this->agreementUpdateDue() as $l) {
            $ref = 'v' . ASSET_AGREEMENT_VERSION;
            if (!$this->claimOnce((int) $l['id'], 'agreement_update', $ref)) continue;
            if ($this->mailMember((string) $l['holder_member_id'], 'sendAssetAgreementUpdate', [(string) $l['tag']])) { $sent++; continue; }
            $this->pdo->prepare("DELETE FROM asset_reminders WHERE loan_id = :l AND kind = 'agreement_update' AND ref = :r")->execute([':l' => $l['id'], ':r' => $ref]);
        }
        return $sent;
    }

    // ======================================================================================================
    // Phase 3d: overdue recalls, reminders and default
    // ======================================================================================================
    //
    // Staff can remind a holder whose recalled gadget is overdue (once per 24 hours). 3 days after the due date the daily
    // job FLAGS the loan for staff (it never decides). A staff member then confirms the default (reason required) or
    // dismisses the flag. A default blocks new loans, approvals and pickups for that member, is recorded on their profile
    // (staff only) and never expires on its own: staff lift it after the member writes to DCW Support. Only loans accepted
    // under agreement version DEFAULT_MIN_AGREEMENT or later can be flagged: an older agreement has no such clause. The recall must also have been
    // made AFTER the holder accepted that agreement, so accepting v3 late never makes an earlier recall count.
    // A gadget a collector has confirmed is no longer the holder's, so it is never flagged.

    public const DEFAULT_AFTER_DAYS      = 3;
    public const DEFAULT_MIN_AGREEMENT   = 3;
    public const REMIND_COOLDOWN_HOURS   = 24;

    /** True while the member has a confirmed, unlifted default. Fails OPEN if the table is missing (logged), so a missed migration cannot lock everyone out. */
    public function isDefaulted(string $memberId): bool
    {
        try {
            $st = $this->pdo->prepare("SELECT 1 FROM asset_defaults WHERE member_id = :m AND status = 'Defaulted' LIMIT 1");
            $st->execute([':m' => strtoupper(trim($memberId))]);
            return $st->fetchColumn() !== false;
        } catch (Throwable $e) {
            $this->log('isDefaulted failed: ' . $e->getMessage());
            return false;
        }
    }

    /** The default record of one loan, or null. */
    public function defaultFor(int $loanId): ?array
    {
        try {
            $st = $this->pdo->prepare('SELECT * FROM asset_defaults WHERE loan_id = :l');
            $st->execute([':l' => $loanId]);
            return $st->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (Throwable $e) {
            $this->log('defaultFor failed: ' . $e->getMessage());
            return null;
        }
    }

    /** Every default record of one member, newest first, for the member's profile (staff only). */
    public function defaultsForMember(string $memberId): array
    {
        try {
            $st = $this->pdo->prepare(
                'SELECT d.*, a.tag, a.make_model FROM asset_defaults d JOIN asset_loans l ON l.id = d.loan_id JOIN assets a ON a.id = l.asset_id
                  WHERE d.member_id = :m ORDER BY d.id DESC'
            );
            $st->execute([':m' => strtoupper(trim($memberId))]);
            return $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            $this->log('defaultsForMember failed: ' . $e->getMessage());
            return [];
        }
    }

    /** What the MEMBER may see about their own defaults: only confirmed, unlifted ones (tag, gadget, since). */
    public function memberDefaultState(string $memberId): array
    {
        try {
            $st = $this->pdo->prepare(
                "SELECT a.tag, a.make_model, d.decided_at FROM asset_defaults d JOIN asset_loans l ON l.id = d.loan_id JOIN assets a ON a.id = l.asset_id
                  WHERE d.member_id = :m AND d.status = 'Defaulted' ORDER BY d.id DESC"
            );
            $st->execute([':m' => strtoupper(trim($memberId))]);
            return $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            $this->log('memberDefaultState failed: ' . $e->getMessage());
            return [];
        }
    }

    /** Flagged and confirmed defaults, oldest first, for the staff Loans view. Each row: default fields, tag, make_model, asset_id, loan_status, member_name. */
    public function defaultsToAct(): array
    {
        try {
            $rows = $this->pdo->query(
                "SELECT d.*, a.tag, a.make_model, a.id AS asset_id, l.status AS loan_status
                   FROM asset_defaults d JOIN asset_loans l ON l.id = d.loan_id JOIN assets a ON a.id = l.asset_id
                  WHERE d.status IN ('Flagged','Defaulted') ORDER BY (d.status = 'Flagged') DESC, d.id ASC LIMIT 200"
            )->fetchAll(PDO::FETCH_ASSOC);
            $names = $this->memberNames(array_column($rows, 'member_id'));
            foreach ($rows as &$r) $r['member_name'] = $names[$r['member_id']] ?? '';
            unset($r);
            return $rows;
        } catch (Throwable $e) {
            $this->log('defaultsToAct failed: ' . $e->getMessage());
            return [];
        }
    }

    /** Flags waiting for a staff decision, for the staff attention badge. */
    public function defaultsAwaitingStaffCount(): int
    {
        try {
            return (int) $this->pdo->query("SELECT COUNT(*) FROM asset_defaults WHERE status = 'Flagged'")->fetchColumn();
        } catch (Throwable $e) {
            $this->log('defaultsAwaitingStaffCount failed: ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * Daily: flag recalled loans still with their holder DEFAULT_AFTER_DAYS after the due date. Once per loan. Returns the staff
     * alert rows (tag, gadget, issue) for the loans flagged now.
     */
    public function defaultFlags(): array
    {
        $out = [];
        try {
            $today = new DateTimeImmutable($this->today());
            $st = $this->pdo->prepare(
                "SELECT r.id AS recall_id, l.id AS loan_id, l.holder_member_id, r.due_on, a.tag, a.make_model,
                        EXISTS(SELECT 1 FROM asset_loan_messages m WHERE m.recall_id = r.id AND m.sender IN ('holder','member') AND m.hidden_at IS NULL) AS replied
                   FROM asset_recalls r JOIN asset_loans l ON l.id = r.loan_id JOIN assets a ON a.id = l.asset_id
                  WHERE r.status = 'Open' AND l.status = 'Active' AND l.holder_type = 'member' AND l.custodian_member_id IS NULL
                    AND l.agreement_version >= :v AND l.agreement_ack_at IS NOT NULL AND r.requested_at > l.agreement_ack_at AND r.due_on <= :cut"
            );
            $st->execute([':v' => self::DEFAULT_MIN_AGREEMENT, ':cut' => $today->modify('-' . self::DEFAULT_AFTER_DAYS . ' days')->format('Y-m-d')]);
            $ins = $this->pdo->prepare("INSERT IGNORE INTO asset_defaults (loan_id, recall_id, member_id, status, flagged_at) VALUES (:l, :r, :m, 'Flagged', :n)");
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $ins->execute([':l' => $r['loan_id'], ':r' => $r['recall_id'], ':m' => $r['holder_member_id'], ':n' => gmdate('Y-m-d H:i:s')]);
                if ($ins->rowCount() !== 1) continue;
                $late = (int) $today->diff(new DateTimeImmutable((string) $r['due_on']))->days;
                $out[] = ['tag' => (string) $r['tag'], 'gadget' => (string) $r['make_model'],
                          'issue' => 'Overdue by ' . $late . ' days and ' . ($r['replied'] ? 'the holder has written in the thread' : 'the holder has not replied') . '. Confirm or dismiss the default'];
            }
        } catch (Throwable $e) {
            $this->log('defaultFlags failed: ' . $e->getMessage());
        }
        return $out;
    }

    /** Load a default row and its gadget for a decision, locked. Caller owns the transaction. */
    private function lockedDefault(int $loanId): ?array
    {
        $st = $this->pdo->prepare(
            'SELECT d.*, l.asset_id, a.tag FROM asset_defaults d JOIN asset_loans l ON l.id = d.loan_id JOIN assets a ON a.id = l.asset_id WHERE d.loan_id = :l FOR UPDATE'
        );
        $st->execute([':l' => $loanId]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Staff confirm a flagged default. $reason is internal (recorded on the profile) and required. */
    public function confirmDefault(int $loanId, string $actor, string $reason): array
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 500) return ['ok' => false, 'error' => 'Say why you are recording this default (up to 500 characters). It is kept on the member\'s profile.'];
        $this->pdo->beginTransaction();
        try {
            $d = $this->lockedDefault($loanId);
            if (!$d || $d['status'] !== 'Flagged') { $this->pdo->rollBack(); return ['ok' => false, 'error' => 'There is no flagged default on this loan waiting for a decision.']; }
            $this->pdo->prepare("UPDATE asset_defaults SET status = 'Defaulted', decided_at = :n, decided_by = :a, reason = :r WHERE id = :id")
                ->execute([':n' => gmdate('Y-m-d H:i:s'), ':a' => mb_substr($actor, 0, 255), ':r' => $reason, ':id' => $d['id']]);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->log('confirmDefault failed: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not save that. Please try again.'];
        }
        $this->event((int) $d['asset_id'], $loanId, 'default_confirmed', $reason, $actor);
        $this->audit($actor, 'asset_default_confirmed', (string) $d['tag'], $reason);
        if ($rc = $this->openRecallRow($loanId)) $this->systemMessage($loanId, (int) $rc['id'], null, 'The DCW team has recorded this loan as in default. New gadget loans are on hold until the DCW team lifts it.');
        $emailed = $this->mailMember((string) $d['member_id'], 'sendAssetDefaultNotice', [(string) $d['tag']]);
        return ['ok' => true, 'emailed' => $emailed];
    }

    /** Staff decide a flag is not a default. */
    public function dismissDefault(int $loanId, string $actor, string $note): array
    {
        $note = trim($note);
        if ($note === '' || mb_strlen($note) > 500) return ['ok' => false, 'error' => 'Say why this is not a default (up to 500 characters).'];
        $this->pdo->beginTransaction();
        try {
            $d = $this->lockedDefault($loanId);
            if (!$d || $d['status'] !== 'Flagged') { $this->pdo->rollBack(); return ['ok' => false, 'error' => 'There is no flagged default on this loan waiting for a decision.']; }
            $this->pdo->prepare("UPDATE asset_defaults SET status = 'Dismissed', decided_at = :n, decided_by = :a, reason = :r WHERE id = :id")
                ->execute([':n' => gmdate('Y-m-d H:i:s'), ':a' => mb_substr($actor, 0, 255), ':r' => $note, ':id' => $d['id']]);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->log('dismissDefault failed: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not save that. Please try again.'];
        }
        $this->event((int) $d['asset_id'], $loanId, 'default_dismissed', $note, $actor);
        $this->audit($actor, 'asset_default_dismissed', (string) $d['tag'], $note);
        return ['ok' => true];
    }

    /**
     * Staff lift a confirmed default. A default never expires by itself: the member writes to DCW Support first, and $note
     * records what they said or what staff decided. Returning the gadget does NOT lift it.
     */
    public function clearDefault(int $loanId, string $actor, string $note): array
    {
        $note = trim($note);
        if ($note === '' || mb_strlen($note) > 500) return ['ok' => false, 'error' => 'Record what the member told DCW Support, or why you are lifting it (up to 500 characters).'];
        $this->pdo->beginTransaction();
        try {
            $d = $this->lockedDefault($loanId);
            if (!$d || $d['status'] !== 'Defaulted') { $this->pdo->rollBack(); return ['ok' => false, 'error' => 'This loan has no default to lift.']; }
            $this->pdo->prepare("UPDATE asset_defaults SET status = 'Cleared', cleared_at = :n, cleared_by = :a, clear_note = :c WHERE id = :id")
                ->execute([':n' => gmdate('Y-m-d H:i:s'), ':a' => mb_substr($actor, 0, 255), ':c' => $note, ':id' => $d['id']]);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->log('clearDefault failed: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not save that. Please try again.'];
        }
        $this->event((int) $d['asset_id'], $loanId, 'default_cleared', $note, $actor);
        $this->audit($actor, 'asset_default_cleared', (string) $d['tag'], $note);
        $emailed = $this->mailMember((string) $d['member_id'], 'sendAssetDefaultCleared', [(string) $d['tag']]);
        return ['ok' => true, 'emailed' => $emailed];
    }

    /** Staff remind the holder of an overdue recall. Once per REMIND_COOLDOWN_HOURS. @return array{ok:bool, error?:string} */
    public function remindHolder(int $loanId, string $actor): array
    {
        $l = $this->recalledMemberLoan($loanId);
        if (!$l) return ['ok' => false, 'error' => 'There is no recalled loan to a member here.'];
        if (!empty($l['custodian_member_id'])) return ['ok' => false, 'error' => 'The collector has the gadget now, so the holder is no longer the one to remind.'];
        $due = (string) $l['recall_due_on'];
        $today = $this->today();
        if ($due === '' || $due >= $today) return ['ok' => false, 'error' => 'This recall is not overdue yet.'];

        // The database's own clock does the sums, so a server time zone cannot skew the cooldown.
        $st = $this->pdo->prepare("SELECT TIMESTAMPDIFF(SECOND, MAX(created_at), NOW()) FROM asset_events WHERE loan_id = :l AND event = 'holder_reminded'");
        $st->execute([':l' => $loanId]);
        $ago = $st->fetchColumn();
        if ($ago !== false && $ago !== null) {
            $wait = self::REMIND_COOLDOWN_HOURS * 3600 - (int) $ago;
            if ($wait > 0) return ['ok' => false, 'error' => 'The holder was reminded recently. You can remind them again in about ' . max(1, (int) ceil($wait / 3600)) . ' hour(s).'];
        }
        $ts = $this->pdo->prepare('SELECT tag FROM assets WHERE id = :a');
        $ts->execute([':a' => $l['asset_id']]);
        $tag = (string) $ts->fetchColumn();
        $daysLate = (int) (new DateTimeImmutable($today))->diff(new DateTimeImmutable($due))->days;
        $policy = (int) ($l['agreement_version'] ?? 0) >= self::DEFAULT_MIN_AGREEMENT;
        $ok = $this->mailMember((string) $l['holder_member_id'], 'sendAssetOverdueReminder', [$tag, date('j M Y', strtotime($due)), $daysLate, $policy]);
        if (!$ok) return ['ok' => false, 'error' => 'The reminder email could not be sent. Please try again later or tell the holder directly.'];
        $this->event((int) $l['asset_id'], $loanId, 'holder_reminded', $daysLate . ' days overdue', $actor);
        if ($rc = $this->openRecallRow($loanId)) $this->systemMessage($loanId, (int) $rc['id'], null, 'The DCW team sent the holder a reminder that the gadget is overdue.');
        return ['ok' => true];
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


    // ======================================================================================================
    // Phase 3c: the recall chat
    // ======================================================================================================
    //
    // One thread per recall, shared by the holder, the current picker (if any) and "the DCW team".
    //   role 'staff'   sees everything, with the staff author and any staff-only notes.
    //   role 'holder'  sees the recall's messages except staff-only notes.
    //   role 'picker'  sees only the messages of THEIR open pickup, and only while that pickup is open and they are not struck off.
    // Members see each other by display name (verified Wikimedia username, else first name). Staff are always "DCW team".
    // A message the DCW team has hidden shows to members as "Removed by the DCW team".

    public const RECALL_MSG_MAX         = 40;   // messages one party (the holder, or the picker) may send per recall
    public const MSG_COOLDOWN_SECONDS   = 15;   // a member waits this long between messages
    public const CHAT_NOTIFY_HOURS      = 6;    // one "new message" email per member per this many hours, until they have read it
    public const CHAT_ANSWER_DAYS       = 3;    // a picker or holder who has not answered after this long is escalated to staff
    public const CHAT_RETENTION_DAYS    = 30;   // chats are deleted this long after the recall closes

    /** An active, recalled loan to a member (with the gadget's tag and name), or null. */
    private function recalledMemberLoan(int $loanId): ?array
    {
        $l = $this->getLoan($loanId);
        return ($l && $l['status'] === 'Active' && $l['recall_requested_at'] !== null && $l['holder_type'] === 'member') ? $l : null;
    }

    /**
     * The messages one viewer may see, oldest first. Each row is a whitelist: id, sender (holder|picker|staff|system),
     * name, body, created_at, mine, hidden. Staff rows also carry author and internal.
     * @param 'staff'|'holder'|'picker' $role   $who = the member's ID for holder and picker
     */
    public function thread(int $loanId, string $role, string $who = ''): array
    {
        $recall = $this->openRecallRow($loanId);
        if (!$recall) return [];
        $sql = 'SELECT id, sender, author, body, is_internal, hidden_at, created_at FROM asset_loan_messages WHERE recall_id = :r';
        $args = [':r' => $recall['id']];
        if ($role === 'holder') {
            $l = $this->getLoan($loanId);
            if (!$l || strtoupper((string) $l['holder_member_id']) !== strtoupper($who)) return [];
            $sql .= ' AND is_internal = 0';
        } elseif ($role === 'picker') {
            $pk = $this->openPickupRow((int) $recall['id']);
            if (!$pk || strtoupper((string) $pk['picker_member_id']) !== strtoupper($who) || $this->isStruck($who)) return [];
            $sql .= ' AND is_internal = 0 AND pickup_id = :p';
            $args[':p'] = $pk['id'];
        } elseif ($role !== 'staff') {
            return [];
        }
        $st = $this->pdo->prepare($sql . ' ORDER BY id');
        $st->execute($args);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);

        $ids = [];
        foreach ($rows as $r) if (in_array($r['sender'], ['member', 'holder', 'picker'], true)) $ids[] = $r['author'];
        $dn = $this->displayNames($ids);

        $out = [];
        foreach ($rows as $r) {
            $s = $r['sender'] === 'member' ? 'holder' : (string) $r['sender'];
            $name = $s === 'staff' ? 'DCW team' : ($s === 'system' ? 'DCW' : ($dn[strtoupper((string) $r['author'])] ?? 'Member'));
            $hidden = $r['hidden_at'] !== null;
            $m = ['id' => (int) $r['id'], 'sender' => $s, 'name' => $name,
                  'body' => ($hidden && $role !== 'staff') ? 'Removed by the DCW team' : (string) $r['body'],
                  'created_at' => (string) $r['created_at'], 'hidden' => $hidden,
                  'mine' => ($role === $s)];
            if ($role === 'staff') { $m['author'] = (string) $r['author']; $m['internal'] = (bool) $r['is_internal']; }
            $out[] = $m;
        }
        return $out;
    }

    /** How many messages from other people this member has not read yet in this loan's open recall. */
    public function unreadCount(int $loanId, string $role, string $memberId): int
    {
        $recall = $this->openRecallRow($loanId);
        if (!$recall) return 0;
        $st = $this->pdo->prepare('SELECT last_read_message_id FROM asset_message_reads WHERE recall_id = :r AND member_id = :m');
        $st->execute([':r' => $recall['id'], ':m' => strtoupper(trim($memberId))]);
        $last = (int) ($st->fetchColumn() ?: 0);
        $n = 0;
        foreach ($this->thread($loanId, $role, $memberId) as $m) {
            if ($m['id'] > $last && !$m['mine'] && $m['sender'] !== 'system') $n++;
        }
        return $n;
    }

    /** Mark everything this member can see as read, and allow the next "new message" email. */
    public function markRead(int $loanId, string $role, string $memberId): void
    {
        $recall = $this->openRecallRow($loanId);
        if (!$recall) return;
        $msgs = $this->thread($loanId, $role, $memberId);
        if (!$msgs) return;
        try {
            $this->pdo->prepare(
                'INSERT INTO asset_message_reads (recall_id, member_id, last_read_message_id, last_notified_at) VALUES (:r, :m, :i, NULL)
                 ON DUPLICATE KEY UPDATE last_read_message_id = GREATEST(last_read_message_id, VALUES(last_read_message_id)), last_notified_at = NULL'
            )->execute([':r' => $recall['id'], ':m' => strtoupper(trim($memberId)), ':i' => max(array_column($msgs, 'id'))]);
        } catch (Throwable $e) {
            $this->log('markRead failed: ' . $e->getMessage());
        }
    }

    /**
     * Write one message. $role 'holder' or 'picker' ($who = Member ID), or 'staff' ($who = the staff email; $internal = a
     * note only staff can read). Members: 1000 characters, RECALL_MSG_MAX per recall each, MSG_COOLDOWN_SECONDS apart.
     * The other members are emailed a generic notice (no text, no name), at most one per CHAT_NOTIFY_HOURS while unread.
     * @return array{ok:bool, error?:string, emailed?:bool}
     */
    public function postMessage(int $loanId, string $role, string $who, string $body, bool $internal = false): array
    {
        $body = trim($body);
        if ($body === '' || mb_strlen($body) > 1000) return ['ok' => false, 'error' => 'Write your message (up to 1000 characters).'];
        $l = $this->recalledMemberLoan($loanId);
        $recall = $l ? $this->openRecallRow($loanId) : null;
        if (!$l || !$recall) return ['ok' => false, 'error' => 'This gadget has not been recalled.'];
        $pk = $this->openPickupRow((int) $recall['id']);
        $who = $role === 'staff' ? $who : strtoupper(trim($who));

        $pickupId = null;
        if ($role === 'holder') {
            if (strtoupper((string) $l['holder_member_id']) !== $who) return ['ok' => false, 'error' => 'This gadget has not been recalled.'];
            $pickupId = $pk ? (int) $pk['id'] : null;
        } elseif ($role === 'picker') {
            if (!$pk || strtoupper((string) $pk['picker_member_id']) !== $who || $this->isStruck($who)) return ['ok' => false, 'error' => 'You do not have a pickup for this gadget.'];
            $pickupId = (int) $pk['id'];
        } elseif ($role === 'staff') {
            $pickupId = ($pk && !$internal) ? (int) $pk['id'] : null;
        } else {
            return ['ok' => false, 'error' => 'Not allowed.'];
        }

        if ($role !== 'staff') {
            $senders = $role === 'holder' ? ['holder', 'member'] : ['picker'];
            $in = implode(',', array_fill(0, count($senders), '?'));
            $st = $this->pdo->prepare("SELECT COUNT(*) AS n, TIMESTAMPDIFF(SECOND, MAX(created_at), CURRENT_TIMESTAMP) AS ago FROM asset_loan_messages WHERE recall_id = ? AND sender IN ($in)");
            $st->execute(array_merge([(int) $recall['id']], $senders));
            $c = $st->fetch(PDO::FETCH_ASSOC);
            if ((int) $c['n'] >= self::RECALL_MSG_MAX) return ['ok' => false, 'error' => 'You have sent a lot of messages already. Please talk to DCW Support.'];
            if ($c['ago'] !== null && (int) $c['ago'] < self::MSG_COOLDOWN_SECONDS) return ['ok' => false, 'error' => 'Please wait a moment before sending another message.'];
        }

        $this->pdo->prepare('INSERT INTO asset_loan_messages (loan_id, recall_id, pickup_id, sender, author, body, is_internal) VALUES (:l, :r, :p, :s, :a, :b, :i)')
            ->execute([':l' => $loanId, ':r' => $recall['id'], ':p' => $pickupId, ':s' => $role, ':a' => $who, ':b' => $body, ':i' => $internal ? 1 : 0]);
        $this->event((int) $l['asset_id'], $loanId,
            $role === 'staff' ? ($internal ? 'recall_note' : 'recall_reply') : 'recall_message',
            $role === 'holder' ? 'The holder wrote' : ($role === 'picker' ? 'The picker wrote' : ($internal ? 'Staff note' : 'Staff replied')),
            $role === 'staff' ? $who : $who);
        if ($role !== 'staff') $this->markRead($loanId, $role, $who);

        $emailed = false;
        if (!$internal) $emailed = $this->notifyThread($recall, $l, $pk, $role);
        return ['ok' => true, 'emailed' => $emailed];
    }

    /** Old name, still used by the member page: the sender is the holder, or the picker of this loan. */
    public function memberRecallMessage(int $loanId, string $memberId, string $body): array
    {
        $mid = strtoupper(trim($memberId));
        $l = $this->getLoan($loanId);
        $role = ($l && strtoupper((string) $l['holder_member_id']) === $mid) ? 'holder' : 'picker';
        return $this->postMessage($loanId, $role, $mid, $body);
    }

    /** Staff reply in the shared thread. */
    public function staffRecallMessage(int $loanId, string $body, string $actor): array
    {
        return $this->postMessage($loanId, 'staff', $actor, $body, false);
    }

    /** A note only staff can read. */
    public function staffRecallNote(int $loanId, string $body, string $actor): array
    {
        return $this->postMessage($loanId, 'staff', $actor, $body, true);
    }

    /** Staff hide one message from the members (they see "Removed by the DCW team"). Staff still see it. */
    public function hideMessage(int $messageId, string $actor): array
    {
        $st = $this->pdo->prepare('UPDATE asset_loan_messages SET hidden_at = :n, hidden_by = :by WHERE id = :id AND hidden_at IS NULL');
        $st->execute([':n' => gmdate('Y-m-d H:i:s'), ':by' => $actor, ':id' => $messageId]);
        if ($st->rowCount() !== 1) return ['ok' => false, 'error' => 'That message is already hidden or no longer exists.'];
        $this->audit($actor, 'assets.message_hidden', '#' . $messageId, '');
        return ['ok' => true];
    }

    /**
     * A generic "you have a new message" email to the holder and the picker (never the sender). One per member per
     * CHAT_NOTIFY_HOURS while they have not read it. The slot is claimed first and given back if the email fails.
     * $skip: roles not to notify ('holder', 'picker'). Returns true when at least one was sent.
     */
    private function notifyThread(array $recall, array $loan, ?array $pk, string $fromRole, array $skip = []): bool
    {
        $targets = [];
        if ($fromRole !== 'holder' && !in_array('holder', $skip, true)) $targets[] = strtoupper((string) $loan['holder_member_id']);
        if ($pk && $fromRole !== 'picker' && !in_array('picker', $skip, true) && in_array($pk['status'], ['Assigned', 'Accepted', 'Collected'], true)) {
            $targets[] = strtoupper((string) $pk['picker_member_id']);
        }
        $any = false;
        foreach ($targets as $mid) {
            try {
                $this->pdo->prepare('INSERT IGNORE INTO asset_message_reads (recall_id, member_id) VALUES (:r, :m)')->execute([':r' => $recall['id'], ':m' => $mid]);
                $c = $this->pdo->prepare('UPDATE asset_message_reads SET last_notified_at = :n
                                           WHERE recall_id = :r AND member_id = :m AND (last_notified_at IS NULL OR last_notified_at < :cut)');
                $c->execute([':n' => gmdate('Y-m-d H:i:s'), ':r' => $recall['id'], ':m' => $mid, ':cut' => gmdate('Y-m-d H:i:s', time() - self::CHAT_NOTIFY_HOURS * 3600)]);
                if ($c->rowCount() !== 1) continue;
                if ($this->mailMember($mid, 'sendAssetChatNotice', [(string) $loan['tag']])) { $any = true; continue; }
                $this->pdo->prepare('UPDATE asset_message_reads SET last_notified_at = NULL WHERE recall_id = :r AND member_id = :m')->execute([':r' => $recall['id'], ':m' => $mid]);
            } catch (Throwable $e) {
                $this->log('notifyThread failed: ' . $e->getMessage());
            }
        }
        return $any;
    }

    /** A line written by the system into a pickup's thread (for example "Pickup arranged"). */
    private function systemMessage(int $loanId, int $recallId, ?int $pickupId, string $body): void
    {
        $this->pdo->prepare("INSERT INTO asset_loan_messages (loan_id, recall_id, pickup_id, sender, author, body) VALUES (:l, :r, :p, 'system', 'system', :b)")
            ->execute([':l' => $loanId, ':r' => $recallId, ':p' => $pickupId, ':b' => mb_substr($body, 0, 1000)]);
    }

    /** Recalled loans where the holder or picker wrote last and staff have not replied. For the staff badge. */
    public function recallRepliesWaitingCount(): int
    {
        return (int) $this->pdo->query(
            "SELECT COUNT(*) FROM asset_recalls r JOIN asset_loans l ON l.id = r.loan_id
              WHERE r.status = 'Open' AND l.status = 'Active'
                AND (SELECT m.sender FROM asset_loan_messages m WHERE m.recall_id = r.id AND m.is_internal = 0 AND m.sender <> 'system' ORDER BY m.id DESC LIMIT 1)
                    IN ('member','holder','picker')"
        )->fetchColumn();
    }

    // ---- Pickups -----------------------------------------------------------------------------------
    //
    // Staff ask another member to collect a recalled gadget. The picker accepts or declines, collects it (confirming the
    // condition), and DCW then records the return with receive(). Nobody's email address is shared: everything
    // is arranged in the recall chat. Only the picker's "collected" moves custody.

    /** Why a member cannot be a picker, or null when they can. */
    private function pickerProblem(string $pid): ?string
    {
        $st = $this->pdo->prepare("SELECT 1 FROM members WHERE member_id = :m AND status = 'active' AND expires_at > :n LIMIT 1");
        $st->execute([':m' => $pid, ':n' => gmdate('Y-m-d H:i:s')]);
        if ($st->fetchColumn() === false) return 'That member does not have an active membership.';
        $st = $this->pdo->prepare("SELECT 1 FROM member_profile WHERE member_id = :m AND username_verified_at IS NOT NULL AND wikimedia_username <> '' LIMIT 1");
        $st->execute([':m' => $pid]);
        if ($st->fetchColumn() === false) return 'That member has no verified Wikimedia username yet.';
        if ($this->isDefaulted($pid)) return 'That member has a gadget in default and cannot be asked.';
        return null;
    }

    /**
     * Staff ask a member to collect a recalled gadget. $note = when and where. Reassigning closes the earlier pickup
     * (that picker is told and loses access) and starts a new thread for the new picker. $override: allow a picker who is already
     * collecting another gadget. @return array{ok:bool, error?:string, emailed?:bool}
     */
    public function assignPickup(int $loanId, string $pickerId, string $note, string $actor, bool $override = false): array
    {
        $pid = strtoupper(trim($pickerId));
        $note = trim($note);
        if (!MemberMessageModel::isMemberId($pid)) return ['ok' => false, 'error' => 'Enter the Member ID of the person who will collect it.'];
        if ($note === '' || mb_strlen($note) > 300) return ['ok' => false, 'error' => 'Say when and where (up to 300 characters).'];
        $l0 = $this->recalledMemberLoan($loanId);
        if (!$l0) return ['ok' => false, 'error' => 'There is no recalled loan to a member here.'];
        if ($pid === strtoupper((string) $l0['holder_member_id'])) return ['ok' => false, 'error' => 'The holder cannot collect their own gadget.'];
        if (!empty($l0['custodian_member_id'])) return ['ok' => false, 'error' => 'A picker has already collected it. Reverse the collection first.'];

        $picker = (new MemberMessageModel())->recipientFor($pid);
        if (!$picker) return ['ok' => false, 'error' => 'No member has that Member ID.'];
        if ($this->isStruck($pid)) return ['ok' => false, 'error' => 'That member is struck off and cannot be asked.'];
        if ($why = $this->pickerProblem($pid)) return ['ok' => false, 'error' => $why];
        if (!$override) {
            $st = $this->pdo->prepare('SELECT COUNT(*) FROM asset_pickups WHERE picker_member_id = :p AND open_recall_id IS NOT NULL AND loan_id <> :l');
            $st->execute([':p' => $pid, ':l' => $loanId]);
            if ((int) $st->fetchColumn() > 0) return ['ok' => false, 'error' => 'That member is already collecting another gadget. Tick "Assign anyway" to allow two.'];
        }

        $oldPicker = null; $now = gmdate('Y-m-d H:i:s'); $newId = 0;
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('SELECT id FROM assets WHERE id = :id FOR UPDATE')->execute([':id' => $l0['asset_id']]);
            $st = $this->pdo->prepare('SELECT * FROM asset_loans WHERE id = :id FOR UPDATE');
            $st->execute([':id' => $loanId]);
            $l = $st->fetch(PDO::FETCH_ASSOC);
            if (!$l || $l['status'] !== 'Active' || $l['recall_requested_at'] === null || !empty($l['custodian_member_id'])) {
                $this->pdo->rollBack(); return ['ok' => false, 'error' => 'There is no recalled loan to a member here.'];
            }
            $rs = $this->pdo->prepare("SELECT * FROM asset_recalls WHERE loan_id = :l AND status = 'Open' ORDER BY id DESC LIMIT 1 FOR UPDATE");
            $rs->execute([':l' => $loanId]);
            $recall = $rs->fetch(PDO::FETCH_ASSOC);
            if (!$recall) { $this->pdo->rollBack(); return ['ok' => false, 'error' => 'There is no open recall for this loan.']; }

            $ps = $this->pdo->prepare('SELECT * FROM asset_pickups WHERE open_recall_id = :r FOR UPDATE');
            $ps->execute([':r' => $recall['id']]);
            $old = $ps->fetch(PDO::FETCH_ASSOC);
            if ($old) {
                if ($old['status'] === 'Collected') { $this->pdo->rollBack(); return ['ok' => false, 'error' => 'A picker has already collected it. Reverse the collection first.']; }
                $this->pdo->prepare("UPDATE asset_pickups SET status = 'Cleared', open_recall_id = NULL, closed_by = :by, closed_at = :n WHERE id = :id")
                    ->execute([':by' => $actor, ':n' => $now, ':id' => $old['id']]);
                $oldPicker = (string) $old['picker_member_id'];
            }
            $this->pdo->prepare("INSERT INTO asset_pickups (recall_id, loan_id, picker_member_id, note, status, open_recall_id, assigned_by, assigned_at)
                                 VALUES (:r, :l, :p, :n, 'Assigned', :o, :by, :at)")
                ->execute([':r' => $recall['id'], ':l' => $loanId, ':p' => $pid, ':n' => $note, ':o' => $recall['id'], ':by' => $actor, ':at' => $now]);
            $newId = (int) $this->pdo->lastInsertId();
            $this->pdo->prepare('UPDATE asset_loans SET picker_member_id = :p, pickup_note = :n, pickup_set_at = :t WHERE id = :id')
                ->execute([':p' => $pid, ':n' => $note, ':t' => $now, ':id' => $loanId]);
            $dn = $this->displayNames([$pid])[$pid] ?? 'A DCW member';
            $this->systemMessage($loanId, (int) $recall['id'], $newId, 'Pickup arranged. ' . $dn . ' will collect it. ' . $note);
            $this->event((int) $l0['asset_id'], $loanId, 'pickup_assigned', 'Collector ' . $pid, $actor);
            $this->pdo->commit();
        } catch (PDOException $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            if (($e->errorInfo[1] ?? 0) === 1062) return ['ok' => false, 'error' => 'Another pickup was just saved for this recall. Reload and try again.'];
            $this->log('assignPickup failed: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not save the pickup.'];
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->log('assignPickup failed: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not save the pickup.'];
        }
        $this->audit($actor, 'assets.pickup', (string) $l0['tag'], 'Collector ' . $pid);

        $due = $l0['recall_due_on'] ? date('j M Y', strtotime((string) $l0['recall_due_on'])) : '';
        if ($oldPicker) $this->mailMember($oldPicker, 'sendAssetPickupUpdate', [(string) $l0['tag'], 'cleared', '']);
        $emailed = $this->mailMember($pid, 'sendAssetPickupUpdate', [(string) $l0['tag'], 'assigned', $due]);
        $recall = $this->openRecallRow($loanId);
        if ($recall) $this->notifyThread($recall, $l0, $this->openPickupRow((int) $recall['id']), 'staff', ['picker']);
        return ['ok' => true, 'emailed' => (bool) $emailed];
    }

    /** Staff remove the collector before collection (the thread of that pickup closes; the holder is told by the chat). */
    public function clearPickup(int $loanId, string $actor): array
    {
        $l = $this->getLoan($loanId);
        if (!$l) return ['ok' => false, 'error' => 'That loan no longer exists.'];
        $recall = $this->openRecallRow($loanId);
        $pk = $recall ? $this->openPickupRow((int) $recall['id']) : null;
        if (!$pk) return ['ok' => false, 'error' => 'There is no pickup to clear.'];
        if ($pk['status'] === 'Collected') return ['ok' => false, 'error' => 'The picker has collected it. Reverse the collection first.'];

        $this->pdo->beginTransaction();
        try {
            $u = $this->pdo->prepare("UPDATE asset_pickups SET status = 'Cleared', open_recall_id = NULL, closed_by = :by, closed_at = :n
                                       WHERE id = :id AND open_recall_id IS NOT NULL AND status <> 'Collected'");
            $u->execute([':by' => $actor, ':n' => gmdate('Y-m-d H:i:s'), ':id' => $pk['id']]);
            if ($u->rowCount() !== 1) { $this->pdo->rollBack(); return ['ok' => false, 'error' => 'There is no pickup to clear.']; }
            $this->pdo->prepare('UPDATE asset_loans SET picker_member_id = NULL, pickup_note = NULL, pickup_set_at = NULL WHERE id = :id')->execute([':id' => $loanId]);
            $this->systemMessage($loanId, (int) $recall['id'], (int) $pk['id'], 'DCW cancelled this pickup.');
            $this->event((int) $l['asset_id'], $loanId, 'pickup_cleared', 'Collector ' . $pk['picker_member_id'], $actor);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->log('clearPickup failed: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not clear the pickup.'];
        }
        $this->audit($actor, 'assets.pickup_clear', (string) $l['tag'], (string) $pk['picker_member_id']);
        $this->mailMember((string) $pk['picker_member_id'], 'sendAssetPickupUpdate', [(string) $l['tag'], 'cleared', '']);
        return ['ok' => true];
    }

    /** The picker accepts or declines. A decline frees the slot and shows staff a "reassign" count. */
    public function pickerRespond(int $loanId, string $memberId, bool $accept, string $note = ''): array
    {
        $mid = strtoupper(trim($memberId));
        $note = mb_substr(trim($note), 0, 300);
        if ($this->isStruck($mid)) return ['ok' => false, 'error' => 'This pickup is not available to you.'];
        $l = $this->recalledMemberLoan($loanId);
        $recall = $l ? $this->openRecallRow($loanId) : null;
        $pk = $recall ? $this->openPickupRow((int) $recall['id']) : null;
        if (!$pk || strtoupper((string) $pk['picker_member_id']) !== $mid || $pk['status'] !== 'Assigned') {
            return ['ok' => false, 'error' => 'This pickup is not waiting for your answer.'];
        }
        $dn = $this->displayNames([$mid])[$mid] ?? 'The collector';
        $this->pdo->beginTransaction();
        try {
            $st = $this->pdo->prepare("SELECT status FROM asset_pickups WHERE id = :id FOR UPDATE");
            $st->execute([':id' => $pk['id']]);
            if ($st->fetchColumn() !== 'Assigned') { $this->pdo->rollBack(); return ['ok' => false, 'error' => 'This pickup is not waiting for your answer.']; }
            if ($accept) {
                $this->pdo->prepare("UPDATE asset_pickups SET status = 'Accepted', responded_at = :n WHERE id = :id")->execute([':n' => gmdate('Y-m-d H:i:s'), ':id' => $pk['id']]);
                $this->systemMessage($loanId, (int) $recall['id'], (int) $pk['id'], $dn . ' accepted the pickup.');
            } else {
                $this->pdo->prepare("UPDATE asset_pickups SET status = 'Declined', open_recall_id = NULL, responded_at = :n, decline_note = :d WHERE id = :id")
                    ->execute([':n' => gmdate('Y-m-d H:i:s'), ':d' => $note !== '' ? $note : null, ':id' => $pk['id']]);
                $this->pdo->prepare('UPDATE asset_loans SET picker_member_id = NULL, pickup_note = NULL, pickup_set_at = NULL WHERE id = :id')->execute([':id' => $loanId]);
                $this->systemMessage($loanId, (int) $recall['id'], (int) $pk['id'], $dn . ' cannot collect it. DCW will arrange someone else.');
            }
            $this->event((int) $l['asset_id'], $loanId, $accept ? 'pickup_accepted' : 'pickup_declined', 'Collector ' . $mid, $mid);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->log('pickerRespond failed: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not save your answer.'];
        }
        $this->notifyThread($recall, $l, $accept ? $pk : null, 'picker');
        return ['ok' => true];
    }

    /** The holder says they handed the gadget over. Information only: custody moves when the picker confirms. */
    public function holderHandedOver(int $loanId, string $memberId): array
    {
        $mid = strtoupper(trim($memberId));
        $l = $this->recalledMemberLoan($loanId);
        $recall = $l ? $this->openRecallRow($loanId) : null;
        $pk = $recall ? $this->openPickupRow((int) $recall['id']) : null;
        if (!$l || strtoupper((string) $l['holder_member_id']) !== $mid || !$pk || !in_array($pk['status'], ['Assigned', 'Accepted'], true)) {
            return ['ok' => false, 'error' => 'There is no pickup to confirm.'];
        }
        $u = $this->pdo->prepare('UPDATE asset_pickups SET handed_over_at = :n WHERE id = :id AND handed_over_at IS NULL');
        $u->execute([':n' => gmdate('Y-m-d H:i:s'), ':id' => $pk['id']]);
        if ($u->rowCount() !== 1) return ['ok' => false, 'error' => 'You have already said it was handed over.'];
        $dn = $this->displayNames([$mid, $pk['picker_member_id']]);
        $this->systemMessage($loanId, (int) $recall['id'], (int) $pk['id'], ($dn[$mid] ?? 'The holder') . ' says the gadget was handed over. Waiting for ' . ($dn[strtoupper((string) $pk['picker_member_id'])] ?? 'the collector') . ' to confirm.');
        $this->event((int) $l['asset_id'], $loanId, 'pickup_handed_over', 'Holder says handed over', $mid);
        $this->notifyThread($recall, $l, $pk, 'holder');
        return ['ok' => true];
    }

    /**
     * The picker confirms they collected it, with the condition they saw. From now on the picker has the gadget: the holder is
     * freed from the one-gadget rule, the holder's reports stop, and reminders go to the picker. $accepted: the picker ticked
     * the responsibility box (ASSET_PICKER_ACK_VERSION).
     */
    public function pickerCollect(int $loanId, string $memberId, string $condition, bool $accepted): array
    {
        $mid = strtoupper(trim($memberId));
        if (!$accepted) return ['ok' => false, 'error' => 'Please tick the box to accept responsibility for the gadget.'];
        if (!in_array($condition, self::CONDITIONS, true)) return ['ok' => false, 'error' => 'Choose the condition you found it in.'];
        if ($this->isStruck($mid)) return ['ok' => false, 'error' => 'This pickup is not available to you.'];
        $l0 = $this->recalledMemberLoan($loanId);
        $recall0 = $l0 ? $this->openRecallRow($loanId) : null;
        $pk0 = $recall0 ? $this->openPickupRow((int) $recall0['id']) : null;
        if (!$pk0 || strtoupper((string) $pk0['picker_member_id']) !== $mid || $pk0['status'] !== 'Accepted') {
            return ['ok' => false, 'error' => 'Accept the pickup first, then confirm once you have the gadget.'];
        }
        $now = gmdate('Y-m-d H:i:s');
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('SELECT id FROM assets WHERE id = :id FOR UPDATE')->execute([':id' => $l0['asset_id']]);
            $st = $this->pdo->prepare('SELECT * FROM asset_loans WHERE id = :id FOR UPDATE');
            $st->execute([':id' => $loanId]);
            $l = $st->fetch(PDO::FETCH_ASSOC);
            $ps = $this->pdo->prepare("SELECT * FROM asset_pickups WHERE id = :id FOR UPDATE");
            $ps->execute([':id' => $pk0['id']]);
            $pk = $ps->fetch(PDO::FETCH_ASSOC);
            if (!$l || $l['status'] !== 'Active' || !empty($l['custodian_member_id']) || !$pk || $pk['status'] !== 'Accepted' || $pk['open_recall_id'] === null) {
                $this->pdo->rollBack(); return ['ok' => false, 'error' => 'This pickup can no longer be confirmed.'];
            }
            $this->pdo->prepare("UPDATE asset_pickups SET status = 'Collected', collected_at = :n, collected_condition = :c, collected_agreement_version = :v WHERE id = :id")
                ->execute([':n' => $now, ':c' => $condition, ':v' => self::pickerAckVersion(), ':id' => $pk['id']]);
            $this->pdo->prepare('UPDATE asset_loans SET custodian_member_id = :p, custody_since = :n, open_member_id = NULL WHERE id = :id')
                ->execute([':p' => $mid, ':n' => $now, ':id' => $loanId]);
            $this->pdo->prepare('DELETE FROM asset_reports WHERE loan_id = :l AND submitted_at IS NULL')->execute([':l' => $loanId]);
            $dn = $this->displayNames([$mid])[$mid] ?? 'The collector';
            $this->systemMessage($loanId, (int) $recall0['id'], (int) $pk['id'], $dn . ' collected the gadget. Condition recorded: ' . $condition . '. DCW will now receive it from them.');
            $this->event((int) $l0['asset_id'], $loanId, 'collected', 'By ' . $mid . ' (condition: ' . $condition . '; at issue: ' . $l['condition_at_issue'] . ')', $mid);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->log('pickerCollect failed: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not record the collection.'];
        }
        $this->notifyThread($recall0, $l0, $pk0, 'picker');
        return ['ok' => true];
    }

    /** Staff undo a wrong "collected": the gadget is shown as still with the holder. Refused if the holder has since been issued another gadget. */
    public function reverseCollection(int $loanId, string $actor): array
    {
        $l0 = $this->getLoan($loanId);
        if (!$l0) return ['ok' => false, 'error' => 'That loan no longer exists.'];
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('SELECT id FROM assets WHERE id = :id FOR UPDATE')->execute([':id' => $l0['asset_id']]);
            $st = $this->pdo->prepare('SELECT * FROM asset_loans WHERE id = :id FOR UPDATE');
            $st->execute([':id' => $loanId]);
            $l = $st->fetch(PDO::FETCH_ASSOC);
            $rs = $this->pdo->prepare("SELECT * FROM asset_recalls WHERE loan_id = :l AND status = 'Open' ORDER BY id DESC LIMIT 1 FOR UPDATE");
            $rs->execute([':l' => $loanId]);
            $recall = $rs->fetch(PDO::FETCH_ASSOC);
            $ps = $recall ? $this->pdo->prepare("SELECT * FROM asset_pickups WHERE open_recall_id = :r AND status = 'Collected' FOR UPDATE") : null;
            $pk = null;
            if ($ps) { $ps->execute([':r' => $recall['id']]); $pk = $ps->fetch(PDO::FETCH_ASSOC); }
            if (!$l || $l['status'] !== 'Active' || empty($l['custodian_member_id']) || !$pk) {
                $this->pdo->rollBack(); return ['ok' => false, 'error' => 'There is no collection to reverse.'];
            }
            $this->pdo->prepare("UPDATE asset_pickups SET status = 'Accepted', collected_at = NULL, collected_condition = NULL, collected_agreement_version = NULL WHERE id = :id")
                ->execute([':id' => $pk['id']]);
            $this->pdo->prepare('UPDATE asset_loans SET custodian_member_id = NULL, custody_since = NULL, open_member_id = :h WHERE id = :id')
                ->execute([':h' => $l['holder_member_id'], ':id' => $loanId]);
            $this->systemMessage($loanId, (int) $recall['id'], (int) $pk['id'], 'DCW corrected the record: the gadget is shown as still with the holder.');
            $this->event((int) $l0['asset_id'], $loanId, 'collection_reversed', 'Picker ' . $pk['picker_member_id'], $actor);
            $this->pdo->commit();
        } catch (PDOException $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            if (($e->errorInfo[1] ?? 0) === 1062) {
                return ['ok' => false, 'error' => 'The holder has since been given another gadget, so custody cannot go back to them. Record the return from the picker instead.'];
            }
            $this->log('reverseCollection failed: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not reverse it.'];
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->log('reverseCollection failed: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not reverse it.'];
        }
        $this->audit($actor, 'assets.collection_reversed', (string) $l0['tag'], '');
        return ['ok' => true];
    }

    private static function pickerAckVersion(): int
    {
        return defined('ASSET_PICKER_ACK_VERSION') ? (int) ASSET_PICKER_ACK_VERSION : 1;
    }

    /**
     * The picker's own view: one row per pickup they are on (Assigned, Accepted or Collected, recall still open). A whitelist:
     * pickup_id, loan_id, pickup_status, pickup_note, handed_over (bool), tag, make_model, type, due_on, accessories,
     * condition_at_issue, holder_name (display name), thread (their messages), unread. Never the holder's email, purpose or
     * Member ID. Empty for a struck-off member.
     */
    public function pickupsForPicker(string $memberId): array
    {
        $mid = strtoupper(trim($memberId));
        if ($this->isStruck($mid)) return [];
        $st = $this->pdo->prepare(
            "SELECT p.id AS pickup_id, p.loan_id, p.status AS pickup_status, p.note AS pickup_note, p.handed_over_at,
                    a.tag, a.make_model, a.type, l.holder_member_id, l.accessories, l.condition_at_issue, r.due_on
               FROM asset_pickups p
               JOIN asset_loans l ON l.id = p.loan_id
               JOIN assets a ON a.id = l.asset_id
               JOIN asset_recalls r ON r.id = p.recall_id
              WHERE p.picker_member_id = :m AND p.open_recall_id IS NOT NULL AND r.status = 'Open' AND l.status = 'Active'
              ORDER BY p.id DESC"
        );
        $st->execute([':m' => $mid]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $dn = $this->displayNames(array_column($rows, 'holder_member_id'));
        foreach ($rows as &$r) {
            $r['holder_name'] = $dn[strtoupper((string) $r['holder_member_id'])] ?? 'The holder';
            unset($r['holder_member_id']);
            $r['handed_over'] = $r['handed_over_at'] !== null;
            unset($r['handed_over_at']);
            $r['thread'] = $this->thread((int) $r['loan_id'], 'picker', $mid);
            $r['unread'] = $this->unreadCount((int) $r['loan_id'], 'picker', $mid);
        }
        unset($r);
        return $rows;
    }

    /**
     * Things the member dashboard should flag, as plain data (the page words them):
     * ['kind' => 'unread'|'respond', 'tag', 'make_model', 'count'?]. 'respond' = a pickup waiting for their answer.
     */
    public function memberChatAlerts(string $memberId): array
    {
        $mid = strtoupper(trim($memberId));
        $out = [];
        try {
            foreach ($this->loansForMember($mid) as $l) {
                if ($l['status'] !== 'Active' || $l['recall_requested_at'] === null) continue;
                $n = $this->unreadCount((int) $l['id'], 'holder', $mid);
                if ($n > 0) $out[] = ['kind' => 'unread', 'tag' => $l['tag'], 'make_model' => $l['make_model'], 'count' => $n];
            }
            foreach ($this->pickupsForPicker($mid) as $p) {
                if ($p['pickup_status'] === 'Assigned') $out[] = ['kind' => 'respond', 'tag' => $p['tag'], 'make_model' => $p['make_model']];
                if ($p['unread'] > 0) $out[] = ['kind' => 'unread', 'tag' => $p['tag'], 'make_model' => $p['make_model'], 'count' => $p['unread']];
            }
        } catch (Throwable $e) {
            $this->log('memberChatAlerts failed: ' . $e->getMessage());
        }
        return $out;
    }

    /**
     * For the staff badge: recalls with no collector to rely on. A picker declined and nobody replaced them, or the open
     * picker is struck off.
     */
    public function pickupsNeedingStaffCount(): int
    {
        $n = (int) $this->pdo->query(
            "SELECT COUNT(*) FROM asset_recalls r JOIN asset_loans l ON l.id = r.loan_id
              WHERE r.status = 'Open' AND l.status = 'Active'
                AND NOT EXISTS (SELECT 1 FROM asset_pickups o WHERE o.open_recall_id = r.id)
                AND (SELECT p.status FROM asset_pickups p WHERE p.recall_id = r.id ORDER BY p.id DESC LIMIT 1) = 'Declined'"
        )->fetchColumn();
        foreach ($this->pdo->query("SELECT picker_member_id FROM asset_pickups WHERE open_recall_id IS NOT NULL AND status IN ('Assigned','Accepted')")->fetchAll(PDO::FETCH_COLUMN) as $pid) {
            if ($this->isStruck((string) $pid)) $n++;
        }
        return $n;
    }

    /**
     * Daily: things staff should chase, each alerted once. A picker who has not answered after CHAT_ANSWER_DAYS, a holder who
     * has not replied to a recall after CHAT_ANSWER_DAYS (while they still have the gadget), and a pickup nobody has collected
     * by the day after the due date. @return list<array{tag:string, gadget:string, issue:string}>
     */
    public function chatEscalations(): array
    {
        $out = [];
        $cut = gmdate('Y-m-d H:i:s', time() - self::CHAT_ANSWER_DAYS * 86400);
        $yesterday = (new DateTimeImmutable($this->today()))->modify('-1 day')->format('Y-m-d');
        try {
            $st = $this->pdo->prepare("SELECT p.id, p.loan_id, a.tag, a.make_model FROM asset_pickups p
                                         JOIN asset_loans l ON l.id = p.loan_id JOIN assets a ON a.id = l.asset_id
                                        WHERE p.status = 'Assigned' AND p.open_recall_id IS NOT NULL AND p.assigned_at < :c");
            $st->execute([':c' => $cut]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if ($this->claimOnce((int) $r['loan_id'], 'pickup_unanswered', (string) $r['id'])) {
                    $out[] = ['tag' => $r['tag'], 'gadget' => $r['make_model'], 'issue' => 'The collector has not answered the pickup request'];
                }
            }
            $st = $this->pdo->prepare("SELECT r.id, r.loan_id, a.tag, a.make_model FROM asset_recalls r
                                         JOIN asset_loans l ON l.id = r.loan_id JOIN assets a ON a.id = l.asset_id
                                        WHERE r.status = 'Open' AND l.status = 'Active' AND l.holder_type = 'member' AND l.custodian_member_id IS NULL AND r.requested_at < :c
                                          AND NOT EXISTS (SELECT 1 FROM asset_loan_messages m WHERE m.recall_id = r.id AND m.sender IN ('holder','member'))");
            $st->execute([':c' => $cut]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if ($this->claimOnce((int) $r['loan_id'], 'holder_unanswered', (string) $r['id'])) {
                    $out[] = ['tag' => $r['tag'], 'gadget' => $r['make_model'], 'issue' => 'The holder has not replied to the recall'];
                }
            }
            $st = $this->pdo->prepare("SELECT r.id, r.loan_id, a.tag, a.make_model FROM asset_pickups p
                                         JOIN asset_recalls r ON r.id = p.recall_id JOIN asset_loans l ON l.id = r.loan_id JOIN assets a ON a.id = l.asset_id
                                        WHERE p.open_recall_id IS NOT NULL AND p.status IN ('Assigned','Accepted') AND l.status = 'Active' AND r.due_on <= :y");
            $st->execute([':y' => $yesterday]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if ($this->claimOnce((int) $r['loan_id'], 'pickup_uncollected', (string) $r['id'])) {
                    $out[] = ['tag' => $r['tag'], 'gadget' => $r['make_model'], 'issue' => 'Nobody has collected the gadget by the due date'];
                }
            }
        } catch (Throwable $e) {
            $this->log('chatEscalations failed: ' . $e->getMessage());
        }
        return $out;
    }

    /**
     * Daily: delete the chat, the read state and the pickup notes of recalls that closed CHAT_RETENTION_DAYS ago, and blank
     * the free text kept in asset_events for them. The recall, the pickup and the events stay as metadata. @return int recalls purged
     */
    public function purgeChats(): int
    {
        $n = 0;
        try {
            $st = $this->pdo->prepare("SELECT id, loan_id FROM asset_recalls
                                        WHERE status IN ('Completed','Cancelled') AND closed_at IS NOT NULL AND closed_at < :c AND purged_at IS NULL LIMIT 500");
            $st->execute([':c' => gmdate('Y-m-d H:i:s', time() - self::CHAT_RETENTION_DAYS * 86400)]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $this->pdo->beginTransaction();
                try {
                    $this->pdo->prepare('DELETE FROM asset_loan_messages WHERE recall_id = :r')->execute([':r' => $r['id']]);
                    $this->pdo->prepare('DELETE FROM asset_message_reads WHERE recall_id = :r')->execute([':r' => $r['id']]);
                    $this->pdo->prepare("UPDATE asset_pickups SET note = '', decline_note = NULL WHERE recall_id = :r")->execute([':r' => $r['id']]);
                    $this->pdo->prepare("UPDATE asset_loans SET pickup_note = NULL, handover_proposal = NULL WHERE id = :l AND status = 'Returned'")->execute([':l' => $r['loan_id']]);
                    $this->pdo->prepare("UPDATE asset_events SET detail = '' WHERE loan_id = :l AND event IN ('pickup_assigned','recall_message','recall_reply','recall_note')")->execute([':l' => $r['loan_id']]);
                    $this->pdo->prepare('UPDATE asset_recalls SET purged_at = :n WHERE id = :r')->execute([':n' => gmdate('Y-m-d H:i:s'), ':r' => $r['id']]);
                    $this->pdo->commit();
                    $n++;
                } catch (Throwable $e) {
                    if ($this->pdo->inTransaction()) $this->pdo->rollBack();
                    $this->log('purgeChats recall ' . $r['id'] . ' failed: ' . $e->getMessage());
                }
            }
        } catch (Throwable $e) {
            $this->log('purgeChats failed: ' . $e->getMessage());
        }
        return $n;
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
            $pk = [];
            foreach ($this->pdo->query("SELECT loan_id, picker_member_id, collected_at, delivered_at FROM asset_pickups WHERE status IN ('Collected','Delivered') ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $p) {
                $pk[(int) $p['loan_id']] = $p;
            }
            $rows = [];
            foreach ($data as $r) {
                $holder = $r['holder_type'] === 'member' ? (string) $r['holder_member_id'] : (string) $r['holder_email'];
                $p = $pk[(int) $r['id']] ?? null;
                $rows[] = [$r['tag'], $r['make_model'], self::typeLabel((string) $r['type']), $r['holder_type'], $holder, $names[$r['holder_member_id']] ?? '',
                           (string) $r['status'], (string) $r['issued_on'], (string) ($r['due_back_on'] ?? ''), (string) $r['condition_at_issue'], (string) ($r['accessories'] ?? ''),
                           (string) ($r['agreement_ack_at'] ?? ''), (string) ($r['recall_reason'] ? self::RECALL_REASONS[$r['recall_reason']] ?? $r['recall_reason'] : ''),
                           (string) ($r['recall_due_on'] ?? ''), (string) ($r['returned_at'] ?? ''), (string) ($r['condition_at_return'] ?? ''), (string) ($r['return_note'] ?? ''),
                           $p ? (string) $p['picker_member_id'] : '', $p ? (string) ($p['collected_at'] ?? '') : '', $p ? (string) ($p['delivered_at'] ?? '') : ''];
            }
            return ['filename' => 'gadget-loans.csv',
                    'headers' => ['Tag', 'Gadget', 'Type', 'Holder type', 'Holder', 'Member', 'Status', 'Issued', 'Due back', 'Condition at issue', 'Accessories',
                                  'Agreement accepted (UTC)', 'Recall reason', 'Recall due', 'Returned (UTC)', 'Condition on return', 'Return note',
                                  'Collector (Member ID)', 'Collected (UTC)', 'Delivered to DCW (UTC)'], 'rows' => $rows];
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
            if (!class_exists('Mailer', false)) require_once __DIR__ . '/../includes/mailer.php';   // tests define their own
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
