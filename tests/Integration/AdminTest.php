<?php

declare(strict_types=1);

namespace IndianOpinion\CommentDraftReplies\Tests\Integration;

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

    /** Issue #38: the key is not part of the autoloaded settings option. */
    public function testApiKeyIsStoredOutsideTheAutoloadedSettings(): void
    {
        global $wpdb;
        wp_set_current_user(self::ADMIN);
        $page = new SettingsPage();
        $saved = $page->sanitize(['api_key' => 'sk-canary-key-4321', 'daily_cap' => '12']);
        update_option(Settings::OPTION, $saved);

        self::assertArrayNotHasKey('api_key', $saved);
        $all = wp_load_alloptions();
        self::assertArrayHasKey(Settings::OPTION, $all);
        self::assertArrayNotHasKey(Settings::KEY_OPTION, $all);
        foreach ($all as $value) {
            self::assertStringNotContainsString('sk-canary-key-4321', $value);
        }
        $autoload = $wpdb->get_var($wpdb->prepare("SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Settings::KEY_OPTION));
        self::assertSame('no', $autoload);
        self::assertSame('sk-canary-key-4321', Settings::providerKey(Settings::all()));
        self::assertSame('sk-canary-key-4321', Settings::providerKey(Settings::fresh()));
        self::assertSame(12, Settings::all()['daily_cap']);

        // An empty key field keeps the stored key; Clear removes it.
        update_option(Settings::OPTION, $page->sanitize(['api_key' => '', 'daily_cap' => '13']));
        self::assertSame('sk-canary-key-4321', Settings::providerKey(Settings::fresh()));
        update_option(Settings::OPTION, $page->sanitize(['api_key_clear' => '1']));
        self::assertSame('', Settings::providerKey(Settings::fresh()));
        self::assertNull(get_option(Settings::KEY_OPTION, null));

        // The CLI switches keep the key out of the settings option too.
        Settings::save(array_merge(Settings::all(), ['api_key' => 'sk-canary-key-8765']));
        $s = Settings::all();
        $s['kill'] = true;
        Settings::save($s);
        self::assertArrayNotHasKey('api_key', (array) get_option(Settings::OPTION));
        self::assertSame('sk-canary-key-8765', Settings::providerKey(Settings::fresh()));
    }

    /** Issue #38: a key that 0.1.0 kept inside the settings array is moved out. */
    public function testAKeyStoredInsideTheSettingsIsMovedOut(): void
    {
        global $wpdb;
        Settings::storeKey('');
        update_option(Settings::OPTION, array_merge(Settings::defaults(), ['api_key' => 'sk-legacy-key-1111', 'daily_cap' => 7]), true);
        self::assertSame('sk-legacy-key-1111', Settings::providerKey(Settings::fresh()));

        do_action('init');

        $stored = (array) get_option(Settings::OPTION);
        self::assertArrayNotHasKey('api_key', $stored);
        self::assertSame(7, $stored['daily_cap']);
        self::assertSame('sk-legacy-key-1111', get_option(Settings::KEY_OPTION));
        $autoload = $wpdb->get_var($wpdb->prepare("SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Settings::KEY_OPTION));
        self::assertSame('no', $autoload);
        self::assertSame('sk-legacy-key-1111', Settings::providerKey(Settings::all()));

        // A second run changes nothing.
        Settings::migrateKey();
        self::assertSame('sk-legacy-key-1111', get_option(Settings::KEY_OPTION));
        self::assertSame($stored, get_option(Settings::OPTION));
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
