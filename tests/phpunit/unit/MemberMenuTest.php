<?php
use PHPUnit\Framework\TestCase;

/** @preserveGlobalState disabled */
final class MemberMenuTest extends TestCase
{
    public function testBehaviour(): void
    {
        require ENGAGE_TESTS_DIR . '/../includes/engage_page.php';

        $items = engage_nav_items('member');
        $labels = array_column($items, 'label');
        check('About DCW is not in the member menu', !in_array('About DCW', array_column($items, 'heading'), true)
            && !in_array('Main website', $labels, true));
        check('guests still get it', in_array('Main website', array_column(engage_nav_items('guest'), 'label'), true));

        // What is hidden beside the side menu must be exactly what the side menu lists (/member/..., not sign out).
        foreach ($items as $i) {
            if (!isset($i['href'])) continue;
            $inSideMenu = preg_match('~^/member/(?!logout)~', $i['href']) === 1;
            check($i['label'], $inSideMenu === (($i['class'] ?? '') === 'in-rail'));
        }
    }
}
