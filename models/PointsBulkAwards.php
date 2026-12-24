<?php
/**
 * DCW Engage - awarding one activity to many members at once.
 * Part of PointsModel, moved out unchanged (#391). It uses PointsModel's $pdo, constants and private helpers.
 */
trait PointsBulkAwards
{
    // ---- Bulk awards -----------------------------------------------------------------------------
    //
    // Flow: the reviewer picks several members and ONE activity, bulkPlan() sorts them into buckets without
    // saving anything, the page shows that preview, and bulkAward() saves the "ready" bucket on confirm.
    // Each person is saved on their own (a failure for one does not stop the rest). Every award in a batch
    // carries source_ref = 'bulk-' + the batch token, and the unique key (member, activity, source_ref) means
    // a double click or a replayed form cannot award anyone twice.
    // The second-approval rule applies per person: an owner's awards are approved at once, a non-owner's
    // awards of SECOND_APPROVAL_AT points or more wait for a different reviewer.

    /**
     * Split typed text into entries, one per line: "Name or Member ID or username", optionally followed by
     * an evidence link for that person ("Asha Rao https://en.wikipedia.org/wiki/Special:Diff/123").
     * @return list<array{typed:string, evidence:string}>
     */
    public static function parseBulkLines(string $text): array
    {
        $out = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') continue;
            $evidence = '';
            if (preg_match('/^(.*?)[\s,;|]+(https?:\/\/\S+)$/u', $line, $m)) {
                $line = $m[1];
                $evidence = $m[2];
            }
            $typed = trim($line, " \t,;|");
            if ($typed !== '') $out[] = ['typed' => $typed, 'evidence' => $evidence];
        }
        return $out;
    }

    /**
     * What a bulk award would do, without doing it.
     * $ownIds are the actor's own Member IDs: a non-owner's are left out, an owner's are awarded and flagged 'self'.
     * @return array{error?:string, type?:array, points?:int, ready:list<array{member_id:string,name:string,evidence:string,self:bool}>,
     *               ambiguous:list<array{typed:string,error:string}>, notfound:list<string>, struck:list<string>,
     *               already:list<string>, own:list<string>, invalid:list<array{name:string,error:string}>, dupes:int,
     *               needs_second:bool}
     */
    public function bulkPlan(array $entries, int $typeId, string $sharedEvidence, array $ownIds, bool $isOwner): array
    {
        $plan = ['ready' => [], 'ambiguous' => [], 'notfound' => [], 'struck' => [], 'already' => [], 'own' => [], 'invalid' => [], 'dupes' => 0, 'needs_second' => false];
        $type = $this->activityType($typeId);
        if (!$type || !(int) $type['is_active']) return ['error' => 'Choose an activity first.'] + $plan;
        if (!$entries) return ['error' => 'Add at least one member.'] + $plan;
        if (count($entries) > self::BULK_MAX) return ['error' => 'Up to ' . self::BULK_MAX . ' people at a time, please. You added ' . count($entries) . '.'] + $plan;

        $sharedEvidence = trim($sharedEvidence);
        $own = array_fill_keys(array_map(fn($m) => strtoupper(trim((string) $m)), $ownIds), true);
        $struck = $this->struckMembers();
        $seen = [];
        $points = (int) $type['points'];

        foreach ($entries as $e) {
            $hit = $this->findMember((string) $e['typed']);
            if (!isset($hit['member_id'])) {
                if (strpos((string) $hit['error'], 'No member found') === 0) $plan['notfound'][] = (string) $e['typed'];
                else $plan['ambiguous'][] = ['typed' => (string) $e['typed'], 'error' => (string) $hit['error']];
                continue;
            }
            $mid = (string) $hit['member_id'];
            $label = $hit['name'] . ' (' . $mid . ')';
            if (isset($seen[$mid])) { $plan['dupes']++; continue; }
            $seen[$mid] = true;

            $isSelf = isset($own[$mid]);
            if ($isSelf && !$isOwner) { $plan['own'][] = $label; continue; }
            if (isset($struck[$mid])) { $plan['struck'][] = $label; continue; }
            $evidence = trim((string) ($e['evidence'] ?? '')) !== '' ? trim((string) $e['evidence']) : $sharedEvidence;
            if ($err = $this->checkEvidence($type, $evidence)) { $plan['invalid'][] = ['name' => $label, 'error' => $err]; continue; }
            if ($this->hasOneTime($type, $mid)) { $plan['already'][] = $label; continue; }
            $plan['ready'][] = ['member_id' => $mid, 'name' => (string) $hit['name'], 'evidence' => $evidence, 'self' => $isSelf];
        }
        $plan['type'] = ['id' => (int) $type['id'], 'name' => (string) $type['name']];
        $plan['points'] = $points;
        $plan['needs_second'] = $points >= self::SECOND_APPROVAL_AT && !$isOwner;
        return $plan;
    }

    /**
     * Save the "ready" people of a plan. Everything is re-checked here (strikes, one-time awards, evidence),
     * because time may have passed since the preview.
     * @param list<array{member_id:string,name:string,evidence:string,self:bool}> $ready
     * @return array{ok:bool, error?:string, awarded:int, pending:int, skipped:int, each:int}
     */
    public function bulkAward(array $ready, int $typeId, string $note, string $actorEmail, bool $actorIsOwner, string $token): array
    {
        $type = $this->activityType($typeId);
        $res = ['ok' => false, 'awarded' => 0, 'pending' => 0, 'skipped' => 0, 'each' => 0];
        if (!$type || !(int) $type['is_active']) return ['error' => 'That activity is not available.'] + $res;
        if (!$ready) return ['error' => 'There is nobody to award.'] + $res;

        $points = (int) $type['points'];
        $needsSecond = $points >= self::SECOND_APPROVAL_AT && !$actorIsOwner;
        $ref = 'bulk-' . substr(preg_replace('/[^a-z0-9]/i', '', $token), 0, 24);
        $struck = $this->struckMembers();
        $note = mb_substr(trim($note), 0, 500);
        $ids = [];
        $selfCount = 0;

        foreach (array_slice($ready, 0, self::BULK_MAX) as $r) {
            $mid = (string) $r['member_id'];
            $evidence = (string) ($r['evidence'] ?? '');
            if (isset($struck[$mid]) || $this->checkEvidence($type, $evidence) || $this->hasOneTime($type, $mid)) { $res['skipped']++; continue; }
            try {
                $made = $this->insertSourceAward($mid, $type, $points, 'standard', $ref, ' (bulk award)', $actorEmail, $actorIsOwner, $evidence, $note);
            } catch (Throwable $e) {
                $this->log('bulkAward failed for ' . $mid . ': ' . $e->getMessage());
                $made = false;
            }
            if (!$made) { $res['skipped']++; continue; }
            if ($needsSecond) $res['pending']++; else $res['awarded']++;
            $ids[] = $mid;
            if (!empty($r['self']) && $actorIsOwner) $selfCount++;
        }
        $res['ok'] = true;
        $res['each'] = $points;

        if ($ids) {
            $this->audit($actorEmail, 'goodies.bulk_award', count($ids) . ' member(s)',
                $type['name'] . ' (' . $points . ' pts each, ' . ($needsSecond ? 'awaiting second approval' : 'approved') . ($actorIsOwner ? ', owner award' : '') . '): ' . implode(' ', $ids));
            if ($selfCount) $this->audit($actorEmail, 'goodies.award_self', 'bulk award', $type['name'] . ' (' . $points . ' pts, included in a bulk award)');
        }
        return $res;
    }
}
