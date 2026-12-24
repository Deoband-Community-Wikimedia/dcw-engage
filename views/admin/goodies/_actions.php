<?php /* Every POST action. Part of views/admin/goodies.php, moved out unchanged. */
// ---- Actions -------------------------------------------------------------------------------------
$noRedirect = false;      // the two previews (bulk award, bulk points) render in place instead of redirecting
$bulk = null;             // bulk award preview: plan, the text, the activity, the note, the shared evidence, the batch token
$pointsPreview = null;    // bulk points preview: previewPointChanges() output plus what the reviewer typed
$pointsTyped = [];        // [activity id => ['points' => .., 'below' => ..]] as typed, to refill the table

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!CSRF::validate($_POST['csrf_token'] ?? '')) {
        engage_error('This page expired. Go back, reload it and try again.', 403);
    }
    $do   = (string) ($_POST['do'] ?? '');
    $back = $tab;
    try {
        if ($do === 'award' || $do === 'reverse') {
            $back = 'award';
            [$found, $notFound] = goodies_lookup($model, (string) ($_POST['member_id'] ?? ''));
            $mid   = $found ? (string) $found[0]['member_id'] : '';
            if (!$found) {
                goodies_flash('error', $notFound);
            } elseif ($do === 'award') {
                $self = goodies_is_own($found);
                if ($self && !$isOwner) {
                    goodies_flash('error', 'You cannot award points to yourself. Ask another reviewer or an owner.');
                } elseif ((new MemberStrikeModel())->isStruck($mid)) {
                    goodies_flash('error', 'That member is struck off, so points cannot be awarded.');
                } else {
                    // An owner's awards (to anyone) skip the second-approval rule. Owner awards to their own
                    // Member ID are logged as goodies.award_self.
                    $r = $model->createAward($mid, (int) ($_POST['activity_type_id'] ?? 0),
                        trim((string) ($_POST['evidence_url'] ?? '')), trim((string) ($_POST['note'] ?? '')), $actor, $isOwner, $self);
                    goodies_flash($r['ok'] ? 'ok' : 'error', $r['ok']
                        ? ($r['status'] === 'Approved' ? '🎉 ' . $r['points'] . ' points awarded to ' . goodies_who($found) . '.' : 'Saved for ' . goodies_who($found) . '. This award is ' . $r['points'] . ' points, so a different reviewer must approve it before it counts.')
                        : $r['error']);
                }
            } else {
                if (goodies_is_own($found) && !$isOwner) {
                    goodies_flash('error', 'You cannot change your own points. Ask another reviewer or an owner.');
                } else {
                    $r = $model->reverse($mid, (int) ($_POST['points'] ?? 0), (string) ($_POST['reason'] ?? ''), $actor);
                    goodies_flash($r['ok'] ? 'ok' : 'error', $r['ok'] ? 'Points taken back from ' . goodies_who($found) . '.' : $r['error']);
                }
            }
        } elseif ($do === 'bulk_preview' || $do === 'bulk_confirm') {
            $back = 'award';
            $tab = 'award';
            $typeId = (int) ($_POST['activity_type_id'] ?? 0);
            $note   = trim((string) ($_POST['note'] ?? ''));
            $shared = trim((string) ($_POST['shared_evidence'] ?? ''));

            if ($do === 'bulk_preview') {
                // The chips (one hidden input each) and the pasted list become one text, one entry per line.
                $parts = [];
                foreach ((array) ($_POST['chips'] ?? []) as $c) {
                    if (!is_scalar($c)) continue;
                    $c = trim((string) preg_replace('/\s+/u', ' ', (string) $c));
                    if ($c !== '') $parts[] = $c;
                }
                $text = trim(implode("\n", $parts) . "\n" . (string) ($_POST['paste'] ?? ''));
            } else {
                $text = trim((string) ($_POST['lines'] ?? ''));
            }
            // Planned again on every step, including confirm: the browser never tells us who is ready.
            $plan = $model->bulkPlan(PointsModel::parseBulkLines($text), $typeId, $shared, $ownIds, $isOwner);

            if ($do === 'bulk_preview') {
                $bulk = ['plan' => $plan, 'lines' => $text, 'type' => $typeId, 'note' => $note, 'evidence' => $shared, 'token' => bin2hex(random_bytes(12))];
                $noRedirect = true;
            } else {
                $token = (string) ($_POST['token'] ?? '');
                if (!preg_match('/^[a-f0-9]{16,48}$/', $token)) {
                    goodies_flash('error', 'That form has expired. Preview the award again.');
                } elseif (!empty($plan['error'])) {
                    goodies_flash('error', $plan['error']);
                } elseif (!$plan['ready']) {
                    goodies_flash('error', 'Nobody is ready to be awarded.');
                } else {
                    $r = $model->bulkAward($plan['ready'], $typeId, $note, $actor, $isOwner, $token);
                    if (!$r['ok']) {
                        goodies_flash('error', $r['error'] ?? 'Could not save the award.');
                    } elseif ($r['awarded'] + $r['pending'] === 0) {
                        goodies_flash('error', 'Nobody new was added. If you clicked twice, the first click already saved this batch.');
                    } else {
                        $ok = $pend = $skip = [];
                        try {
                            $got = goodies_batch_outcome($token);
                            foreach ($plan['ready'] as $rd) {
                                $m = strtoupper((string) $rd['member_id']);
                                if (!isset($got[$m])) $skip[] = (string) $rd['name'];
                                elseif ($got[$m] === 'Approved') $ok[] = (string) $rd['name'];
                                else $pend[] = (string) $rd['name'];
                            }
                        } catch (Throwable $e) { app_log_ignored('goodies.php:bulk_outcome', $e); }
                        goodies_bulk_result([
                            'activity' => (string) ($plan['type']['name'] ?? ''), 'each' => (int) $r['each'],
                            'awarded' => (int) $r['awarded'], 'pending' => (int) $r['pending'], 'skipped' => (int) $r['skipped'],
                            'ok' => $ok, 'pend' => $pend, 'skip' => $skip,
                        ]);
                        goodies_flash('ok', 'Saved.');
                    }
                }
            }
        } elseif ($do === 'approve' || $do === 'reject') {
            $back = 'award';
            $awardId = (int) ($_POST['award_id'] ?? 0);
            $award   = $model->award($awardId);
            $owner   = $award ? goodies_find_member((string) $award['member_id']) : [];
            if ($do === 'approve' && $owner && goodies_is_own($owner) && !$isOwner) {
                goodies_flash('error', 'You cannot approve points awarded to yourself.');
            } elseif ($do === 'approve') {
                // $isOwner lets an owner approve an award they created, or one made to their own Member ID.
                // The model still refuses a non-owner who created the award.
                $r = $model->approveAward($awardId, $actor, $isOwner);
                $ownerSelf = $isOwner && $award && (strcasecmp((string) $award['first_reviewer_email'], $actor) === 0 || ($owner && goodies_is_own($owner)));
                goodies_flash($r['ok'] ? 'ok' : 'error', $r['ok']
                    ? 'Approved. The points are now in the member’s balance.' . ($ownerSelf ? ' Logged as an owner approval of your own award.' : '')
                    : $r['error']);
            } else {
                goodies_flash($model->rejectAward($awardId, $actor) ? 'ok' : 'error', 'Award rejected.');
            }
        } elseif ($do === 'bulk_approve' || $do === 'bulk_reject') {
            $back = 'award';
            $ids = array_values(array_filter(array_map('intval', (array) ($_POST['award_ids'] ?? []))));
            if (!$ids) {
                goodies_flash('error', 'Tick at least one award first.');
            } elseif ($do === 'bulk_approve') {
                // $planOwn: a non-owner cannot approve points awarded to their own Member ID (an owner passes none).
                // $isOwner: an owner may also approve awards they created themselves.
                $r = $model->approveAwards($ids, $actor, $planOwn, $isOwner);
                $why = $isOwner ? 'already decided' : 'your own, one you created, or already decided';
                goodies_flash($r['approved'] > 0 ? 'ok' : 'error',
                    $r['approved'] . ' approved.' . ($r['skipped'] ? ' ' . $r['skipped'] . ' skipped (' . $why . ').' : ''));
            } else {
                $r = $model->rejectAwards($ids, $actor);
                goodies_flash($r['rejected'] > 0 ? 'ok' : 'error',
                    $r['rejected'] . ' rejected.' . ($r['skipped'] ? ' ' . $r['skipped'] . ' skipped (already decided).' : ''));
            }
        } elseif ($do === 'ch_award') {
            $back = 'award';
            $r = $model->awardForSession((int) ($_POST['session_id'] ?? 0), $actor, $planOwn, $isOwner);
            if (!$r['ok']) {
                goodies_flash('error', $r['error']);
            } else {
                $p = $r['plan'];
                $msg = $r['awarded'] === 0 ? 'Nothing new to award. All caught up.' : ($r['awarded'] === 1 ? '🎉 1 award made.' : '🎉 ' . $r['awarded'] . ' awards made.');
                if ($p['own'])        $msg .= ' Your own award is left for another reviewer.';
                if ($p['struck'])     $msg .= ' Skipped ' . count($p['struck']) . ' struck-off member(s).';
                if ($p['unresolved']) $msg .= ' ' . count($p['unresolved']) . ' attendee(s) could not be matched to a member.';
                goodies_flash('ok', $msg);
            }
        } elseif ($do === 'ch_host_add') {
            $back = 'award';
            [$found, $notFound] = goodies_lookup($model, (string) ($_POST['member_id'] ?? ''));
            if (!$found) {
                goodies_flash('error', $notFound);
            } else {
                $r = $model->addChHost((int) ($_POST['session_id'] ?? 0), (string) $found[0]['member_id'], $actor);
                goodies_flash($r['ok'] ? 'ok' : 'error', $r['ok'] ? goodies_who($found) . ' saved as host. Use Award now to award them.' : $r['error']);
            }
        } elseif ($do === 'ch_host_remove') {
            $back = 'award';
            $model->removeChHost((int) ($_POST['session_id'] ?? 0), (string) ($_POST['member_id'] ?? ''), $actor);
            goodies_flash('ok', 'Host removed. Points already awarded stay; take them back below if needed.');
        } elseif ($do === 'activity_save') {
            $back = 'activities';
            $r = $model->saveActivity(((int) ($_POST['id'] ?? 0)) ?: null, $_POST, $actor);
            if (!$r['ok']) {
                goodies_flash('error', $r['error']);
            } elseif ($r['revised'] > 0) {
                goodies_flash('ok', 'Saved. ' . $r['revised'] . ' award(s) revised to the new points'
                    . ($r['members'] ? ', changing ' . $r['members'] . ' member(s)\' balance by ' . sprintf('%+d', $r['change']) . ' points in total' : '') . '.');
            } else {
                goodies_flash('ok', 'Saved.');
            }
        } elseif ($do === 'points_preview' || $do === 'points_save') {
            $back = 'activities';
            $tab = 'activities';
            // [activity id => ['points' => int, 'below' => ?int]]. The model validates and ignores unchanged rows.
            $ch = [];
            foreach ((array) ($_POST['changes'] ?? []) as $cid => $c) {
                if (!is_array($c)) continue;
                $below = isset($c['below']) && is_scalar($c['below']) && trim((string) $c['below']) !== '' ? (int) $c['below'] : null;
                $ch[(int) $cid] = ['points' => (int) ($c['points'] ?? 0), 'below' => $below];
            }
            if ($do === 'points_preview') {
                $pointsTyped = $ch;
                $pointsPreview = $model->previewPointChanges($ch);
                $noRedirect = true;
            } elseif (empty($_POST['understood'])) {
                goodies_flash('error', 'Tick the box to confirm that past awards will be revised.');
            } else {
                $r = $model->savePointChanges($ch, $actor);
                goodies_flash($r['ok'] ? 'ok' : 'error', $r['ok']
                    ? 'Saved. ' . $r['activities'] . ' activit' . ($r['activities'] === 1 ? 'y' : 'ies') . ' updated, ' . $r['revised'] . ' award(s) revised across '
                      . $r['members'] . ' member(s), ' . sprintf('%+d', $r['change']) . ' points in total.'
                    : $r['error']);
            }
        } elseif ($do === 'activity_delete') {
            $back = 'activities';
            $r = $model->deleteActivity((int) ($_POST['id'] ?? 0), $actor);
            goodies_flash($r['ok'] ? 'ok' : 'error', $r['ok'] ? 'Activity deleted.' : $r['error']);
        } elseif ($do === 'save_goody') {
            $back = 'catalogue';
            // Stock: null = not tracked. Otherwise [size => qty], or [STOCK_ALL => qty] for a goody with no sizes.
            // The model keeps only the sizes that are in the "Sizes or options" field.
            $stock = null;
            if (!empty($_POST['track_stock'])) {
                $stock = [];
                $names = (array) ($_POST['stock_name'] ?? []);
                foreach ((array) ($_POST['stock_qty'] ?? []) as $i => $q) {
                    $k = is_scalar($names[$i] ?? null) ? trim((string) $names[$i]) : '';
                    $stock[$k === '' ? PointsModel::STOCK_ALL : $k] = max(0, (int) $q);
                }
            }
            $r = $model->saveGoody(((int) ($_POST['id'] ?? 0)) ?: null, (string) ($_POST['name'] ?? ''), (string) ($_POST['description'] ?? ''),
                (int) ($_POST['points_cost'] ?? 0), (string) ($_POST['variants'] ?? ''), !empty($_POST['is_active']), $actor, $stock,
                trim((string) ($_POST['max_per_order'] ?? '')) !== '' ? (int) $_POST['max_per_order'] : null);
            $kind = $r['ok'] ? 'ok' : 'error';
            $msg  = $r['ok'] ? 'Catalogue updated.' : $r['error'];

            // Pictures. The goody is already saved; a picture problem is reported without undoing that.
            if ($r['ok'] && !empty($_POST['img_form'])) {
                $gid = (int) $r['id'];
                $pr = GoodyImages::process($model->goodyImages($gid), $_POST, $_FILES['img_new'] ?? []);
                if (!$pr['ok']) {
                    $kind = 'error';
                    $msg  = 'The goody was saved, but its pictures were not: ' . $pr['error'];
                } else {
                    try {
                        $model->setGoodyImages($gid, $pr['images'], $actor);
                        GoodyImages::remove($pr['drop']);      // files are deleted only after the list is saved
                    } catch (Throwable $e) {
                        GoodyImages::remove($pr['add']);       // the new files are not in the list, so do not keep them
                        throw $e;
                    }
                }
            }
            goodies_flash($kind, $msg);
        } elseif (str_starts_with($do, 'claim_')) {
            // $ownIds, not $planOwn: nobody decides a claim from their own Member ID, owners included.
            $back = goodies_claims_post($do, $claimModel, $actor, $isOwner, $ownIds);
        } elseif ($do === 'order_status' || $do === 'order_resend' || $do === 'order_refund') {
            $back = 'redemptions';
            goodies_orders_post($do, $model, $actor);
        }
    } catch (Throwable $e) {
        app_log('Goodies admin action failed: ' . $e->getMessage());
        goodies_flash('error', 'Something went wrong. Please try again.');
        $noRedirect = false;
        $bulk = $pointsPreview = null;
    }
    if (!$noRedirect) {
        header('Location: /admin/goodies?tab=' . $back);
        exit;
    }
}
