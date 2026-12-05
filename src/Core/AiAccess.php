<?php

namespace GenWavePlugin\Core;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Who may use AI writing on this site, and how much in a day.
 *
 * Every generation is charged to the Genwave account the administrator
 * connected, and the signed request names the site only, so the limits have to
 * be enforced here: the administrator picks the lowest role that may generate
 * (Editors and above by default) and a daily number of generations per user.
 * Administrators are never limited.
 */
class AiAccess
{
    /** Capabilities an administrator can choose from, widest last. */
    const LEVELS = ['manage_options', 'edit_others_posts', 'publish_posts', 'edit_posts'];

    const DEFAULT_CAPABILITY = 'edit_others_posts';
    const DEFAULT_DAILY_LIMIT = 50;
    const MAX_DAILY_LIMIT = 10000;

    /** The capability a user needs to generate text. */
    public static function capability(): string
    {
        $saved = (string) Config::get('ai_capability');
        return in_array($saved, self::LEVELS, true) ? $saved : self::DEFAULT_CAPABILITY;
    }

    /** Generations per user per day; 0 means no limit. */
    public static function dailyLimit(): int
    {
        $saved = Config::get('ai_daily_limit');
        if ($saved === '' || $saved === null || !is_numeric($saved)) {
            return self::DEFAULT_DAILY_LIMIT;
        }
        return max(0, min(self::MAX_DAILY_LIMIT, (int) $saved));
    }

    /** Save the administrator's choice. Returns false when a value is not allowed. */
    public static function save(string $capability, int $dailyLimit): bool
    {
        if (!in_array($capability, self::LEVELS, true) || $dailyLimit < 0 || $dailyLimit > self::MAX_DAILY_LIMIT) {
            return false;
        }
        Config::set('ai_capability', $capability);
        Config::set('ai_daily_limit', (string) $dailyLimit);
        return true;
    }

    /** Whether the current user may use AI writing at all. */
    public static function userCan(): bool
    {
        return current_user_can(self::capability());
    }

    /** Whether the current user is counted against the daily limit. */
    private static function isCounted(): bool
    {
        return !current_user_can('manage_options') && self::dailyLimit() > 0;
    }

    /** User meta keys of the counter. Per site: user meta is shared across a multisite network. */
    public static function metaKeys(): array
    {
        $base = 'genwave_ai_usage_' . get_current_blog_id();
        return ['day' => $base . '_day', 'count' => $base . '_count'];
    }

    /**
     * Take one of today's generations for the current user, before the paid call.
     *
     * The count goes up in one UPDATE that also checks the limit, so requests sent
     * at the same moment cannot all pass on the same reading. Give it back with
     * release() when the generation fails.
     *
     * @return bool False when today's limit is already used up (nothing is taken then).
     */
    public static function reserve(): bool
    {
        global $wpdb;

        if (!self::isCounted()) {
            return true;
        }
        $userId = get_current_user_id();
        if (!$userId) {
            return false;
        }
        $keys = self::metaKeys();
        $today = wp_date('Y-m-d');

        // A new day (or a first use) starts the count at zero.
        if (get_user_meta($userId, $keys['day'], true) !== $today) {
            update_user_meta($userId, $keys['day'], $today);
            update_user_meta($userId, $keys['count'], 0);
        } elseif (get_user_meta($userId, $keys['count'], true) === '') {
            update_user_meta($userId, $keys['count'], 0);
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one atomic check-and-add; the meta cache is cleared below
        $taken = $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->usermeta} SET meta_value = meta_value + 1 WHERE user_id = %d AND meta_key = %s AND CAST(meta_value AS UNSIGNED) < %d",
            $userId,
            $keys['count'],
            self::dailyLimit()
        ));
        wp_cache_delete($userId, 'user_meta');

        return (int) $taken > 0;
    }

    /** Give back a generation taken with reserve() when nothing was generated. */
    public static function release(): void
    {
        global $wpdb;

        if (!self::isCounted()) {
            return;
        }
        $userId = get_current_user_id();
        if (!$userId) {
            return;
        }
        $keys = self::metaKeys();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic decrement; the meta cache is cleared below
        $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->usermeta} SET meta_value = meta_value - 1 WHERE user_id = %d AND meta_key = %s AND CAST(meta_value AS UNSIGNED) > 0",
            $userId,
            $keys['count']
        ));
        wp_cache_delete($userId, 'user_meta');
    }

    /** What the settings card needs. */
    public static function forScript(): array
    {
        return [
            'capability' => self::capability(),
            'dailyLimit' => self::dailyLimit(),
        ];
    }
}
