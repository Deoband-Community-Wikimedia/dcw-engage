<?php
/**
 * A project application to WMF: budget and targets while it is a draft, a fixed copy once submitted, and on
 * approval a ledger project with its budget lines and metric targets filled in.
 */
require_once __DIR__ . '/FinanceLedger.php';
require_once __DIR__ . '/ProjectMetricsModel.php';

class ProjectApplicationModel
{
    private const CA = 'CA fees';
    private const STAFF = 'Staff related expenses';

    private PDO $db;

    public function __construct(?PDO $db = null) { $this->db = $db ?? DB::getInstance()->getConnection(); }

    private function q(string $sql, array $args = []): PDOStatement
    {
        $st = $this->db->prepare($sql);
        $st->execute($args);
        return $st;
    }

    private function rows(string $sql, array $args = []): array { return $this->q($sql, $args)->fetchAll(PDO::FETCH_ASSOC); }

    private function log(string $action, int $id, string $detail, string $by): void
    {
        AuditLog::activity('application.' . $action, 'Application #' . $id, $detail, $by);
    }

    private function atomically(callable $work)
    {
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

    public function all(): array { return $this->rows('SELECT * FROM project_applications ORDER BY id DESC'); }

    public function get(int $id): ?array { return $this->rows('SELECT * FROM project_applications WHERE id = ?', [$id])[0] ?? null; }

    public function forProject(int $project): ?array { return $this->rows('SELECT * FROM project_applications WHERE project_id = ?', [$project])[0] ?? null; }

    public function items(int $id): array
    {
        return $this->rows('SELECT i.*, c.name AS category FROM project_application_items i JOIN finance_categories c ON c.id = i.category_id
                            WHERE i.application_id = ? ORDER BY i.id', [$id]);
    }

    public function targets(int $id): array { return $this->rows('SELECT * FROM project_application_targets WHERE application_id = ? ORDER BY id', [$id]); }

    /** What a budget item may be filed under, id => name. The CA fee has its own box. */
    public function categories(int $project = 0): array
    {
        // A project that predates its application may have budget under categories of its own.
        return array_column($this->rows('SELECT id, name FROM finance_categories WHERE name <> ? AND ((standard = 1 AND active = 1)
            OR id IN (SELECT category_id FROM finance_budget_lines WHERE project_id = ?)) ORDER BY id', [self::CA, $project]), 'name', 'id');
    }

    /**
     * The application of a project that has none, filled in from its ledger and targets. Returns the id of the one
     * it already has otherwise. Recording its approval changes nothing in the ledger.
     */
    public function createForProject(int $project, string $by): int
    {
        return $this->atomically(function () use ($project, $by) {
            $p = $this->rows('SELECT * FROM finance_projects WHERE id = ? FOR UPDATE', [$project])[0] ?? null;
            if (!$p) throw new InvalidArgumentException('That project does not exist.');
            if ($has = $this->forProject($project)) return (int) $has['id'];

            $this->q('INSERT INTO project_applications (name, starts_on, ends_on, inr_per_usd, project_id, created_by) VALUES (?,?,?,?,?,?)',
                [$p['name'], $p['starts_on'], $p['original_ends_on'], null, $project, $by]);
            $id = (int) $this->db->lastInsertId();
            $ca = 0;
            foreach ($this->rows('SELECT l.*, c.name AS category FROM finance_budget_lines l JOIN finance_categories c ON c.id = l.category_id
                                  WHERE l.project_id = ? ORDER BY c.id', [$project]) as $line) {
                $amount = (int) $line['requested_paise'] ?: (int) $line['approved_paise'];
                if (!$amount) continue;
                if ($line['category'] === self::CA) { $ca += $amount; continue; }
                $this->q('INSERT INTO project_application_items (application_id, category_id, units, unit_paise) VALUES (?,?,1,?)', [$id, $line['category_id'], $amount]);
            }
            $this->q('UPDATE project_applications SET ca_fee_paise = ? WHERE id = ?', [$ca, $id]);
            $keys = ProjectMetricsModel::PEOPLE + ProjectMetricsModel::WIKIS;
            foreach ($this->rows('SELECT metric, target FROM project_metric_targets WHERE project_id = ?', [$project]) as $t) {
                if (isset($keys[$t['metric']])) $this->q('INSERT INTO project_application_targets (application_id, metric, target) VALUES (?,?,?)', [$id, $t['metric'], $t['target']]);
            }
            $this->log('created_for_project', $id, 'project #' . $project, $by);
            return $id;
        });
    }

    public static function total(array $item): int { return (int) round((float) $item['units'] * (int) $item['unit_paise']); }

    private static function amount($text, string $label): int
    {
        $paise = FinanceLedger::paise($text);
        if ($paise === null) throw new InvalidArgumentException($label . ': enter an amount.');
        return $paise;
    }

    private static function short($text, int $max, string $label): string
    {
        $text = trim((string) $text);
        if (mb_strlen($text) > $max) throw new InvalidArgumentException("$label: use at most $max characters.");
        return $text;
    }

    private static function date($text): string
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $text);
        if (!$d || $d->format('Y-m-d') !== $text) throw new InvalidArgumentException('Enter the date.');
        return $text;
    }

    /** Saves a draft, new when $id is 0, and returns its id. Rows left empty are dropped. */
    public function save(int $id, array $in, string $by): int
    {
        $name = self::short($in['name'] ?? '', 200, 'Project name');
        if ($name === '') throw new InvalidArgumentException('Enter a project name.');
        $start = self::date($in['starts_on'] ?? '');
        $end = self::date($in['ends_on'] ?? '');
        if ($end < $start) throw new InvalidArgumentException('The end date is before the start date.');
        $rate = trim((string) ($in['inr_per_usd'] ?? ''));
        if ($rate !== '' && (!preg_match('/^\d{1,6}(\.\d{1,4})?$/', $rate) || (float) $rate <= 0)) throw new InvalidArgumentException('Enter the exchange rate as rupees for one US dollar.');
        $ca = trim((string) ($in['ca_fee'] ?? ''));
        $ca = $ca === '' ? 0 : self::amount($ca, 'CA fee');

        $categories = $this->categories();
        $items = [];
        foreach ((array) ($in['items'] ?? []) as $row) {
            // An extra line has a typed name in place of a type from the list.
            $custom = isset($row['name']) ? self::short($row['name'], 100, 'Budget line name') : null;
            $details = self::short($row['details'] ?? '', 500, 'Details');
            $units = trim((string) ($row['units'] ?? ''));
            $price = trim((string) ($row['unit_price'] ?? ''));
            $category = (int) ($row['category_id'] ?? 0);
            if ((string) $custom === '' && $details === '' && $units === '' && $price === '') continue;   // every type has a line, used or not
            if ($custom === '') throw new InvalidArgumentException('Enter a name for each extra budget line.');
            if ($custom !== null && mb_strtolower($custom) === mb_strtolower(self::CA)) throw new InvalidArgumentException('Enter the CA fee in its own box.');
            if ($custom === null && !isset($categories[$category])) throw new InvalidArgumentException('Choose an expense type from the list.');
            $label = $custom ?? $categories[$category];
            if (!preg_match('/^\d{1,7}(\.\d{1,2})?$/', $units) || (float) $units <= 0) throw new InvalidArgumentException($label . ': enter the number of units.');
            $items[] = [$custom ?? $category, $details, $units, self::amount($price, $label . ', unit price')];
        }

        $targets = [];
        foreach (array_keys(ProjectMetricsModel::PEOPLE + ProjectMetricsModel::WIKIS) as $key) {
            $value = trim((string) ($in['targets'][$key] ?? ''));
            if ($value === '') continue;
            if (!ctype_digit($value) || strlen($value) > 8) throw new InvalidArgumentException('Wiki and people targets must be whole numbers.');
            $targets[] = [$key, '', $value];
        }
        foreach ((array) ($in['open'] ?? []) as $row) {
            $label = self::short($row['label'] ?? '', 150, 'Field name');
            $value = self::short($row['target'] ?? '', 1000, 'Target');
            if ($label === '' && $value === '') continue;
            if ($label === '' || $value === '') throw new InvalidArgumentException('Each open field needs a name and a target.');
            $targets[] = ['', $label, $value];
        }

        return $this->atomically(function () use ($id, $name, $start, $end, $rate, $ca, $items, $targets, $by) {
            $values = [$name, $start, $end, $rate === '' ? null : $rate, $ca];
            if ($id) {
                $this->lock($id, 'Draft');
                $this->q('UPDATE project_applications SET name = ?, starts_on = ?, ends_on = ?, inr_per_usd = ?, ca_fee_paise = ? WHERE id = ?', [...$values, $id]);
                $this->q('DELETE FROM project_application_items WHERE application_id = ?', [$id]);
                $this->q('DELETE FROM project_application_targets WHERE application_id = ?', [$id]);
            } else {
                $this->q('INSERT INTO project_applications (name, starts_on, ends_on, inr_per_usd, ca_fee_paise, created_by) VALUES (?,?,?,?,?,?)', [...$values, $by]);
                $id = (int) $this->db->lastInsertId();
            }
            foreach ($items as $item) {
                if (is_string($item[0])) $item[0] = $this->categoryNamed($item[0]);
                $this->q('INSERT INTO project_application_items (application_id, category_id, details, units, unit_paise) VALUES (?,?,?,?,?)', [$id, ...$item]);
            }
            foreach ($targets as $target) $this->q('INSERT INTO project_application_targets (application_id, metric, label, target) VALUES (?,?,?,?)', [$id, ...$target]);
            $this->log('saved', $id, $name, $by);
            return $id;
        });
    }

    /** The category of this name, added if there is none. An added one is not given to other projects by default. */
    private function categoryNamed(string $name): int
    {
        $found = $this->q('SELECT id FROM finance_categories WHERE name = ?', [$name])->fetchColumn();
        if ($found) return (int) $found;
        $this->q('INSERT INTO finance_categories (name, standard) VALUES (?, 0)', [$name]);
        return (int) $this->db->lastInsertId();
    }

    /** Holds the row until the transaction ends, so two people cannot move it at once. */
    private function lock(int $id, string $status): array
    {
        $a = $this->rows('SELECT * FROM project_applications WHERE id = ? FOR UPDATE', [$id])[0] ?? null;
        if (!$a || $a['status'] !== $status) throw new InvalidArgumentException('This application is no longer ' . strtolower($status) . '. Reload the page.');
        return $a;
    }

    public function submit(int $id, string $by): void
    {
        $this->atomically(function () use ($id, $by) {
            $a = $this->lock($id, 'Draft');
            if (!$this->items($id)) throw new InvalidArgumentException('Add at least one budget row before submitting.');
            if ($a['inr_per_usd'] === null) throw new InvalidArgumentException('Enter the exchange rate before submitting.');
            $this->q("UPDATE project_applications SET status = 'Submitted', submitted_at = UTC_TIMESTAMP() WHERE id = ?", [$id]);
            $this->log('submitted', $id, $a['name'], $by);
        });
    }

    /** Back to draft, when WMF asks for changes. */
    public function reopen(int $id, string $by): void
    {
        $this->atomically(function () use ($id, $by) {
            $a = $this->lock($id, 'Submitted');
            $this->q("UPDATE project_applications SET status = 'Draft', submitted_at = NULL WHERE id = ?", [$id]);
            $this->log('reopened', $id, $a['name'], $by);
        });
    }

    public function decline(int $id, string $by): void
    {
        $this->atomically(function () use ($id, $by) {
            $a = $this->lock($id, 'Submitted');
            if ($a['project_id']) throw new InvalidArgumentException('This application has a project report, so it was funded.');
            $this->q("UPDATE project_applications SET status = 'Not funded', decided_by = ?, decided_at = UTC_TIMESTAMP() WHERE id = ?", [$by, $id]);
            $this->log('not_funded', $id, $a['name'], $by);
        });
    }

    /**
     * Records WMF's approval and creates the ledger project. $in: approved_on, approved[item id] and ca_fee_approved
     * (empty means as asked), wmf_ref, iiith_ref, drive_url. Returns the project id. An application made for an existing project
     * only records the amounts: that project's ledger stays as it is.
     */
    public function approve(int $id, array $in, string $by): int
    {
        return $this->atomically(function () use ($id, $in, $by) {
            $a = $this->lock($id, 'Submitted');
            $approvedOn = self::approvalDate($in['approved_on'] ?? '');
            $given = fn($text, int $asked, string $label) => trim((string) $text) === '' ? $asked : self::amount($text, $label);
            $lines = [];   // "category/component" => [category, component, asked, approved]
            $add = function (int $category, string $component, int $asked, int $approved) use (&$lines): void {
                $line = $lines["$category/$component"] ?? [$category, $component, 0, 0];
                $lines["$category/$component"] = [$category, $component, $line[2] + $asked, $line[3] + $approved];
            };
            foreach ($this->items($id) as $item) {
                $approved = $given($in['approved'][$item['id']] ?? '', self::total($item), 'Approved amount');
                $this->q('UPDATE project_application_items SET approved_paise = ? WHERE id = ?', [$approved, $item['id']]);
                $add((int) $item['category_id'], $item['category'] === self::STAFF ? 'staff' : 'project', self::total($item), $approved);
            }
            $ca = $given($in['ca_fee_approved'] ?? '', (int) $a['ca_fee_paise'], 'Approved CA fee');
            if ($a['ca_fee_paise'] || $ca) {
                $caId = (int) $this->q('SELECT id FROM finance_categories WHERE name = ?', [self::CA])->fetchColumn();
                if (!$caId) throw new InvalidArgumentException('Add the “' . self::CA . '” category to the ledger first.');
                $add($caId, 'project', (int) $a['ca_fee_paise'], $ca);
            }

            $project = (int) $a['project_id'];
            if (!$project) {
                $project = (new FinanceLedger($this->db))->createProject(['name' => $a['name'], 'starts_on' => $a['starts_on'], 'ends_on' => $a['ends_on'],
                    'wmf_ref' => $in['wmf_ref'] ?? '', 'iiith_ref' => $in['iiith_ref'] ?? '', 'drive_url' => $in['drive_url'] ?? ''], $by);
                    foreach ($lines as [$category, $component, $asked, $approved]) {
                    $this->q('INSERT IGNORE INTO finance_project_categories (project_id, category_id, active, requestable)
                              SELECT ?, id, 1, requestable FROM finance_categories WHERE id = ?', [$project, $category]);
                    $this->q('INSERT INTO finance_budget_lines (project_id, category_id, component, requested_paise, approved_paise) VALUES (?,?,?,?,?)',
                        [$project, $category, $component, $asked, $approved]);
                }
            }
            foreach ($this->targets($id) as $t) {
                // Targets already on the report are kept; closed metrics are not touched.
                if ($t['metric'] === '' || ProjectClosureModel::current($this->db, $project, 'procedural')) continue;
                $this->q('INSERT IGNORE INTO project_metric_targets (project_id, metric, target) VALUES (?,?,?)', [$project, $t['metric'], (int) $t['target']]);
            }
            $this->q("UPDATE project_applications SET status = 'Approved', project_id = ?, ca_fee_approved_paise = ?, approved_on = ?, decided_by = ?, decided_at = UTC_TIMESTAMP() WHERE id = ?",
                [$project, $ca, $approvedOn, $by, $id]);
            $this->log('approved', $id, $a['name'] . ', project #' . $project, $by);
            return $project;
        });
    }

    private static function approvalDate($text): string
    {
        $on = self::date($text);
        if ($on > (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d')) throw new InvalidArgumentException('The approval date cannot be in the future.');
        return $on;
    }

    /** For an approval recorded without its date, or with the wrong one. */
    public function setApprovalDate(int $id, $on, string $by): void
    {
        $on = self::approvalDate($on);
        $this->atomically(function () use ($id, $on, $by) {
            $this->lock($id, 'Approved');
            $this->q('UPDATE project_applications SET approved_on = ? WHERE id = ?', [$on, $id]);
            $this->log('approval_date', $id, $on, $by);
        });
    }

    /** The open fields of a project's application, with what has been reported against each. */
    public function openTargets(int $project): array
    {
        return $this->rows("SELECT t.* FROM project_application_targets t JOIN project_applications a ON a.id = t.application_id
                            WHERE a.project_id = ? AND a.status = 'Approved' AND t.metric = '' ORDER BY t.id", [$project]);
    }

    /** $results: target id => text. Ids of other projects are ignored. */
    public function saveResults(int $project, array $results): void
    {
        ProjectClosureModel::guard($this->db, $project, 'procedural');
        foreach ($this->openTargets($project) as $t) {
            if (!isset($results[$t['id']])) continue;
            $this->q('UPDATE project_application_targets SET result = ? WHERE id = ?', [self::short($results[$t['id']], 1000, $t['label']), $t['id']]);
        }
    }
}
