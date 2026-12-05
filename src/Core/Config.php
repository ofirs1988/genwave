<?php

namespace GenWavePlugin\Core;

if (!defined('ABSPATH')) {
    exit;
}

class Config {
    private static $options = [
        'license_key' => '',
        'domain' => '',
        'active' => '',
        'uidd' => '',
        'token' => '',
        'plan' => '',
        'credits' => '',
        'license_expired' => '0',
        'expiration_date' => '',
        // v2 signed auth: stable site id + derived per-site signing key (base64).
        'site_uid' => '',
        'site_key' => '',
        // '1' after the admin disconnected on purpose: no "reconnect" nagging then.
        'disconnected' => '0',
        // '1' once the agent refused this site's signature (401): the key was revoked or the site disconnected in the account.
        'auth_rejected' => '0',
        // AI writing: the lowest capability that may generate, and generations per day for the site (Core\AiAccess).
        'ai_capability' => '',
        'ai_daily_limit' => '',
    ];

    public static function get($key) {
        if (array_key_exists($key, self::$options)) {
            return get_option('genwave_' . $key, self::$options[$key]);
        }
        return null;
    }

    public static function set($key, $value) {
        if (array_key_exists($key, self::$options)) {
            update_option('genwave_' . $key, sanitize_text_field($value));
        }
    }

    public static function delete($key) {
        if (array_key_exists($key, self::$options)) {
            delete_option('genwave_' . $key);
        }
    }

    public static function load_defaults() {
        foreach (self::$options as $key => $default) {
            if (get_option('genwave_' . $key) === false) {
                add_option('genwave_' . $key, $default);
            }
        }
    }

    public static function delete_all() {
        foreach (self::$options as $key => $default) {
            delete_option('genwave_' . $key);
        }
    }
}
