<?php
use PHPUnit\Framework\TestCase;

/**
 * Tests for the form manager list filter and paging (ApplicationModel::formManagerWhere / formManagerPaging).
 * No framework needed:
 *
 * Both functions are pure, so no database is needed. Exits with status 1 if any check fails.
 * Meant to be ported to PHPUnit when that is added.
 */
/** @preserveGlobalState disabled */
final class FormManagerFilterTest extends TestCase
{
    public function testBehaviour(): void
    {
        global $failures, $checks, $passed, $failed;
        $failures = $checks = $passed = $failed = 0;
        require ENGAGE_TESTS_DIR . '/../models/ApplicationModel.php';

        $failures = 0;
        $checks = 0;

        // --- WHERE clause -----------------------------------------------------------------------------------------

        [$w, $a] = ApplicationModel::formManagerWhere(7, '', []);
        check('no filters: only the form id', $w === 'a.form_id = :f' && $a === ['f' => 7]);

        [$w, $a] = ApplicationModel::formManagerWhere(7, 'Accepted', []);
        check('status filter is bound', $w === 'a.form_id = :f AND a.status = :s' && $a === ['f' => 7, 's' => 'Accepted']);

        [$w, $a] = ApplicationModel::formManagerWhere(7, 'Draft', []);
        check('Draft (awaiting applicant) is a valid filter', isset($a['s']) && $a['s'] === 'Draft');

        [$w, $a] = ApplicationModel::formManagerWhere(7, "Accepted' OR 1=1 --", []);
        check('unknown status is ignored, never put in the SQL', $w === 'a.form_id = :f' && !isset($a['s']) && strpos($w, 'OR 1=1') === false);

        [$w, $a] = ApplicationModel::formManagerWhere(7, 'Discarded', []);
        check('a status the page does not offer is ignored', !isset($a['s']));

        [$w, $a] = ApplicationModel::formManagerWhere(7, 'New', ['club' => 'Wikipedia Club']);
        check('answer filter is a bound path and a bound value',
            strpos($w, 'JSON_UNQUOTE(JSON_EXTRACT(a.form_data, :p0)) = :v0 COLLATE utf8mb4_bin') !== false
            && $a['p0'] === '$."club"' && $a['v0'] === 'Wikipedia Club');

        [$w, $a] = ApplicationModel::formManagerWhere(7, '', ['club' => 'A', 'role' => 'B']);
        check('two answer filters are ANDed with their own placeholders',
            substr_count($w, 'JSON_EXTRACT') === 2 && $a['p1'] === '$."role"' && $a['v1'] === 'B');

        [$w, $a] = ApplicationModel::formManagerWhere(7, '', ['we"ird\\name' => 'x']);
        check('quote and backslash in a field name are escaped in the path', $a['p0'] === '$."we\\"ird\\\\name"');
        check('field name never appears in the SQL text', strpos($w, 'ird') === false);

        [$w, $a] = ApplicationModel::formManagerWhere(7, '', ['club' => '', 'role' => ['x']]);
        check('empty and non-string answers are skipped', $w === 'a.form_id = :f' && count($a) === 1);

        [$w, $a] = ApplicationModel::formManagerWhere(7, '', ["x') OR 1=1 --" => "y' OR '1'='1"]);
        check('injection attempts stay in bound arguments', strpos($w, 'OR 1=1') === false && strpos($w, "'1'='1") === false);

        // Placeholders in the SQL match the bound arguments exactly (PDO refuses a mismatch).
        [$w, $a] = ApplicationModel::formManagerWhere(3, 'Rejected', ['club' => 'A', 'role' => 'B']);
        preg_match_all('/:([a-z]\d*)/', $w, $m);
        $used = array_unique($m[1]);
        $bound = array_keys($a);
        sort($used); sort($bound);
        check('every placeholder is bound and nothing extra is bound', $used === $bound);

        // --- Paging -----------------------------------------------------------------------------------------------

        check('empty list is one page', ApplicationModel::formManagerPaging(0, 1) === [1, 1]);
        check('exactly one page of rows', ApplicationModel::formManagerPaging(50, 1, 50) === [1, 1]);
        check('one row over makes two pages', ApplicationModel::formManagerPaging(51, 1, 50) === [2, 1]);
        check('page past the end is clamped to the last page', ApplicationModel::formManagerPaging(120, 99, 50) === [3, 3]);
        check('page zero or negative is page 1', ApplicationModel::formManagerPaging(120, 0, 50) === [3, 1] && ApplicationModel::formManagerPaging(120, -4, 50) === [3, 1]);
        check('default page size is 50', ApplicationModel::FORM_MANAGER_PER_PAGE === 50);
    }
}
