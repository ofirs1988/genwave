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

    /** reserve() answers. */
    const TAKEN = 'taken';
    const LIMIT_REACHED = 'limit';
    const UNAVAILABLE = 'unavailable';

    /** @var string The day the last reserve() counted against, so release() gives back that day only. */
    private static $reservedDay = '';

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

    /**
     * The user meta key of the counter: ['day' => 'Y-m-d', 'count' => int].
     * Per site, because user meta is shared across a multisite network.
     * uninstall.php removes the same key (it runs without this class).
     */
    public static function metaKey(): string
    {
        return 'genwave_ai_usage_' . get_current_blog_id();
    }

    /**
     * Run a read-and-write of one user's counter with no other request in between.
     *
     * A named database lock, so requests sent at the same moment (also the first
     * ones of a day, when the count is reset) take their turn one by one.
     *
     * @param int      $userId The user whose counter is touched.
     * @param callable $work   Receives nothing, returns the result.
     * @return mixed The result of $work, or null when the lock could not be taken.
     */
    private static function locked(int $userId, callable $work)
    {
        global $wpdb;

        $name = 'gw_ai_' . md5(DB_NAME . '|' . $wpdb->prefix . '|' . get_current_blog_id() . '|' . $userId);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a named lock, nothing to cache
        $got = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $name, 5));
        if ((string) $got !== '1') {
            return null;
        }
        try {
            // Another request may have changed the counter since this one loaded the user's meta.
            wp_cache_delete($userId, 'user_meta');
            return $work();
        } finally {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- releases the named lock
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
        }
    }

    /**
     * Take one of today's generations for the current user, before the paid call.
     *
     * @return string TAKEN, LIMIT_REACHED (today's number is used up), or UNAVAILABLE
     *                (the counter could not be read or written; nothing was taken).
     */
    public static function reserve(): string
    {
        self::$reservedDay = '';
        if (!self::isCounted()) {
            return self::TAKEN;
        }
        $userId = get_current_user_id();
        if (!$userId) {
            return self::UNAVAILABLE;
        }
        $limit = self::dailyLimit();
        $key = self::metaKey();
        $today = wp_date('Y-m-d');

        $answer = self::locked($userId, function () use ($userId, $key, $today, $limit) {
            $saved = get_user_meta($userId, $key, true);
            $count = (is_array($saved) && ($saved['day'] ?? '') === $today) ? (int) ($saved['count'] ?? 0) : 0;
            if ($count >= $limit) {
                return self::LIMIT_REACHED;
            }
            update_user_meta($userId, $key, ['day' => $today, 'count' => $count + 1]);
            // Read it back: a store that silently refuses the write must not pass as taken.
            wp_cache_delete($userId, 'user_meta');
            $check = get_user_meta($userId, $key, true);
            return (is_array($check) && ($check['day'] ?? '') === $today && (int) ($check['count'] ?? 0) === $count + 1)
                ? self::TAKEN
                : self::UNAVAILABLE;
        });

        if ($answer === self::TAKEN) {
            self::$reservedDay = $today;
        }
        return $answer === null ? self::UNAVAILABLE : $answer;
    }

    /**
     * Give back the generation taken with reserve(), when it is certain that
     * nothing was generated or charged. Only the day it was taken on is touched.
     */
    public static function release(): void
    {
        $day = self::$reservedDay;
        self::$reservedDay = '';
        $userId = get_current_user_id();
        if ($day === '' || !$userId) {
            return;
        }
        $key = self::metaKey();
        self::locked($userId, function () use ($userId, $key, $day) {
            $saved = get_user_meta($userId, $key, true);
            if (is_array($saved) && ($saved['day'] ?? '') === $day && (int) ($saved['count'] ?? 0) > 0) {
                update_user_meta($userId, $key, ['day' => $day, 'count' => (int) $saved['count'] - 1]);
            }
            return true;
        });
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
