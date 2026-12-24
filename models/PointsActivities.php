<?php
/**
 * DCW Engage - activities (what can earn points, and how many).
 * Part of PointsModel, moved out unchanged (#391). It uses PointsModel's $pdo, constants and private helpers.
 */
trait PointsActivities
{
    // ---- Activities (what can earn points, and how many) ---------------------------------------
    //
    // Managed on /admin/goodies?tab=activities, so nothing about points is hard-coded (#208).
    // Changing an activity's points REVISES every award already made for it: each award's points are set to
    // the new value, and each member's balance moves by the difference through a 'revaluation' ledger row
    // (the ledger stays append-only). Awards waiting for a second reviewer are revised too; rejected ones
    // are left alone. A Conversation Hour host award keeps its tier: one made under the minimum attendance
    // follows below_min_points. Bulk edits (savePointChanges) behave exactly the same, for many activities
    // in one transaction.

    /** Approved and waiting awards per activity: [activity_type_id => count]. */
    public function activityUsage(): array
    {
        $out = [];
        foreach ($this->pdo->query("SELECT activity_type_id, COUNT(*) AS n FROM point_awards WHERE status <> 'Rejected' GROUP BY activity_type_id")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int) $r['activity_type_id']] = (int) $r['n'];
        }
        return $out;
    }

    /**
     * Create ($id = null) or update an activity. $in holds the form fields: name, category, points,
     * needs_evidence, one_time, min_attendees, below_min_points, is_active, member_claimable and
     * cooldown_days (a member can claim it again only after this many days).
     * @return array{ok:bool, error?:string, revised?:int, members?:int, change?:int}
     */
    public function saveActivity(?int $id, array $in, string $actorEmail): array
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', (string) ($in['name'] ?? '')));
        $category = (string) ($in['category'] ?? '');
        $points = (int) ($in['points'] ?? 0);
        $minRaw = trim((string) ($in['min_attendees'] ?? ''));
        $belowRaw = trim((string) ($in['below_min_points'] ?? ''));
        $coolRaw = trim((string) ($in['cooldown_days'] ?? ''));
        $min = $minRaw === '' ? null : (int) $minRaw;
        $below = $belowRaw === '' ? null : (int) $belowRaw;
        $cool = $coolRaw === '' ? null : (int) $coolRaw;

        if ($name === '' || mb_strlen($name) > 160) return ['ok' => false, 'error' => 'Give the activity a name (up to 160 characters).'];
        if (!isset(self::CATEGORIES[$category])) return ['ok' => false, 'error' => 'Choose a category.'];
        if ($points < 1 || $points > 10000) return ['ok' => false, 'error' => 'Points must be between 1 and 10000.'];
        if (($min === null) !== ($below === null)) return ['ok' => false, 'error' => 'Set both the minimum attendance and the points below it, or neither.'];
        if ($min !== null && ($min < 1 || $min > 1000)) return ['ok' => false, 'error' => 'The minimum attendance must be between 1 and 1000.'];
        if ($below !== null && ($below < 0 || $below >= $points)) return ['ok' => false, 'error' => 'Points below the minimum must be less than the full points.'];
        if ($cool !== null && ($cool < 1 || $cool > 365)) return ['ok' => false, 'error' => 'The cooldown must be between 1 and 365 days.'];
        if ($cool !== null && !empty($in['one_time'])) return ['ok' => false, 'error' => 'An activity cannot be both once-only and repeatable with a cooldown. Clear one of them.'];

        $fields = [
            ':n' => $name, ':c' => $category, ':p' => $points,
            ':e' => !empty($in['needs_evidence']) ? 1 : 0, ':o' => !empty($in['one_time']) ? 1 : 0,
            ':min' => $min, ':below' => $below, ':act' => !empty($in['is_active']) ? 1 : 0,
            ':claim' => !empty($in['member_claimable']) ? 1 : 0,   // members may claim it (needs the member_claimable column)
            ':cool' => $cool,
        ];

        if (!$id) {
            $base = trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower($name)), '_') ?: 'activity';
            $base = substr($base, 0, 34);
            $code = $base;
            for ($i = 2; $this->activityTypeByCode($code); $i++) $code = $base . '_' . $i;
            try {
                $st = $this->pdo->prepare(
                    'INSERT INTO activity_types (code, name, category, points, needs_evidence, one_time, min_attendees, below_min_points, is_active, member_claimable, cooldown_days)
                     VALUES (:code, :n, :c, :p, :e, :o, :min, :below, :act, :claim, :cool)'
                );
                $st->execute($fields + [':code' => $code]);
            } catch (PDOException $e) {
                if (($e->errorInfo[1] ?? 0) === 1062) return ['ok' => false, 'error' => 'An activity with that name already exists.'];
                throw $e;
            }
            $this->audit($actorEmail, 'goodies.activity_add', $name, $points . ' pts');
            return ['ok' => true, 'revised' => 0, 'members' => 0, 'change' => 0];
        }

        $this->pdo->beginTransaction();
        try {
            $st = $this->pdo->prepare('SELECT * FROM activity_types WHERE id = :id FOR UPDATE');
            $st->execute([':id' => $id]);
            $old = $st->fetch(PDO::FETCH_ASSOC);
            if (!$old) {
                $this->pdo->rollBack();
                return ['ok' => false, 'error' => 'That activity no longer exists.'];
            }
            $st = $this->pdo->prepare(
                'UPDATE activity_types SET name = :n, category = :c, points = :p, needs_evidence = :e, one_time = :o,
                        min_attendees = :min, below_min_points = :below, is_active = :act, member_claimable = :claim,
                        cooldown_days = :cool WHERE id = :id'
            );
            $st->execute($fields + [':id' => $id]);

            $rev = ['revised' => 0, 'members' => 0, 'change' => 0];
            if ($points !== (int) $old['points'] || $below !== ($old['below_min_points'] === null ? null : (int) $old['below_min_points'])) {
                $rev = $this->revalue($id, $name, $points, $below, $actorEmail);
            }
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->log('saveActivity failed: ' . $e->getMessage());
            if ($e instanceof PDOException && ($e->errorInfo[1] ?? 0) === 1062) return ['ok' => false, 'error' => 'An activity with that name already exists.'];
            return ['ok' => false, 'error' => 'Could not save the activity. Nothing was changed.'];
        }
        $this->audit($actorEmail, 'goodies.activity_edit', $name,
            $old['points'] . ' -> ' . $points . ' pts' . ($rev['revised'] ? ', ' . $rev['revised'] . ' award(s) revised (' . sprintf('%+d', $rev['change']) . ' pts)' : ''));
        return ['ok' => true] + $rev;
    }

    /**
     * Bulk edit, step 1: what changing the points of several activities would do, without doing it.
     * $changes is [activity id => ['points' => int, 'below' => ?int]]; unchanged activities are ignored.
     * Past awards ARE revised on save (see above), so the preview counts them.
     * @return array{rows:list<array>, changes:array, errors:list<string>, awards:int, members:int, net:int, negative:int}
     *   rows      one per changed activity: id, name, old, new, revised (awards), members, net (points), crosses
     *   changes   the cleaned changes to pass to savePointChanges()
     *   negative  members whose balance would end up below zero because of a cut
     *   crosses   the activity now reaches SECOND_APPROVAL_AT: past awards are revised without a second reviewer
     */
    public function previewPointChanges(array $changes): array
    {
        $out = ['rows' => [], 'changes' => [], 'errors' => [], 'awards' => 0, 'members' => 0, 'net' => 0, 'negative' => 0];
        $memberNet = [];
        foreach ($changes as $id => $c) {
            $t = $this->activityType((int) $id);
            if (!$t) { $out['errors'][] = 'An activity no longer exists.'; continue; }
            $name = (string) $t['name'];
            $points = (int) ($c['points'] ?? 0);
            $oldPoints = (int) $t['points'];
            $oldBelow = $t['below_min_points'] === null ? null : (int) $t['below_min_points'];
            $below = $oldBelow === null ? null : (isset($c['below']) && $c['below'] !== '' ? (int) $c['below'] : null);

            if ($points < 1 || $points > 10000) { $out['errors'][] = $name . ': points must be between 1 and 10000.'; continue; }
            if ($oldBelow !== null && $below === null) { $out['errors'][] = $name . ': enter the points under the minimum too.'; continue; }
            if ($below !== null && ($below < 0 || $below >= $points)) { $out['errors'][] = $name . ': points under the minimum must be less than the full points.'; continue; }
            if ($points === $oldPoints && $below === $oldBelow) continue;

            $st = $this->pdo->prepare("SELECT member_id, points, tier, status FROM point_awards WHERE activity_type_id = :t AND status <> 'Rejected' AND (source_ref IS NULL OR source_ref NOT LIKE 'contest-%')");
            $st->execute([':t' => (int) $id]);
            $revised = 0; $net = 0; $mem = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $a) {
                $new = ($a['tier'] === 'below_min' && $below !== null) ? $below : $points;
                $diff = $new - (int) $a['points'];
                if ($diff === 0) continue;
                $revised++;
                if ($a['status'] === 'Approved') {
                    $net += $diff;
                    $m = strtoupper((string) $a['member_id']);
                    $mem[$m] = true;
                    $memberNet[$m] = ($memberNet[$m] ?? 0) + $diff;
                }
            }
            $out['rows'][] = [
                'id' => (int) $id, 'name' => $name, 'old' => $oldPoints, 'new' => $points,
                'revised' => $revised, 'members' => count($mem), 'net' => $net,
                'crosses' => $points >= self::SECOND_APPROVAL_AT && $oldPoints < self::SECOND_APPROVAL_AT && $revised > 0,
            ];
            $out['changes'][(int) $id] = ['points' => $points, 'below' => $below];
            $out['awards'] += $revised;
            $out['net'] += $net;
        }
        $out['members'] = count($memberNet);

        // Members a cut would push below zero (their points may already have been spent).
        $cutIds = array_keys(array_filter($memberNet, fn($n) => $n < 0));
        foreach (array_chunk($cutIds, 500) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $st = $this->pdo->prepare("SELECT member_id, COALESCE(SUM(points), 0) AS bal FROM points_ledger WHERE member_id IN ($in) GROUP BY member_id");
            $st->execute($chunk);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if ((int) $r['bal'] + $memberNet[strtoupper((string) $r['member_id'])] < 0) $out['negative']++;
            }
        }
        return $out;
    }

    /**
     * Bulk edit, step 2: save the new points of several activities in ONE transaction, revising past awards
     * exactly as saveActivity() does. All or nothing. Only points (and the host "under the minimum" points) change.
     * @return array{ok:bool, error?:string, activities?:int, revised?:int, members?:int, change?:int}
     */
    public function savePointChanges(array $changes, string $actorEmail): array
    {
        $pv = $this->previewPointChanges($changes);
        if ($pv['errors']) return ['ok' => false, 'error' => implode(' ', $pv['errors'])];
        if (!$pv['changes']) return ['ok' => false, 'error' => 'Nothing has changed.'];

        $revised = 0; $change = 0; $names = [];
        $this->pdo->beginTransaction();
        try {
            foreach ($pv['changes'] as $id => $c) {
                $st = $this->pdo->prepare('SELECT name FROM activity_types WHERE id = :id FOR UPDATE');
                $st->execute([':id' => $id]);
                $name = $st->fetchColumn();
                if ($name === false) throw new RuntimeException('Activity ' . $id . ' no longer exists.');
                $up = $this->pdo->prepare('UPDATE activity_types SET points = :p, below_min_points = :b WHERE id = :id');
                $up->execute([':p' => $c['points'], ':b' => $c['below'], ':id' => $id]);
                $rev = $this->revalue((int) $id, (string) $name, (int) $c['points'], $c['below'], $actorEmail);
                $revised += $rev['revised']; $change += $rev['change'];
                $names[] = $name;
            }
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->log('savePointChanges failed: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not save. Nothing was changed.'];
        }
        foreach ($pv['rows'] as $row) {
            $this->audit($actorEmail, 'goodies.activity_edit', $row['name'], $row['old'] . ' -> ' . $row['new'] . ' pts (bulk edit), ' . $row['revised'] . ' award(s) revised (' . sprintf('%+d', $row['net']) . ' pts)');
        }
        $this->audit($actorEmail, 'goodies.activity_bulk_edit', count($pv['changes']) . ' activities',
            $revised . ' award(s) revised, ' . $pv['members'] . ' member(s), ' . sprintf('%+d', $change) . ' pts in total');
        return ['ok' => true, 'activities' => count($pv['changes']), 'revised' => $revised, 'members' => $pv['members'], 'change' => $change];
    }

    /**
     * Inside saveActivity()'s transaction: set every non-rejected award of this activity to the new value,
     * and move approved awards' balances by the difference with one 'revaluation' ledger row each.
     */
    private function revalue(int $typeId, string $name, int $points, ?int $below, string $actorEmail): array
    {
        $st = $this->pdo->prepare("SELECT id, member_id, points, tier, status FROM point_awards
                                    WHERE activity_type_id = :t AND status <> 'Rejected' AND (source_ref IS NULL OR source_ref NOT LIKE 'contest-%') FOR UPDATE");
        $st->execute([':t' => $typeId]);
        $up = $this->pdo->prepare('UPDATE point_awards SET points = :p WHERE id = :id');
        $lg = $this->pdo->prepare("INSERT INTO points_ledger (member_id, points, entry_type, reason, actor_email)
                                   VALUES (:m, :p, 'revaluation', :r, :a)");
        $revised = 0; $change = 0; $members = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $a) {
            $new = ($a['tier'] === 'below_min' && $below !== null) ? $below : $points;
            $diff = $new - (int) $a['points'];
            if ($diff === 0) continue;
            $up->execute([':p' => $new, ':id' => $a['id']]);
            $revised++;
            if ($a['status'] === 'Approved') {
                $lg->execute([
                    ':m' => $a['member_id'], ':p' => $diff, ':a' => $actorEmail,
                    ':r' => mb_substr('Points revised: ' . $name . ' (' . $a['points'] . ' to ' . $new . ')', 0, 255),
                ]);
                $change += $diff;
                $members[$a['member_id']] = true;
            }
        }
        return ['revised' => $revised, 'members' => count($members), 'change' => $change];
    }

    /** Delete an activity that has never been awarded. Built-in ones, and used ones, can only be switched off. */
    public function deleteActivity(int $id, string $actorEmail): array
    {
        $t = $this->activityType($id);
        if (!$t) return ['ok' => false, 'error' => 'That activity no longer exists.'];
        if (in_array((string) $t['code'], self::BUILT_IN_CODES, true)) {
            return ['ok' => false, 'error' => '"' . $t['name'] . '" is used by the app itself, so it can only be switched off.'];
        }
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM point_awards WHERE activity_type_id = :t');
        $st->execute([':t' => $id]);
        if ((int) $st->fetchColumn() > 0) {
            return ['ok' => false, 'error' => '"' . $t['name'] . '" has been awarded before, so it stays on record. Switch it off instead.'];
        }
        $this->pdo->prepare('DELETE FROM activity_types WHERE id = :id')->execute([':id' => $id]);
        $this->audit($actorEmail, 'goodies.activity_delete', (string) $t['name'], (string) $t['points'] . ' pts');
        return ['ok' => true];
    }
}
