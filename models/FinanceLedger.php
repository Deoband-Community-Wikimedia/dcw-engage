<?php
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/audit.php';

/** The project ledger: budgets (asked and approved), money released by IIIT-H (TDS already deducted) and expenses. */
require_once __DIR__ . '/ProjectClosureModel.php';

class FinanceLedger
{
    public const COMPONENTS = ['project' => 'Project', 'staff' => 'Staff'];
    public const TDS_PERCENT = ['project' => 1, 'staff' => 10];
    public const PAYMENT_MODES = ['', 'UPI', 'Bank transfer', 'Card', 'Cash', 'Other'];
    public const RECEIPT_STATUSES = ['Pending', 'Uploaded to Drive', 'Not available'];

    /** Accepts the statuses used before receipts moved to Google Drive, as older sheets still carry them. */
    private static function receiptStatus($text): string
    {
        $old = ['receipt provided' => 'Uploaded to Drive', 'no receipt' => 'Not available'];
        $text = mb_strtolower(trim((string) $text));
        foreach (self::RECEIPT_STATUSES as $s) if (mb_strtolower($s) === $text) return $s;
        return $old[$text] ?? 'Pending';
    }

    private static function driveUrl($text): string
    {
        $url = self::text($text, 500, 'A Google Drive folder link');
        if (!preg_match('~^https://drive\.google\.com/\S+$~', $url)) throw new InvalidArgumentException('Enter a link starting with https://drive.google.com/');
        return $url;
    }

    private PDO $db;

    public function __construct(?PDO $db = null) { $this->db = $db ?? DB::getInstance()->getConnection(); }

    private function q(string $sql, array $args = []): PDOStatement
    {
        $st = $this->db->prepare($sql);
        $st->execute($args);
        return $st;
    }

    private function rows(string $sql, array $args = []): array { return $this->q($sql, $args)->fetchAll(PDO::FETCH_ASSOC); }

    private function log(string $action, int $project, string $detail, string $by): void
    {
        AuditLog::activity('finance.' . $action, 'Project #' . $project, $detail, $by);
    }

    /** "₹4,720.50" or "4720.5" to paise; null when it is not a plain positive amount. */
    public static function paise($text): ?int
    {
        $t = str_replace([',', ' ', '₹', '$'], '', trim((string) $text));
        return preg_match('/^\d{1,11}(\.\d+)?$/', $t) ? (int) round((float) $t * 100) : null;
    }

    public static function money(int $paise): string { return number_format($paise / 100, 2, '.', ''); }

    private static function amount($text, string $label, bool $zeroOk = false): int
    {
        $p = self::paise($text);
        if ($p === null || (!$zeroOk && $p === 0)) throw new InvalidArgumentException($label . ': enter an amount.');
        return $p;
    }

