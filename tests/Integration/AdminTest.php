<?php

declare(strict_types=1);

namespace IndianOpinion\CommentDraftReplies\Tests\Integration;

use IndianOpinion\CommentDraftReplies\Admin\Notices;
use IndianOpinion\CommentDraftReplies\Admin\SettingsPage;
use IndianOpinion\CommentDraftReplies\Admin\SiteHealth;
use IndianOpinion\CommentDraftReplies\Plugin;
use IndianOpinion\CommentDraftReplies\Settings;
use IndianOpinion\CommentDraftReplies\Tests\Support\TestCase;

/** Section 7 and section 11: settings screen and Site Health. */
final class AdminTest extends TestCase
{
    /**
     * Issue #10: core fires these actions with no arguments and then hands
     * each callback one empty string. A callback that declares a first
     * parameter which cannot take a string fatals before its body runs.
     */
    public function testCallbacksOnBareActionsAcceptTheEmptyStringCoreSends(): void
    {
        \WPStub::reset();
        \WPStub::$isAdmin = true;
        Plugin::reset();
        Plugin::instance()->boot();
        do_action('admin_menu', '');

        $bare = '/^(init|admin_init|admin_menu|admin_notices|load-.+|admin_post_.+|comments_page_.+|settings_page_.+|cdreplies_.+)$/';
        $checked = 0;
        foreach (\WPStub::$hooks as $tag => $byPriority) {
            if (preg_match($bare, (string) $tag) !== 1) {
                continue;
            }
            foreach ($byPriority as $list) {
                foreach ($list as [$cb, $accepted]) {
                    $fn = is_array($cb) ? new \ReflectionMethod($cb[0], $cb[1]) : new \ReflectionFunction(\Closure::fromCallable($cb));
                    $params = $fn->getParameters();
                    $checked++;
                    if ($accepted < 1 || $params === []) {
                        continue;
                    }
                    $type = $params[0]->getType();
                    $ok = $type === null || in_array((string) $type, ['mixed', 'string', '?string'], true)
                        || ($type instanceof \ReflectionUnionType && str_contains((string) $type, 'string'));
                    self::assertTrue($ok, sprintf('%s: %s::%s() declares %s $%s but core passes \'\'', $tag, is_array($cb) ? (is_object($cb[0]) ? get_class($cb[0]) : $cb[0]) : 'closure', $fn->getName(), (string) $type, $params[0]->getName()));
                }
            }
        }
        self::assertGreaterThanOrEqual(8, $checked);
    }

    public function testSettingsSaveRefusesBadValuesAndKeepsOldOnes(): void
    {
        wp_set_current_user(self::ADMIN);
        $page = new SettingsPage();
        $saved = $page->sanitize(['daily_cap' => 'lots', 'model' => 'good/model', 'skip_links' => '1']);
        self::assertSame(30, $saved['daily_cap']);
        self::assertSame('good/model', $saved['model']);
        self::assertCount(1, \WPStub::$settingsErrors);

        wp_set_current_user(self::READER);
        $kept = $page->sanitize(['daily_cap' => '5']);
        self::assertSame(30, $kept['daily_cap']);
    }

    public function testSettingsScreenNeverPrintsTheKey(): void
    {
        $this->settings(['api_key' => 'sk-very-secret-9876', 'voice' => '<script>x</script>Plain.']);
        wp_set_current_user(self::ADMIN);
        ob_start();
        (new SettingsPage())->render();
        $html = (string) ob_get_clean();
        self::assertStringNotContainsString('very-secret', $html);
        self::assertStringContainsString('********9876', $html);
        self::assertStringNotContainsString('<script>x', $html);
        self::assertStringContainsString('sent to the provider', $html);
    }

    public function testGenerationOffNoticeCanBeDismissedPerUser(): void
    {
        remove_all_filters('cdreplies_model_caller');
        $this->settings(['api_key' => '']);
        $second = 7;
        \WPStub::$users[$second] = new \WP_User(['ID' => $second, 'display_name' => 'Second Admin', 'user_email' => 'second@example.org', 'user_url' => '', 'caps' => ['administrator']]);
        $notices = new Notices();

        wp_set_current_user(self::ADMIN);
        ob_start();
        $notices->render();
        $html = (string) ob_get_clean();
        self::assertStringContainsString('no provider key is set', $html);
        self::assertStringContainsString('action=cdreplies_dismiss_notice', $html);
        self::assertStringContainsString('notice=off-no_key', $html);

        // The Dismiss link: a bad nonce changes nothing.
        $_GET['notice'] = 'off-no_key';
        \WPStub::$request = ['_wpnonce' => 'wrong'];
        try {
            $notices->handleDismiss();
            self::fail('expected wp_die');
        } catch (\WPDieException $e) {
            self::assertNotSame([], Notices::messages());
        }
        // A good nonce stores the dismissal and goes back.
        \WPStub::$request = ['_wpnonce' => wp_create_nonce(Notices::DISMISS_ACTION)];
        \WPStub::$referer = 'https://example.org/wp-admin/index.php';
        try {
            $notices->handleDismiss();
            self::fail('expected a redirect');
        } catch (\WPRedirectException $e) {
            self::assertSame('https://example.org/wp-admin/index.php', $e->getMessage());
        } finally {
            unset($_GET['notice']);
        }
        self::assertSame([], Notices::messages());
        ob_start();
        $notices->render();
        self::assertSame('', (string) ob_get_clean());

        // Another admin still sees it.
        wp_set_current_user($second);
        self::assertCount(1, Notices::messages());

        // A different reason is a new notice for the first admin.
        wp_set_current_user(self::ADMIN);
        $this->settings(['api_key' => 'test-key-123456', 'model' => '']);
        self::assertCount(1, Notices::messages());
        self::assertStringContainsString('no model is set', Notices::messages()[0]);
        self::assertSame(['off-no_key'], Notices::dismissed(self::ADMIN));
        // Dismissing it drops the key of the state that has passed.
        self::assertTrue(Notices::dismiss('off-no_model'));
        self::assertSame(['off-no_model'], Notices::dismissed(self::ADMIN));

        // Unknown keys, the broken-table notice and readers are refused.
        self::assertFalse(Notices::dismiss('off-something-else'));
        self::assertFalse(Notices::dismiss('schema'));
        wp_set_current_user(self::READER);
        self::assertFalse(Notices::dismiss('off-no_model'));
    }

    public function testSiteHealthReportsState(): void
    {
        $tests = (new SiteHealth())->tests([]);
        self::assertArrayHasKey('cdreplies', $tests['direct']);
        $r = (new SiteHealth())->result();
        self::assertSame('good', $r['status']);
        $this->settings(['kill' => true]);
        self::assertStringContainsString('Kill switch: on', (new SiteHealth())->result()['description']);
        remove_all_filters('cdreplies_model_caller');
        \IndianOpinion\CommentDraftReplies\Generation\Runner::$libraryOverride = false;
        self::assertSame('recommended', (new SiteHealth())->result()['status']);
        self::assertFalse(Settings::isDisabled(['kill' => false]));
    }
}
