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
 * (by default everyone who can edit posts or products, as before this setting
 * existed) and a daily number of generations per user. The limit is per user,
 * not per site: a site that hands out writing roles freely should narrow the role.
 * Administrators are never limited.
 */
class AiAccess
{
    /** Capabilities an administrator can choose from, widest last. */
    const LEVELS = ['manage_options', 'edit_others_posts', 'publish_posts', 'edit_posts'];

    const DEFAULT_CAPABILITY = 'edit_posts';
    const DEFAULT_DAILY_LIMIT = 50;
    const MAX_DAILY_LIMIT = 10000;

    /**
     * The counter is one number per user: the day (YYYYMMDD) times this, plus
     * the count for that day. It must stay above MAX_DAILY_LIMIT.
     */
    const DAY_FACTOR = 100000;

    /** reserve() answers. */
    const TAKEN = 'taken';
    const LIMIT_REACHED = 'limit';
    const UNAVAILABLE = 'unavailable';

    /** @var int The day (YYYYMMDD) the last reserve() counted against, so release() gives back that day only. */
    private static $reservedDay = 0;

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
    /**
     * Whether the current user may use AI writing on items of this post type.
     *
     * The widest level means "whoever can edit this kind of item", as before
     * this setting existed, so it asks for the post type's own edit capability:
     * a store role that edits products but not posts keeps the box on products.
     * The caller still checks edit_post on the item itself.
     */
    public static function userCan(string $postType = 'post'): bool
    {
        $capability = self::capability();
        if ($capability !== 'edit_posts') {
            return current_user_can($capability);
        }
        $type = get_post_type_object($postType);
        return current_user_can($type ? $type->cap->edit_posts : 'edit_posts');
    }

    /** Whether the current user is counted against the daily limit. */
    private static function isCounted(): bool
    {
        return !current_user_can('manage_options') && self::dailyLimit() > 0;
    }

    /**
     * The user meta key of the counter. Per site, because user meta is shared
     * across a multisite network. uninstall.php removes the same key (it runs
     * without this class).
     */
    public static function metaKey(): string
    {
        return 'genwave_ai_usage_' . get_current_blog_id();
    }

    /**
     * Take one of today's generations for the current user, before the paid call.
     *
     * One UPDATE does everything: it starts a new day at 1, or adds 1 to today's
     * count, and only when the limit is not reached. The database runs it as one
     * step, so requests sent at the same moment (also the first of a day) cannot
     * pass on the same reading.
     *
     * @return string TAKEN, LIMIT_REACHED (today's number is used up), or UNAVAILABLE
     *                (the counter could not be written; nothing was taken).
     */
    public static function reserve(): string
    {
        global $wpdb;

        self::$reservedDay = 0;
        if (!self::isCounted()) {
            return self::TAKEN;
        }
        $userId = get_current_user_id();
        if (!$userId) {
            return self::UNAVAILABLE;
        }
        $key = self::metaKey();
        $today = (int) wp_date('Ymd');
        $factor = self::DAY_FACTOR;

        // The row has to exist, holding a number, for the UPDATE to act on it.
        // Insert-if-absent in one statement narrows the window in which parallel
        // first requests each add a row (usermeta has no unique key to rule it
        // out); if two rows ever exist the UPDATE moves both, so the limit holds.
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one atomic insert-if-absent
        $stored = get_user_meta($userId, $key, true);
        if ($stored !== '' && !(is_string($stored) && ctype_digit($stored))) {
            // Not a number (left by an earlier build): start again from zero, or a
            // strict SQL mode would refuse the arithmetic below for ever.
            update_user_meta($userId, $key, '0');
        } elseif ($stored === '') {
            $wpdb->query($wpdb->prepare(
                "INSERT INTO {$wpdb->usermeta} (user_id, meta_key, meta_value)
                 SELECT %d, %s, '0' FROM DUAL
                  WHERE NOT EXISTS (SELECT 1 FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s)",
                $userId,
                $key,
                $userId,
                $key
            ));
            wp_cache_delete($userId, 'user_meta');
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one atomic check-and-add; the meta cache is cleared below
        $changed = $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->usermeta}
                SET meta_value = CASE
                    WHEN FLOOR(CAST(meta_value AS UNSIGNED) / %d) = %d THEN CAST(meta_value AS UNSIGNED) + 1
                    ELSE CAST(%s AS UNSIGNED)
                END
              WHERE user_id = %d AND meta_key = %s
                AND (FLOOR(CAST(meta_value AS UNSIGNED) / %d) <> %d OR MOD(CAST(meta_value AS UNSIGNED), %d) < %d)",
            $factor,
            $today,
            // As text: day times factor plus one is past a 32-bit PHP integer.
            sprintf('%d%05d', $today, 1),
            $userId,
            $key,
            $factor,
            $today,
            $factor,
            self::dailyLimit()
        ));
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        wp_cache_delete($userId, 'user_meta');

        if ($changed === false) {
            return self::UNAVAILABLE;
        }
        if ((int) $changed > 0) {
            self::$reservedDay = $today;
            return self::TAKEN;
        }
        // Nothing changed: the limit is reached, unless the row is not there at all.
        return get_user_meta($userId, $key, true) === '' ? self::UNAVAILABLE : self::LIMIT_REACHED;
    }

    /**
     * Give back the generation taken with reserve(), when it is certain that
     * nothing was generated or charged. Only the day it was taken on is touched.
     */
    public static function release(): void
    {
        global $wpdb;

        $day = self::$reservedDay;
        self::$reservedDay = 0;
        $userId = get_current_user_id();
        if (!$day || !$userId) {
            return;
        }
        $factor = self::DAY_FACTOR;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic decrement; the meta cache is cleared below
        $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->usermeta}
                SET meta_value = CAST(meta_value AS UNSIGNED) - 1
              WHERE user_id = %d AND meta_key = %s
                AND FLOOR(CAST(meta_value AS UNSIGNED) / %d) = %d AND MOD(CAST(meta_value AS UNSIGNED), %d) > 0",
            $userId,
            self::metaKey(),
            $factor,
            $day,
            $factor
        ));
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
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
