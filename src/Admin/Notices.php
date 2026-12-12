<?php

declare(strict_types=1);

namespace IndianOpinion\CommentDraftReplies\Admin;

use IndianOpinion\CommentDraftReplies\Generation\Runner;
use IndianOpinion\CommentDraftReplies\Hold;
use IndianOpinion\CommentDraftReplies\Schema;

/**
 * Admin notices for users who can manage options (cases 34, 66, 67, 68),
 * and the schema repair on the next admin load.
 *
 * The hold and generation-off notices can be dismissed per user. A
 * dismissal is stored in user meta under the notice's key, which names the
 * state (the hold's end time, the reason generation is off), so the notice
 * comes back when that state changes. The broken-table notice cannot be
 * dismissed.
 */
final class Notices
{
    public const DISMISS_ACTION = 'cdreplies_dismiss_notice';
    public const DISMISS_META = 'cdreplies_dismissed_notices';
    private const UNDISMISSIBLE = ['schema'];

    public function register(): void
    {
        add_action('admin_init', [self::class, 'maybeRepairSchema']);
        add_action('admin_notices', [$this, 'render']);
        add_action('admin_post_' . self::DISMISS_ACTION, [$this, 'handleDismiss']);
    }

    /** Install or repair on admin load when the version or a column is off. */
    public static function maybeRepairSchema(): void
    {
        $version = get_option(Schema::VERSION_OPTION);
        $check = get_transient('cdreplies_schema_checked') === false;
        if ($version !== Schema::VERSION || Schema::isMarkedBroken() || $check) {
            set_transient('cdreplies_schema_checked', 1, HOUR_IN_SECONDS);
            if ($version !== Schema::VERSION || Schema::isMarkedBroken() || Schema::missingColumns() !== []) {
                \IndianOpinion\CommentDraftReplies\Installer::installSite();
            }
        }
    }

    /**
     * Every notice that applies now, by key, before dismissals.
     *
     * @return array<string, string>
     */
    public static function current(): array
    {
        if (!current_user_can(SettingsPage::capability())) {
            return [];
        }
        $out = [];
        $hold = Hold::active();
        if ($hold !== null) {
            $out['hold-' . (int) $hold['until']] = sprintf(__('Comment reply drafts: generation is on hold until %s UTC after a provider account error (%s).', 'comment-draft-replies'), gmdate('Y-m-d H:i', $hold['until']), $hold['reason']);
        }
        $why = Runner::unavailableReason();
        if ($why !== null) {
            $map = [
                'no_library' => __('the llm-json-php library is not installed and no caller is set through cdreplies_model_caller', 'comment-draft-replies'),
                'no_key' => __('no provider key is set', 'comment-draft-replies'),
                'no_model' => __('no model is set', 'comment-draft-replies'),
            ];
            $out['off-' . sanitize_key($why)] = sprintf(__('Comment reply drafts: generation is off because %s. Drafts stay queued.', 'comment-draft-replies'), $map[$why] ?? $why);
        }
        if (Schema::isMarkedBroken()) {
            $out['schema'] = __('Comment reply drafts: the drafts table is missing or incomplete. It is repaired on the next admin page load; if this notice stays, check the database user can alter tables.', 'comment-draft-replies');
        }

        return $out;
    }

    /**
     * Notices to show the current user, by key: current() less the ones
     * this user dismissed.
     *
     * @return array<string, string>
     */
    public static function visible(): array
    {
        $dismissed = self::dismissed(get_current_user_id());

        return array_filter(
            self::current(),
            static fn (string $key): bool => in_array($key, self::UNDISMISSIBLE, true) || !in_array($key, $dismissed, true),
            ARRAY_FILTER_USE_KEY
        );
    }

    /** @return list<string> notice messages for the current user */
    public static function messages(): array
    {
        return array_values(self::visible());
    }

    /** @return list<string> */
    public static function dismissed(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }
        $stored = get_user_meta($userId, self::DISMISS_META, true);

        return is_array($stored) ? array_values(array_filter($stored, 'is_string')) : [];
    }

    /**
     * Record a dismissal for the current user. Only a key of a notice that
     * applies now and can be dismissed is stored; keys of states that have
     * passed are dropped at the same time, so the list stays short.
     */
    public static function dismiss(string $key): bool
    {
        $userId = get_current_user_id();
        $current = self::current();
        if ($userId <= 0 || !array_key_exists($key, $current) || in_array($key, self::UNDISMISSIBLE, true)) {
            return false;
        }
        $keep = array_values(array_intersect(self::dismissed($userId), array_keys($current)));
        if (!in_array($key, $keep, true)) {
            $keep[] = $key;
        }
        update_user_meta($userId, self::DISMISS_META, $keep);

        return true;
    }

    /**
     * The admin-post.php handler for the Dismiss link: nonce, capability,
     * then back to the page the link was on.
     */
    public function handleDismiss(): void
    {
        check_admin_referer(self::DISMISS_ACTION);
        if (!current_user_can(SettingsPage::capability())) {
            wp_die(esc_html__('Sorry, you cannot dismiss this notice.', 'comment-draft-replies'), 403);
        }
        $key = isset($_GET['notice']) && is_string($_GET['notice']) ? sanitize_key(wp_unslash($_GET['notice'])) : '';
        self::dismiss($key);
        $back = wp_get_referer();
        wp_safe_redirect(is_string($back) && $back !== '' ? $back : admin_url());
        exit;
    }

    public function render(): void
    {
        foreach (self::visible() as $key => $m) {
            echo '<div class="notice notice-warning"><p>' . esc_html($m);
            if (!in_array($key, self::UNDISMISSIBLE, true)) {
                $url = wp_nonce_url(add_query_arg(['action' => self::DISMISS_ACTION, 'notice' => $key], admin_url('admin-post.php')), self::DISMISS_ACTION);
                echo ' <a href="' . esc_url($url) . '">' . esc_html__('Dismiss', 'comment-draft-replies') . '</a>';
            }
            echo '</p></div>';
        }
    }
}
