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

    public function testEverySettingsFieldHasAnAccessibleName(): void
    {
        wp_set_current_user(self::ADMIN);
        ob_start();
        (new SettingsPage())->render();
        $html = (string) ob_get_clean();
        $doc = new \DOMDocument();
        $doc->loadHTML('<!doctype html><html><body>' . $html . '</body></html>', LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($doc);
        $labelled = [];
        foreach ($xpath->query('//label[@for]') ?: [] as $label) {
            self::assertInstanceOf(\DOMElement::class, $label);
            $labelled[$label->getAttribute('for')] = trim($label->textContent);
        }
        $fields = 0;
        $ids = [];
        foreach ($xpath->query('//form//input[not(@type="hidden") and not(@type="submit")] | //form//select | //form//textarea') ?: [] as $field) {
            self::assertInstanceOf(\DOMElement::class, $field);
            $fields++;
            $name = $field->getAttribute('name');
            $id = $field->getAttribute('id');
            if ($id !== '') {
                self::assertArrayNotHasKey($id, $ids, 'duplicate id ' . $id);
                $ids[$id] = true;
            }
            $wrapped = $xpath->query('ancestor::label', $field);
            $ok = ($id !== '' && ($labelled[$id] ?? '') !== '')
                || trim($field->getAttribute('aria-label')) !== ''
                || ($wrapped !== false && $wrapped->length > 0);
            self::assertTrue($ok, 'no accessible name for ' . $name);
        }
        self::assertGreaterThanOrEqual(25, $fields);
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