    private static function date($text, string $label): string
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $text);
        if (!$d || $d->format('Y-m-d') !== (string) $text) throw new InvalidArgumentException($label . ': choose a date.');
        return (string) $text;
    }

    private static function text($value, int $max, string $required = ''): string
    {
        $v = mb_substr(trim((string) $value), 0, $max);
        if ($v === '' && $required !== '') throw new InvalidArgumentException($required . ' is needed.');
        return $v;
    }

    private static function component($value): string
    {
        if (!isset(self::COMPONENTS[(string) $value])) throw new InvalidArgumentException('Choose project or staff.');
        return (string) $value;
    }

    // ---- projects and categories --------------------------------------------------------------------

    public function projects(): array { return $this->rows('SELECT * FROM finance_projects ORDER BY starts_on DESC, id DESC'); }

    public function project(int $id): ?array { return $this->rows('SELECT * FROM finance_projects WHERE id = ?', [$id])[0] ?? null; }

    private function need(int $id): array
    {
        $p = $this->project($id);
        if (!$p) throw new InvalidArgumentException('That project does not exist.');
        return $p;
    }

    /** Optional with a new project: the approved total, and what has already arrived after TDS for each component. */
    public function createProject(array $in, string $by): int
    {
        $name = self::text($in['name'] ?? '', 200, 'A project name');
        $start = self::date($in['starts_on'] ?? '', 'Start date');
        $end = self::date($in['ends_on'] ?? '', 'End date');
        if ($end < $start) throw new InvalidArgumentException('The end date is before the start date.');
        $approved = self::optionalAmount($in['approved_total'] ?? '', 'Total approved');
        $drive = self::driveUrl($in['drive_url'] ?? '');
        return $this->atomically(function () use ($in, $name, $start, $end, $approved, $drive, $by) {
            $this->q('INSERT INTO finance_projects (name, wmf_ref, iiith_ref, starts_on, ends_on, original_ends_on, approved_total_paise, created_by, drive_url) VALUES (?,?,?,?,?,?,?,?,?)',
                [$name, self::text($in['wmf_ref'] ?? '', 100), self::text($in['iiith_ref'] ?? '', 100), $start, $end, $end, $approved, $by, $drive]);
            $id = (int) $this->db->lastInsertId();
            $this->q('INSERT INTO finance_project_categories (project_id, category_id, active, requestable)
                      SELECT ?, id, 1, requestable FROM finance_categories WHERE standard = 1 AND active = 1', [$id]);
            $this->log('project_created', $id, "$name, $start to $end" . ($approved === null ? '' : ', approved ' . self::money($approved)), $by);
            foreach (array_keys(self::COMPONENTS) as $comp) {
                $net = trim((string) ($in["received_$comp"] ?? ''));
                if ($net !== '') $this->addRelease($id, ['released_on' => ($in['received_on'] ?? '') ?: date('Y-m-d'), 'component' => $comp, 'net' => $net], '', $by);
            }
            return $id;
        });
    }

    private static function optionalAmount($text, string $label): ?int
    {
        return trim((string) $text) === '' ? null : self::amount($text, $label, true);
    }

    /** Everything but the end date, which changes through changeEndDate() so that its history is kept. */
    public function updateProject(int $id, array $in, string $by): void
    {
        ProjectClosureModel::guard($this->db, $id, 'financial');
        $p = $this->need($id);
        $new = ['name' => self::text($in['name'] ?? '', 200, 'A project name'), 'wmf_ref' => self::text($in['wmf_ref'] ?? '', 100),
            'iiith_ref' => self::text($in['iiith_ref'] ?? '', 100), 'starts_on' => self::date($in['starts_on'] ?? '', 'Start date'),
            'drive_url' => isset($in['drive_url']) ? self::driveUrl($in['drive_url']) : $p['drive_url']];
        if ($new['starts_on'] > $p['ends_on']) throw new InvalidArgumentException('The start date is after the end date.');
        $changes = [];
        foreach ($new as $k => $v) if ($v !== $p[$k]) $changes[] = "$k: {$p[$k]} -> $v";
        $approved = $p['approved_total_paise'] === null ? null : (int) $p['approved_total_paise'];
        if (isset($in['approved_total'])) {
            $next = self::optionalAmount($in['approved_total'], 'Total approved');
            $show = fn($v) => $v === null ? 'not set' : self::money($v);
            if ($next !== $approved) $changes[] = 'approved total: ' . $show($approved) . ' -> ' . $show($next);
            $approved = $next;
        }
        if (!$changes) return;
        $this->q('UPDATE finance_projects SET name = ?, wmf_ref = ?, iiith_ref = ?, starts_on = ?, drive_url = ?, approved_total_paise = ? WHERE id = ?', [...array_values($new), $approved, $id]);
        $this->log('project_updated', $id, implode('; ', $changes), $by);
    }

    public function changeEndDate(int $id, $newEnd, $reason, string $attachment, string $by): void
    {
        ProjectClosureModel::guard($this->db, $id, 'financial');
        $p = $this->need($id);
        $end = self::date($newEnd, 'New end date');
        $why = self::text($reason, 500, 'A reason');
        if ($end === $p['ends_on']) throw new InvalidArgumentException('That is already the end date.');
        if ($end < $p['starts_on']) throw new InvalidArgumentException('The end date is before the start date.');
        $last = $this->q('SELECT MAX(spent_on) FROM finance_expenses WHERE project_id = ? AND voided_at IS NULL', [$id])->fetchColumn();
        if ($last && $end < $last) throw new InvalidArgumentException("There is an expense dated $last, so the project cannot end before that.");
        $this->q('INSERT INTO finance_date_changes (project_id, old_end, new_end, reason, attachment, created_by) VALUES (?,?,?,?,?,?)',
            [$id, $p['ends_on'], $end, $why, $attachment, $by]);
        $this->q('UPDATE finance_projects SET ends_on = ? WHERE id = ?', [$end, $id]);
        $this->log('end_date_changed', $id, "{$p['ends_on']} -> $end: $why", $by);
    }

    public function dateChanges(int $id): array { return $this->rows('SELECT * FROM finance_date_changes WHERE project_id = ? ORDER BY id', [$id]); }

    /** A project's own categories, with its settings. Without a project: every name, for labels. */
    public function categories(bool $activeOnly = false, ?int $project = null): array
    {
        if ($project === null) return $this->rows('SELECT * FROM finance_categories' . ($activeOnly ? ' WHERE active = 1' : '') . ' ORDER BY id');
        return $this->rows('SELECT c.id, c.name, pc.active, pc.requestable FROM finance_project_categories pc JOIN finance_categories c ON c.id = pc.category_id
            WHERE pc.project_id = ?' . ($activeOnly ? ' AND pc.active = 1' : '') . ' ORDER BY c.id', [$project]);
    }

    /** Adds a category to this project only. A name another project uses is shared, its settings are not. */
    public function addCategory(int $project, $name, string $by): void
    {
        ProjectClosureModel::guard($this->db, $project, 'financial');
        $this->need($project);
        $name = self::text($name, 100, 'A category name');
        $same = fn($c) => mb_strtolower($c['name']) === mb_strtolower($name);
        if (array_filter($this->categories(false, $project), $same)) throw new InvalidArgumentException('This project already has that category.');
        $this->atomically(function () use ($project, $name, $same) {
            $known = current(array_filter($this->categories(), $same));
            if ($known) {
                $id = (int) $known['id'];
            } else {
                $this->q('INSERT INTO finance_categories (name, standard) VALUES (?, 0)', [$name]);
                $id = (int) $this->db->lastInsertId();
            }
            $this->q('INSERT INTO finance_project_categories (project_id, category_id) VALUES (?, ?)', [$project, $id]);
        });
        $this->log('category_added', $project, $name, $by);
    }

    /** Hidden categories keep their past entries; they are just not offered for new ones. */
    public function setCategoryActive(int $project, int $id, bool $active, string $by): void
    {
        ProjectClosureModel::guard($this->db, $project, 'financial');
        $this->q('UPDATE finance_project_categories SET active = ? WHERE project_id = ? AND category_id = ?', [(int) $active, $project, $id]);
        $this->log($active ? 'category_shown' : 'category_hidden', $project, "category #$id", $by);
    }

    private function categoryId($id, int $project): int
    {
        $found = $this->q('SELECT category_id FROM finance_project_categories WHERE project_id = ? AND category_id = ?', [$project, (int) $id])->fetchColumn();
        if (!$found) throw new InvalidArgumentException('Choose a category.');
        return (int) $found;
    }

    // ---- budget -------------------------------------------------------------------------------------

    /** Add or correct a line. An empty approved amount means WMF has not decided yet. */
    public function setBudgetLine(int $project, $category, $component, $requested, $approved, string $by): void
    {
        ProjectClosureModel::guard($this->db, $project, 'financial');
        $this->need($project);
        $cat = $this->categoryId($category, $project);
        $comp = self::component($component);
        $ask = self::amount($requested === '' ? '0' : $requested, 'Requested', true);
        $ok = trim((string) $approved) === '' ? null : self::amount($approved, 'Approved', true);
        $old = null;
        foreach ($this->budget($project) as $l) if ((int) $l['category_id'] === $cat && $l['component'] === $comp) $old = $l;
        $new = self::afterTds((int) $ok, $comp) + ($old['moved'] ?? 0);
        if ($old && ($old['spent'] > 0 || $old['moved']) && $new < $old['revised'] && $new < $old['spent']) {
            throw new InvalidArgumentException('That approved amount would be less than what has already been spent (plus TDS) or moved out.');
        }
        $this->q('INSERT INTO finance_budget_lines (project_id, category_id, component, requested_paise, approved_paise) VALUES (?,?,?,?,?)
                  ON DUPLICATE KEY UPDATE requested_paise = VALUES(requested_paise), approved_paise = VALUES(approved_paise)', [$project, $cat, $comp, $ask, $ok]);
        $show = fn($v) => $v === null ? 'not decided' : self::money((int) $v);
        $this->log('budget_line', $project, "category #$cat $comp: requested " . $show($old['requested_paise'] ?? null) . ' -> ' . self::money($ask)
            . ', approved ' . $show($old['approved_paise'] ?? null) . ' -> ' . $show($ok), $by);
    }

    /** TDS taken out of a category's budget, at the usual rate for its component. */
    public static function budgetTds(int $paise, string $component): int
    {
        return (int) round(max(0, $paise) * self::TDS_PERCENT[$component] / 100);
    }

    public static function afterTds(int $paise, string $component): int
    {
        return $paise - self::budgetTds($paise, $component);
    }

    /** The rows of the budget table: every line or spending so far, then each active category not yet listed. */
    public function budgetSheet(int $project): array
    {
        $rows = [];
        foreach ($this->budget($project) as $l) {
            $rows[$l['category_id'] . '/' . $l['component']] = $l;
        }
        $listed = array_column($rows, 'category_id');
        foreach ($this->categories(true, $project) as $c) {
            if (in_array($c['id'], $listed)) continue;
            $comp = $c['name'] === 'Staff related expenses' ? 'staff' : 'project';
            $rows[$c['id'] . '/' . $comp] = ['value' => null, 'revised' => 0, 'id' => 0, 'category_id' => (int) $c['id'], 'component' => $comp,
                'category' => $c['name'], 'approved_paise' => null, 'moved' => 0, 'spent' => 0, 'reserved' => 0, 'remaining' => 0];
        }
        return $rows;
    }

    /** Saves the pre-TDS budget of many categories at once, keyed "category/component". Empty means no budget. */
    public function saveBudgets(int $project, array $amounts, string $by): void
    {
        ProjectClosureModel::guard($this->db, $project, 'financial');
        $this->need($project);
        $this->atomically(function () use ($project, $amounts, $by) {
            $rows = $this->budgetSheet($project);
            foreach ($amounts as $key => $text) {
                if (!isset($rows[$key])) continue;
                $r = $rows[$key];
                $value = self::optionalAmount($text, $r['category']);
                $approved = $value;
                $stored = $r['approved_paise'] === null ? null : (int) $r['approved_paise'];
                if ($value === $r['value'] && ($approved === $stored || $r['moved'])) continue;
                if ($value === null && $r['moved']) throw new InvalidArgumentException($r['category'] . ': this line has reallocations, so enter an amount.');
                $this->q('INSERT INTO finance_budget_lines (project_id, category_id, component, requested_paise, approved_paise) VALUES (?,?,?,0,?)
                          ON DUPLICATE KEY UPDATE approved_paise = VALUES(approved_paise), requested_paise = IF(VALUES(approved_paise) IS NULL, 0, requested_paise)',
                    [$project, $r['category_id'], $r['component'], $approved]);
                $this->log('budget_line', $project, "{$r['category']} ({$r['component']}): " . ($r['value'] === null ? 'none' : self::money($r['value']))
                    . ' -> ' . ($value === null ? 'none' : self::money($value)), $by);
            }
        });
    }

    /** One row per category and component that has a budget or an expense. */
    public function budget(int $project): array
    {
        $out = [];
        $blank = fn($cat, $comp, $name) => ['id' => 0, 'category_id' => (int) $cat, 'component' => $comp, 'category' => $name,
            'requested_paise' => 0, 'approved_paise' => null, 'moved' => 0, 'spent' => 0];
        foreach ($this->rows('SELECT l.*, c.name AS category FROM finance_budget_lines l JOIN finance_categories c ON c.id = l.category_id
                              WHERE l.project_id = ? ORDER BY l.component, c.id', [$project]) as $l) {
            $out[$l['category_id'] . '/' . $l['component']] = $l + ['moved' => 0, 'spent' => 0];
        }
        foreach ($this->rows('SELECT e.category_id, e.component, c.name AS category, SUM(e.total_paise) AS spent FROM finance_expenses e
                              JOIN finance_categories c ON c.id = e.category_id WHERE e.project_id = ? AND e.voided_at IS NULL
                              GROUP BY e.category_id, e.component, c.name', [$project]) as $s) {
            $k = $s['category_id'] . '/' . $s['component'];
            $out[$k] = $out[$k] ?? $blank($s['category_id'], $s['component'], $s['category']);
            $out[$k]['spent'] = (int) $s['spent'];
        }
        // What open reservations still hold in each line.
        $names = array_column($this->categories(), 'name', 'id');
        foreach ($this->reservations($project) as $r) {
            if (!$r['left'] || !$r['category_id']) continue;
            $k = $r['category_id'] . '/' . $r['component'];
            $out[$k] = $out[$k] ?? $blank($r['category_id'], $r['component'], $names[$r['category_id']]);
            $out[$k]['reserved'] = ($out[$k]['reserved'] ?? 0) + $r['left'];
        }
        $moves = $this->moves($project);
        foreach ($out as &$l) {
            foreach ($moves as $m) {
                if ((int) $m['to_line'] === (int) $l['id']) $l['moved'] += (int) $m['amount_paise'];
                if ((int) $m['from_line'] === (int) $l['id']) $l['moved'] -= (int) $m['amount_paise'];
            }
            $l['value'] = $l['approved_paise'] !== null ? (int) $l['approved_paise'] : ((int) $l['requested_paise'] ?: null);
            $l['revised'] = self::afterTds((int) $l['value'], $l['component']) + $l['moved'];
            $l['reserved'] = $l['reserved'] ?? 0;
            $l['remaining'] = $l['revised'] - $l['spent'] - $l['reserved'];
        }
        unset($l);
        return array_values($out);
    }

    public function moves(int $project): array { return $this->rows('SELECT * FROM finance_budget_moves WHERE project_id = ? ORDER BY id', [$project]); }

    /** Reallocate money, after TDS, between two lines. Approved budgets and the project total do not change. */
    public function move(int $project, int $from, int $to, $amount, $on, $reason, string $attachment, string $by): void
    {
        ProjectClosureModel::guard($this->db, $project, 'financial');
        $sum = self::amount($amount, 'Amount');
        $date = self::date($on, 'Date');
        $why = self::text($reason, 500, 'A reason');
        $lines = array_column($this->budget($project), null, 'id');
        if ($from === $to || !$from || !$to || !isset($lines[$from], $lines[$to])) throw new InvalidArgumentException('Choose two different budget lines.');
        $free = $lines[$from]['remaining'];
        if ($sum > $free) throw new InvalidArgumentException('Only ₹' . self::money(max(0, $free)) . ' in that line is neither spent nor reserved.');
        $this->q('INSERT INTO finance_budget_moves (project_id, from_line, to_line, amount_paise, moved_on, reason, attachment, created_by) VALUES (?,?,?,?,?,?,?,?)',
            [$project, $from, $to, $sum, $date, $why, $attachment, $by]);
        $this->log('budget_moved', $project, '₹' . self::money($sum) . " from line #$from to line #$to: $why", $by);
    }

    // ---- money in -----------------------------------------------------------------------------------

    /** Either the amount received after TDS ('net', what the bank shows) or the 'gross' amount. */
    public function addRelease(int $project, array $in, string $attachment, string $by): int
    {
        ProjectClosureModel::guard($this->db, $project, 'financial');
        $this->need($project);
        $comp = self::component($in['component'] ?? '');
        $rate = self::TDS_PERCENT[$comp];
        $tds = self::optionalAmount($in['tds'] ?? '', 'TDS');
        if (trim((string) ($in['net'] ?? '')) !== '') {
            $net = self::amount($in['net'], 'Amount received');
            $tds = $tds ?? (int) round($net * $rate / (100 - $rate));
            $gross = $net + $tds;
        } else {
            $gross = self::amount($in['gross'] ?? '', 'Amount received');
            $tds = $tds ?? (int) round($gross * $rate / 100);
        }
        if ($tds > $gross) throw new InvalidArgumentException('TDS cannot be more than the gross amount.');
        $this->q('INSERT INTO finance_releases (project_id, released_on, component, gross_paise, tds_paise, net_paise, bank_ref, attachment, created_by) VALUES (?,?,?,?,?,?,?,?,?)',
            [$project, self::date($in['released_on'] ?? '', 'Date'), $comp, $gross, $tds, $gross - $tds, self::text($in['bank_ref'] ?? '', 100), $attachment, $by]);
        $id = (int) $this->db->lastInsertId();
        $this->log('release_added', $project, "release #$id: gross " . self::money($gross) . ', TDS ' . self::money($tds), $by);
        return $id;
    }

    /** Interest the bank paid on project money. It can be spent, but is not part of the grant: no TDS is worked out. */
    public function addInterest(int $project, array $in, string $attachment, string $by): int
    {
        ProjectClosureModel::guard($this->db, $project, 'financial');
        $this->need($project);
        $sum = self::amount($in['amount'] ?? '', 'Interest amount');
        $this->q("INSERT INTO finance_releases (project_id, released_on, component, gross_paise, tds_paise, net_paise, bank_ref, attachment, created_by) VALUES (?,?,'interest',?,0,?,?,?,?)",
            [$project, self::date($in['received_on'] ?? '', 'Date'), $sum, $sum, self::text($in['bank_ref'] ?? '', 100), $attachment, $by]);
        $id = (int) $this->db->lastInsertId();
        $this->log('interest_added', $project, "release #$id: " . self::money($sum), $by);
        return $id;
    }

    public function releases(int $project): array { return $this->rows('SELECT * FROM finance_releases WHERE project_id = ? ORDER BY released_on, id', [$project]); }

    // ---- expenses -----------------------------------------------------------------------------------

    public static function voucher(array $e): string { return (string) $e['seq']; }

    private static function fingerprint(array $e): string
    {
        return hash('sha256', implode('|', [$e['spent_on'], $e['category_id'], mb_strtolower($e['description']), mb_strtolower($e['vendor']),
            number_format((float) $e['units'], 2, '.', ''), $e['unit_paise'], mb_strtolower($e['receipt_no'])]));
    }

    /** Checks one expense and returns it ready to store. */
    private function cleanExpense(array $p, array $in): array
    {
        $on = self::date($in['spent_on'] ?? '', 'Date');
        if ($on < $p['starts_on'] || $on > $p['ends_on']) throw new InvalidArgumentException("The date must be between {$p['starts_on']} and {$p['ends_on']}.");
        $units = trim((string) ($in['units'] ?? ''));
        if (!preg_match('/^\d{1,7}(\.\d{1,2})?$/', $units) || (float) $units <= 0) throw new InvalidArgumentException('Number of units: enter a number above zero.');
        $unit = self::amount($in['unit_price'] ?? '', 'Unit price');
        $rate = trim((string) ($in['inr_per_usd'] ?? ''));
        if (!is_numeric($rate) || (float) $rate <= 0 || (float) $rate > 100000) throw new InvalidArgumentException('Enter the exchange rate (rupees per US dollar).');
        $mode = (string) ($in['payment_mode'] ?? '');
        return [
            'spent_on' => $on, 'category_id' => $this->categoryId($in['category_id'] ?? 0, (int) $p['id']), 'component' => self::component($in['component'] ?? ''),
            'description' => self::text($in['description'] ?? '', 500, 'A description'), 'location' => self::text($in['location'] ?? '', 200),
            'units' => $units, 'unit_paise' => $unit, 'total_paise' => (int) round((float) $units * $unit), 'inr_per_usd' => number_format((float) $rate, 4, '.', ''),
            'vendor' => self::text($in['vendor'] ?? '', 200), 'payment_mode' => in_array($mode, self::PAYMENT_MODES, true) ? $mode : 'Other',
            'txn_ref' => self::text($in['txn_ref'] ?? '', 100), 'receipt_no' => self::text($in['receipt_no'] ?? '', 100),
            'receipt_status' => self::receiptStatus($in['receipt_status'] ?? ''),
        ];
    }

    private function insertExpense(int $project, array $e, string $file, string $by): int
    {
        // Lock the project so two entries cannot take the same voucher number.
        $past = $this->q('SELECT past_spent_paise FROM finance_projects WHERE id = ? FOR UPDATE', [$project])->fetchColumn();
        if ($past !== null && $past !== false) throw new InvalidArgumentException('This project is recorded by its totals, so expenses cannot be added to it.');
        $seq = (int) $this->q('SELECT COALESCE(MAX(seq), 0) + 1 FROM finance_expenses WHERE project_id = ?', [$project])->fetchColumn();
        $row = ['project_id' => $project, 'seq' => $seq] + $e + ['receipt_file' => $file, 'fingerprint' => self::fingerprint($e), 'created_by' => $by];
        $this->q('INSERT INTO finance_expenses (' . implode(',', array_keys($row)) . ') VALUES (' . implode(',', array_fill(0, count($row), '?')) . ')', array_values($row));
        return (int) $this->db->lastInsertId();
    }

    private function atomically(callable $work)
    {
        if ($this->db->inTransaction()) return $work();
        $this->db->beginTransaction();
        try {
            $result = $work();
            $this->db->commit();
            return $result;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function addExpense(int $project, array $in, string $file, string $by): int
    {
        ProjectClosureModel::guard($this->db, $project, 'financial');
        $e = $this->cleanExpense($this->need($project), $in);
        $id = $this->atomically(function () use ($project, $e, $in, $file, $by) {
            $this->q('SELECT id FROM finance_projects WHERE id = ? FOR UPDATE', [$project]);
            $for = (int) ($in['reservation_id'] ?? 0);
            $held = 0;
            foreach ($this->reservations($project) as $r) {
                if ((int) $r['id'] === $for && !$r['closed_at']) { $held = $r['left']; $for = -1; }
            }
            if ($for > 0) throw new InvalidArgumentException('That reservation is closed or does not exist.');
            // What the expense takes out of the bank beyond what its own reservation covers comes out of free money.
            $t = $this->totals($project);
            $uncovered = $e['total_paise'] - min($e['total_paise'], $held);
            $others = $t['reserved'] - $held;
            if ($others + max(0, $held - $e['total_paise']) > 0 && $uncovered > max(0, $t['free']) && empty($in['use_reserved'])) {
                throw new InvalidArgumentException('This would use money reserved for planned activities. Only ₹' . number_format(max(0, $t['free']) / 100, 2)
                    . ' is free. Tick "Use reserved money" to add it anyway.');
            }
            $id = $this->insertExpense($project, $e, $file, $by);
            if (!empty($in['reservation_id'])) $this->q('UPDATE finance_expenses SET reservation_id = ? WHERE id = ?', [(int) $in['reservation_id'], $id]);
            return $id;
        });
        $this->log('expense_added', $project, "expense #$id: " . self::money($e['total_paise']) . ', ' . $e['description'], $by);
        return $id;
    }

    public function expenses(int $project): array
    {
        return $this->rows('SELECT e.*, c.name AS category FROM finance_expenses e JOIN finance_categories c ON c.id = e.category_id
                            WHERE e.project_id = ? ORDER BY e.spent_on, e.seq', [$project]);
    }

    /** Marks whether an expense's receipt is in the Drive folder. */
    public function setReceiptStatus(int $project, int $expense, $status, string $by): void
    {
        ProjectClosureModel::guard($this->db, $project, 'financial');
        if (!in_array($status, self::RECEIPT_STATUSES, true)) throw new InvalidArgumentException('Choose a receipt status.');
        $st = $this->q('UPDATE finance_expenses SET receipt_status = ? WHERE id = ? AND project_id = ? AND voided_at IS NULL', [$status, $expense, $project]);
        if ($st->rowCount()) { $this->log('receipt_status', $project, "expense #$expense: $status", $by); return; }
        // Nothing changed: fine if it already says so, but not if the entry is voided or gone.
        $now = $this->q('SELECT receipt_status FROM finance_expenses WHERE id = ? AND project_id = ? AND voided_at IS NULL', [$expense, $project])->fetchColumn();
        if ($now !== $status) throw new InvalidArgumentException('That expense cannot be changed.');
    }

    /** $kind is 'expense' or 'release'. */
    public function void(string $kind, int $project, int $id, $reason, string $by): void
    {
        ProjectClosureModel::guard($this->db, $project, 'financial');
        $table = ['expense' => 'finance_expenses', 'release' => 'finance_releases'][$kind] ?? null;
        if (!$table) throw new InvalidArgumentException('Nothing to void.');
        $why = self::text($reason, 500, 'A reason');
        $done = $this->q("UPDATE $table SET voided_at = NOW(), voided_by = ?, void_reason = ? WHERE id = ? AND project_id = ? AND voided_at IS NULL", [$by, $why, $id, $project])->rowCount();
        if (!$done) throw new InvalidArgumentException('That entry is already voided or does not exist.');
        $this->log($kind . '_voided', $project, "$kind #$id: $why", $by);
    }

    /** Reservations of a project, oldest planned first. 'left' is what an open one still holds. */
    public function reservations(int $project): array
    {
        $rows = $this->rows('SELECT r.*, COALESCE((SELECT SUM(e.total_paise) FROM finance_expenses e WHERE e.reservation_id = r.id AND e.voided_at IS NULL), 0) AS used
                             FROM finance_reservations r WHERE r.project_id = ? ORDER BY r.planned_on, r.id', [$project]);
        foreach ($rows as &$r) {
            $r['used'] = (int) $r['used'];
            $r['left'] = $r['closed_at'] ? 0 : max(0, (int) $r['amount_paise'] - $r['used']);
        }
        unset($r);
        return $rows;
    }

    public function setCategoryRequestable(int $project, int $id, bool $on, string $by): void
    {
        ProjectClosureModel::guard($this->db, $project, 'financial');
        $this->q('UPDATE finance_project_categories SET requestable = ? WHERE project_id = ? AND category_id = ?', [(int) $on, $project, $id]);
        $this->log($on ? 'category_requestable' : 'category_not_requestable', $project, "category #$id", $by);
    }

    /** Categories organisers may ask money from in this project. */
    public function requestableCategories(int $project): array
    {
        // Every category finance has opened to requests, whatever is left in its budget: finance decides.
        return array_column(array_filter($this->categories(true, $project), fn($c) => $c['requestable']), 'name', 'id');
    }

    /** Requests with their project and category names, newest first. Filter by project, by requester, or neither. */
    public function fundRequests(?int $project = null, ?string $by = null): array
    {
        $where = []; $args = [];
        if ($project !== null) { $where[] = 'q.project_id = ?'; $args[] = $project; }
        if ($by !== null) { $where[] = 'q.requested_by = ?'; $args[] = $by; }
        return $this->rows('SELECT q.*, p.name AS project, c.name AS category FROM finance_fund_requests q
            JOIN finance_projects p ON p.id = q.project_id JOIN finance_categories c ON c.id = q.category_id'
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY q.id DESC', $args);
    }

    /** Unfinished projects whose ledger is open, the soonest first. */
    private function openProjects(): array
    {
        return $this->rows("SELECT p.* FROM finance_projects p WHERE p.ends_on >= ? AND NOT EXISTS
            (SELECT 1 FROM project_closures c WHERE c.project_id = p.id AND c.kind = 'financial' AND c.reopened_at IS NULL) ORDER BY p.starts_on, p.id",
            [(new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d')]);
    }

    /** Every category that can be asked for now. Requesters are not told which project it belongs to. */
    public function openCategories(): array
    {
        $all = [];
        foreach ($this->openProjects() as $p) $all += $this->requestableCategories((int) $p['id']);
        return $all;
    }

    /** The project a request is filed under: the latest started of those running on the activity's first day, else the next, else the last. */
    private function projectForRequest(string $from, array $categories): int
    {
        $fit = array_values(array_filter($this->openProjects(), fn($p) => !array_diff($categories, array_keys($this->requestableCategories((int) $p['id'])))));
        if (!$fit) throw new InvalidArgumentException('These budget lines cannot be asked for together. Send them as separate requests.');
        foreach (array_reverse($fit) as $p) if ($p['starts_on'] <= $from && $from <= $p['ends_on']) return (int) $p['id'];
        foreach ($fit as $p) if ($p['starts_on'] > $from) return (int) $p['id'];
        return (int) end($fit)['id'];
    }

    /** Moves a pending request to another project's ledger. */
    public function moveRequest(int $project, int $id, int $to, string $by): void
    {
        ProjectClosureModel::guard($this->db, $project, 'financial');
        ProjectClosureModel::guard($this->db, $to, 'financial');
        $this->need($to);
        $this->atomically(function () use ($project, $id, $to, $by) {
            $r = $this->pendingRequest($project, $id);
            $this->q('INSERT IGNORE INTO finance_project_categories (project_id, category_id, active, requestable) VALUES (?, ?, 1, 1)', [$to, $r['category_id']]);
            $this->q('UPDATE finance_fund_requests SET project_id = ? WHERE id = ?', [$to, $id]);
            $this->log('funds_request_moved', $to, "request #$id from project #$project", $by);
        });
    }

    public function requestFunds(array $in, string $by): void
    {
        if (empty($in['project_id'])) {
            $wanted = array_keys(array_filter((array) ($in['amounts'] ?? []), fn($a) => trim((string) $a) !== ''));
            if (!$wanted) throw new InvalidArgumentException('Enter an amount against at least one budget line.');
            $in['project_id'] = $this->projectForRequest(self::date($in['planned_on'] ?? '', 'Activity start date'), array_map('intval', $wanted));
        }
        ProjectClosureModel::guard($this->db, (int) ($in['project_id'] ?? 0), 'financial');
        $p = $this->need((int) ($in['project_id'] ?? 0));
        $today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
        if ($today > $p['ends_on']) throw new InvalidArgumentException('Money can be requested only from a project that has not ended.');
        $name = self::text($in['name'] ?? '', 200, 'The activity name');
        $on = self::date($in['planned_on'] ?? '', 'Activity start date');
        $to = trim((string) ($in['planned_to'] ?? '')) === '' ? $on : self::date($in['planned_to'], 'Activity end date');
        if ($on < $today) throw new InvalidArgumentException('The activity cannot start in the past.');
        if ($to < $on) throw new InvalidArgumentException('The activity ends before it starts.');
        $details = self::text($in['details'] ?? '', 1000, 'The reason');
        $categories = $this->requestableCategories((int) $p['id']);
        $asked = [];   // category id => paise
        foreach ((array) ($in['amounts'] ?? []) as $category => $amount) {
            if (trim((string) $amount) === '') continue;
            if (!isset($categories[(int) $category])) throw new InvalidArgumentException('One of the budget lines cannot be requested from.');
            $asked[(int) $category] = self::amount($amount, $categories[(int) $category]);
        }
        if (!$asked) throw new InvalidArgumentException('Enter an amount against at least one budget line.');
        $this->atomically(function () use ($p, $asked, $categories, $name, $on, $to, $details, $by) {
            foreach ($asked as $category => $paise) {
                $this->q('INSERT INTO finance_fund_requests (project_id, category_id, name, amount_paise, planned_on, planned_to, details, requested_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                    [(int) $p['id'], $category, $name, $paise, $on, $to, $details, $by]);
                $this->log('funds_requested', (int) $p['id'], "$name, {$categories[$category]}: " . self::money($paise), $by);
            }
        });
    }

    private function pendingRequest(int $project, int $id): array
    {
        $r = $this->rows("SELECT * FROM finance_fund_requests WHERE id = ? AND project_id = ? AND status = 'Pending' FOR UPDATE", [$id, $project])[0] ?? null;
        if (!$r) throw new InvalidArgumentException('That request is already decided or does not exist.');
        return $r;
    }

    /**
     * Approves a request and reserves its money; returns it as decided. $when may hold from and to (the dates finance
     * approves, else those asked for) and ahead, to reserve more than is in the bank yet.
     */
    public function approveRequest(int $project, int $id, $amount, $note, string $by, array $when = []): array
    {
        ProjectClosureModel::guard($this->db, $project, 'financial');
        $paise = self::amount($amount, 'Amount');
        $note = self::text($note, 500);
        return $this->atomically(function () use ($project, $id, $paise, $note, $by, $when) {
            $r = $this->pendingRequest($project, $id);
            $p = $this->need($project);
            $from = self::date(($when['from'] ?? '') ?: $r['planned_on'], 'Approved start date');
            $to = self::date(($when['to'] ?? '') ?: max($from, $r['planned_to'] ?? $from), 'Approved end date');
            if ($to < $from) throw new InvalidArgumentException('The approved dates end before they start.');
            // Expenses can only be dated inside the project.
            if ($from < $p['starts_on'] || $to > $p['ends_on']) throw new InvalidArgumentException('Approve dates within the project, or change its end date first.');
            // The line the Budget tab shows for the category the organiser chose.
            $line = current(preg_grep('~^' . (int) $r['category_id'] . '/~', array_keys($this->budgetSheet($project))));
            $line = $line ?: (int) $r['category_id'] . '/project';   // the category has since been hidden
            $this->reserve($project, $r['name'], self::money($paise), $from, $line, $by, !empty($when['ahead']));
            $this->q("UPDATE finance_fund_requests SET status = 'Reserved', reserved_paise = ?, decision_note = ?, approved_from = ?, approved_to = ?, decided_by = ?, decided_at = NOW() WHERE id = ?", [$paise, $note, $from, $to, $by, $id]);
            return ['reserved_paise' => $paise, 'decision_note' => $note, 'approved_from' => $from, 'approved_to' => $to] + $r;
        });
    }

    public function declineRequest(int $project, int $id, $note, string $by): array
    {
        ProjectClosureModel::guard($this->db, $project, 'financial');
        $note = self::text($note, 500, 'A reason');
        return $this->atomically(function () use ($project, $id, $note, $by) {
            $r = $this->pendingRequest($project, $id);
            $this->q("UPDATE finance_fund_requests SET status = 'Declined', decision_note = ?, decided_by = ?, decided_at = NOW() WHERE id = ?", [$note, $by, $id]);
            $this->log('funds_request_declined', $project, "request #$id: $note", $by);
            return ['decision_note' => $note] + $r;
        });
    }

    /** "category/component", as the Budget tab keys its lines. */
    private function budgetLineKey($line, int $project): array
    {
        [$category, $component] = explode('/', (string) $line, 2) + [1 => ''];
        return [$this->categoryId($category, $project), self::component($component)];
    }

    /** Puts an open reservation under a budget line, or moves it to another one. */
    public function setReservationLine(int $project, int $id, $line, string $by): void
    {
        ProjectClosureModel::guard($this->db, $project, 'financial');
        [$category, $component] = $this->budgetLineKey($line, $project);
        $open = $this->q('SELECT id FROM finance_reservations WHERE id = ? AND project_id = ? AND closed_at IS NULL', [$id, $project])->fetchColumn();
        if (!$open) throw new InvalidArgumentException('That reservation is closed or does not exist.');
        $this->q('UPDATE finance_reservations SET category_id = ?, component = ? WHERE id = ?', [$category, $component, $id]);
        $this->log('reservation_category', $project, "reservation #$id: category #$category $component", $by);
    }

    /** Holds back money under one budget line: only money in the bank and not already reserved, unless $ahead. */
    public function reserve(int $project, $name, $amount, $on, $line, string $by, bool $ahead = false): void
    {
        ProjectClosureModel::guard($this->db, $project, 'financial');
        $this->need($project);
        $name = self::text($name, 200, 'The activity name');
        $paise = self::amount($amount, 'Amount');
        $on = self::date($on, 'Planned date');
        [$category, $component] = $this->budgetLineKey($line, $project);
        $this->atomically(function () use ($project, $name, $paise, $on, $category, $component, $by, $ahead) {
            $this->q('SELECT id FROM finance_projects WHERE id = ? FOR UPDATE', [$project]);
            $free = max(0, $this->totals($project)['free']);
            if ($paise > $free && !$ahead) throw new InvalidArgumentException('Only ₹' . number_format($free / 100, 2) . ' in the bank is free to reserve.');
            $this->q('INSERT INTO finance_reservations (project_id, name, category_id, component, amount_paise, planned_on, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$project, $name, $category, $component, $paise, $on, $by]);
            $this->log('reservation_added', $project, "$name: " . self::money($paise), $by);
        });
    }

    /** Ends a reservation; whatever it still held is free again. */
    public function closeReservation(int $project, int $id, string $by): void
    {
        ProjectClosureModel::guard($this->db, $project, 'financial');
        $done = $this->q('UPDATE finance_reservations SET closed_at = NOW(), closed_by = ? WHERE id = ? AND project_id = ? AND closed_at IS NULL', [$by, $id, $project])->rowCount();
        if (!$done) throw new InvalidArgumentException('That reservation is already closed or does not exist.');
        $this->log('reservation_closed', $project, "reservation #$id", $by);
    }

    public function totals(int $project): array
    {
        $t = ['requested' => 0, 'approved' => 0, 'allocated' => 0, 'spent' => 0, 'gross' => 0, 'tds' => 0, 'net' => 0, 'interest' => 0, 'missing_receipts' => 0];
        foreach ($this->budget($project) as $l) {
            $t['requested'] += (int) $l['requested_paise'];
            $t['allocated'] += (int) $l['approved_paise'];
            $t['spent'] += $l['spent'];
        }
        $total = $this->project($project)['approved_total_paise'] ?? null;
        $t['approved'] = $total === null ? $t['allocated'] : (int) $total;
        foreach ($this->releases($project) as $r) {
            if ($r['voided_at']) continue;
            if ($r['component'] === 'interest') { $t['interest'] += (int) $r['net_paise']; continue; }
            foreach (['gross', 'tds', 'net'] as $k) $t[$k] += (int) $r[$k . '_paise'];
        }
        $t['missing_receipts'] = (int) $this->q("SELECT COUNT(*) FROM finance_expenses WHERE project_id = ? AND voided_at IS NULL AND receipt_status = 'Pending'", [$project])->fetchColumn();
        $t['in_hand'] = $t['net'] + $t['interest'] - $t['spent'];
        $t['reserved'] = array_sum(array_column($this->reservations($project), 'left'));
        $t['free'] = $t['in_hand'] - $t['reserved'];
        $t['unused'] = $t['approved'] - $t['spent'];
        $t['to_receive'] = $t['approved'] - $t['gross'];
        $p = $this->project($project);
        if (isset($p['past_spent_paise'])) {   // totals only: nothing is left in hand or still to come
            $t['spent'] = (int) $p['past_spent_paise'];
            $t['tds'] = (int) ($p['past_tds_paise'] ?? 0);
            $t['interest'] = (int) ($p['past_interest_paise'] ?? $t['interest']);
            $t['in_hand'] = $t['free'] = $t['to_receive'] = 0;
            $t['unused'] = $t['approved'] - $t['spent'];
        }
        return $t;
    }

    // ---- import of the old spreadsheet (CSV) --------------------------------------------------------

    /** Reads the WMF expense sheet saved as CSV. */
    public function readCsv(int $project, string $csv, $fallbackRate, string $defaultComponent): array
    {
        $p = $this->need($project);
        $h = fopen('php://temp', 'r+');
        fwrite($h, preg_replace('/^\xEF\xBB\xBF/', '', $csv));
        rewind($h);
        $cats = [];
        foreach ($this->categories(false, (int) $p['id']) as $c) $cats[mb_strtolower($c['name'])] = (int) $c['id'];
        if (isset($cats['merchandise'])) $cats['merchendize'] = $cats['merchandise'];   // as spelled in the old dropdown

        $have = [];
        foreach ($this->rows('SELECT fingerprint, COUNT(*) AS n FROM finance_expenses WHERE project_id = ? GROUP BY fingerprint', [$project]) as $r) {
            $have[$r['fingerprint']] = (int) $r['n'];
        }
        $cols = null; $line = 0; $rows = []; $seen = [];
        while (($cells = fgetcsv($h, 0, ',', '"', '')) !== false) {
            $line++;
            $norm = array_map(fn($c) => trim(preg_replace('/\s+/u', ' ', mb_strtolower((string) $c))), $cells);
            if ($cols === null) {
                if (in_array('date', $norm, true) && in_array('expense type', $norm, true)) $cols = array_flip(array_filter($norm, 'strlen'));
                continue;
            }
            $get = fn(string $name) => isset($cols[$name]) ? trim((string) ($cells[$cols[$name]] ?? '')) : '';
            $date = $get('date'); $desc = $get('description'); $price = $get('unit price (local)');
            // Blank template rows (some have only a category picked) and the instructions under the header.
            if (($date === '' && $desc === '' && $price === '') || stripos($date, 'please') === 0) continue;

            $row = ['line' => $line, 'data' => null, 'error' => '', 'warnings' => [], 'duplicate' => false, 'label' => trim("$date $desc")];
            try {
                $type = mb_strtolower($get('expense type'));
                if (!isset($cats[$type])) throw new InvalidArgumentException('Unknown category "' . $get('expense type') . '". Add it first.');
                $day = DateTimeImmutable::createFromFormat('!n/j/Y', $date) ?: DateTimeImmutable::createFromFormat('!Y-m-d', $date);
                if (!$day) throw new InvalidArgumentException('Date not understood: use month/day/year.');
                $unit = self::paise($price);
                $usd = self::paise($get('unit price (usd)'));
                if ($unit && $usd) {
                    $rate = $unit / $usd;
                } else {
                    $rate = trim((string) $fallbackRate);
                    if (!is_numeric($rate) || (float) $rate <= 0) throw new InvalidArgumentException('No USD price on this row. Enter an exchange rate for such rows.');
                    $row['warnings'][] = 'No USD price; used your rate.';
                }
                $comp = $get('expense type') === 'Staff related expenses' ? 'staff' : $defaultComponent;
                $data = $this->cleanExpense($p, ['spent_on' => $day->format('Y-m-d'), 'category_id' => $cats[$type], 'component' => $comp,
                    'description' => $desc, 'location' => $get('location of purchase'), 'units' => str_replace(',', '', $get('number of units')),
                    'unit_price' => $price, 'inr_per_usd' => $rate, 'vendor' => $get('vendor'),
                    'receipt_no' => $get('receipt number'), 'receipt_status' => $get('receipt status')]);
                $stated = self::paise($get('expense total (local)'));
                if ($stated !== null && abs($stated - $data['total_paise']) > 100) {
                    $row['warnings'][] = 'The sheet says ' . self::money($stated) . ' but units × price is ' . self::money($data['total_paise']) . '.';
                }
                // Two identical lines in one file are two purchases; the same line already stored is not.
                $key = self::fingerprint($data);
                $seen[$key] = ($seen[$key] ?? 0) + 1;
                $row['duplicate'] = $seen[$key] <= ($have[$key] ?? 0);
                $row['data'] = $data;
            } catch (InvalidArgumentException $e) {
                $row['error'] = $e->getMessage();
            }
            $rows[] = $row;
        }
        fclose($h);
        if ($cols === null) throw new InvalidArgumentException('No header row with "Date" and "Expense type" was found. Save the expense sheet itself as CSV.');

        // A rate far from the others usually means a mistyped price.
        $rates = [];
        foreach ($rows as $r) if ($r['data']) $rates[] = (float) $r['data']['inr_per_usd'];
        sort($rates);
        $mid = $rates ? $rates[intdiv(count($rates), 2)] : 0;
        foreach ($rows as &$r) {
            if ($r['data'] && abs((float) $r['data']['inr_per_usd'] - $mid) > $mid * 0.05) {
                $r['warnings'][] = 'Unusual exchange rate: ' . (float) $r['data']['inr_per_usd'] . ' against a typical ' . $mid . '.';
            }
        }
        unset($r);
        return ['rows' => $rows];
    }

    /** Stores every readable row that is not already there. Returns how many were added. */
    public function import(int $project, string $csv, $fallbackRate, string $defaultComponent, string $by): int
    {
        ProjectClosureModel::guard($this->db, $project, 'financial');
        $count = $this->atomically(function () use ($project, $csv, $fallbackRate, $defaultComponent, $by) {
            $this->q('SELECT id FROM finance_projects WHERE id = ? FOR UPDATE', [$project]);
            $n = 0;
            foreach ($this->readCsv($project, $csv, $fallbackRate, $defaultComponent)['rows'] as $r) {
                if (!$r['data'] || $r['duplicate']) continue;
                $this->insertExpense($project, $r['data'], '', $by);
                $n++;
            }
            return $n;
        });
        if ($count) $this->log('imported', $project, "$count expense(s) from CSV", $by);
        return $count;
    }
}
