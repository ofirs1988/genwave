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
 * existed) and a daily number of generations for the whole site, shared by
 * everyone who is not an administrator, so the spend is bounded however many
 * accounts the site has. Administrators are never limited or counted.
 */
class AiAccess
{
    /** Capabilities an administrator can choose from, widest last. */
    const LEVELS = ['manage_options', 'edit_others_posts', 'publish_posts', 'edit_posts'];

    const DEFAULT_CAPABILITY = 'edit_posts';
    const DEFAULT_DAILY_LIMIT = 50;
    const MAX_DAILY_LIMIT = 10000;

    /**
     * The counter is one number per site: the day (YYYYMMDD) times this, plus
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

    /** Generations per day for the whole site (administrators aside); 0 means no limit. */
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

    /**
     * Whether the current user may use AI writing on items of this post type.
     *
     * Each level is read through the post type's own capabilities: "everyone
     * who can edit" is its edit capability, "Authors and above" its publish
     * capability, "Editors and above" its edit-others capability. A store role
     * with product capabilities only is then treated like the matching post
     * role. The caller still checks edit_post on the item itself.
     */
    public static function userCan(string $postType): bool
    {
        $capability = self::capability();
        $type = get_post_type_object($postType);
        if ($capability !== 'manage_options' && $type && isset($type->cap->$capability)) {
            $capability = $type->cap->$capability;
        }
        return current_user_can($capability);
    }

    /** Whether the current user is counted against the site's daily limit. */
    private static function isCounted(): bool
    {
        return !current_user_can('manage_options') && self::dailyLimit() > 0;
    }

    /**
     * The option that holds the site's counter. One per site: on a multisite
     * network every site has its own options table. Not autoloaded, and read
     * and written only by the queries below. uninstall.php removes the same
     * name (it runs without this class).
     */
    const USAGE_OPTION = 'genwave_ai_usage';

    /**
     * Take one of the site's generations for today, before the paid call.
     *
     * One UPDATE does the counting: it starts a new day at 1, or adds 1 to today's
     * count, and only when the limit is not reached. The database runs it as one
     * step, so requests sent at the same moment (also the first of a day) cannot
     * pass on the same reading. When it changes nothing, the row is read once to
     * tell why: missing (the site's first ever) or not a number, which is put
     * right and counted again, or today's number is used up.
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
        $today = (int) wp_date('Ymd');

        $changed = self::addOne($today);
        if ($changed === false) {
            return self::UNAVAILABLE;
        }
        if ($changed === 0) {
            $state = self::rowState($today);
            if ($state === false) {
                return self::UNAVAILABLE;
            }
            if ($state === self::ROW_FULL) {
                return self::LIMIT_REACHED;
            }
            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the counter is never read through the options cache
            $fixed = 1;
            if ($state === self::ROW_MISSING) {
                // option_name is unique, so parallel first requests cannot add two rows.
                $fixed = $wpdb->query($wpdb->prepare(
                    "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '0', 'no')",
                    self::USAGE_OPTION
                ));
            } elseif ($state === self::ROW_BAD) {
                $fixed = $wpdb->query($wpdb->prepare(
                    "UPDATE {$wpdb->options} SET option_value = '0' WHERE option_name = %s AND option_value NOT REGEXP '^[0-9]+$'",
                    self::USAGE_OPTION
                ));
            }
            // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            if ($fixed === false) {
                return self::UNAVAILABLE;
            }
            // Also when the row has room (ROW_OPEN): a parallel first request
            // added it between the count and the read.
            $changed = self::addOne($today);
            if ($changed === false) {
                return self::UNAVAILABLE;
            }
            if ($changed === 0) {
                // Used up by others in between, unless the row still could not be put right.
                $state = self::rowState($today);
                return ($state === self::ROW_FULL || $state === self::ROW_OPEN) ? self::LIMIT_REACHED : self::UNAVAILABLE;
            }
        }
        self::$reservedDay = $today;
        return self::TAKEN;
    }

    const ROW_FULL = 'full';
    const ROW_OPEN = 'open';
    const ROW_MISSING = 'missing';
    const ROW_BAD = 'bad';

    /**
     * What the counter row looks like, read only when the count changed nothing.
     *
     * @return string|false ROW_FULL (today's number is used up), ROW_OPEN (a number with
     *                      room), ROW_MISSING, ROW_BAD (not a number), false on a database error.
     */
    private static function rowState(int $today)
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the counter is never read through the options cache
        $value = $wpdb->get_var($wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
            self::USAGE_OPTION
        ));
        if ($value === null) {
            return $wpdb->last_error !== '' ? false : self::ROW_MISSING;
        }
        $value = (string) $value;
        if (!preg_match('/^[0-9]+$/', $value)) {
            return self::ROW_BAD;
        }
        // As text: the stored number is past a 32-bit PHP integer.
        $digits = strlen((string) (self::DAY_FACTOR - 1));
        $day = (int) substr($value, 0, -$digits);
        $count = (int) substr($value, -$digits);
        return ($day === $today && $count >= self::dailyLimit()) ? self::ROW_FULL : self::ROW_OPEN;
    }
    /**
     * The one statement that counts: a new day starts at 1, today's count grows
     * by 1, and nothing changes at the limit. A value that is not a number is
     * left alone (the CASE keeps a strict SQL mode from casting it and failing).
     *
     * @return int|false Rows changed (1 = taken, 0 = at the limit, no row, or not a number), false on a database error.
     */
    private static function addOne(int $today)
    {
        global $wpdb;

        $factor = self::DAY_FACTOR;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one atomic check-and-add
        $changed = $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->options}
                SET option_value = CASE
                    WHEN FLOOR(CAST(option_value AS UNSIGNED) / %d) = %d THEN CAST(option_value AS UNSIGNED) + 1
                    ELSE CAST(%s AS UNSIGNED)
                END
              WHERE option_name = %s
                AND CASE
                    WHEN option_value NOT REGEXP '^[0-9]+$' THEN 0
                    WHEN FLOOR(CAST(option_value AS UNSIGNED) / %d) <> %d OR MOD(CAST(option_value AS UNSIGNED), %d) < %d THEN 1
                    ELSE 0
                END = 1",
            $factor,
            $today,
            // As text: day times factor plus one is past a 32-bit PHP integer.
            sprintf('%d%05d', $today, 1),
            self::USAGE_OPTION,
            $factor,
            $today,
            $factor,
            self::dailyLimit()
        ));
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return $changed === false ? false : (int) $changed;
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
        if (!$day) {
            return;
        }
        $factor = self::DAY_FACTOR;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic decrement of the counter
        $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->options}
                SET option_value = CAST(option_value AS UNSIGNED) - 1
              WHERE option_name = %s
                AND FLOOR(CAST(option_value AS UNSIGNED) / %d) = %d AND MOD(CAST(option_value AS UNSIGNED), %d) > 0",
            self::USAGE_OPTION,
            $factor,
            $day,
            $factor
        ));
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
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
