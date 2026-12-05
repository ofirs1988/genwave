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

    /**
     * Count one generation for the current user.
     *
     * @return bool False when today's limit is already used up (nothing is counted then).
     */
    public static function consume(): bool
    {
        if (current_user_can('manage_options')) {
            return true;
        }
        $limit = self::dailyLimit();
        if ($limit === 0) {
            return true;
        }
        $userId = get_current_user_id();
        if (!$userId) {
            return false;
        }
        // Per site: user meta is shared across a multisite network.
        $key = 'genwave_ai_usage_' . get_current_blog_id();
        $today = wp_date('Y-m-d');
        $saved = get_user_meta($userId, $key, true);
        $count = (is_array($saved) && ($saved['day'] ?? '') === $today) ? (int) ($saved['count'] ?? 0) : 0;
        if ($count >= $limit) {
            return false;
        }
        update_user_meta($userId, $key, ['day' => $today, 'count' => $count + 1]);
        return true;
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
