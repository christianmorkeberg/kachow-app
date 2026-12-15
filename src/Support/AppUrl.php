<?php

declare(strict_types=1);

namespace App\Support;

/**
 * The address the app is reached at from outside — for links the assistant hands out (exports, invites, setup scripts, kiosk).
 * One place, so a link made in a cron run (a scheduled task: no request, no Host header) points at the live app, not at localhost.
 */
final class AppUrl
{
    public const LIVE = 'https://assistant.kachow.dk';

    /** No trailing slash. APP_BASE_URL when set; else this request's host (https, except a local dev server); else LIVE. */
    public static function base(): string
    {
        $configured = $_ENV['APP_BASE_URL'] ?? '';
        if (is_string($configured) && $configured !== '') {
            return rtrim($configured, '/');
        }
        $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
        if ($host === '') {
            return self::LIVE;
        }
        $https = ($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off';
        $local = (bool) preg_match('/^(localhost|127\.0\.0\.1|\[::1\])(:\d+)?$/', $host);

        return ($https || !$local ? 'https' : 'http') . '://' . $host;
    }

    /** base() without the scheme ("assistant.kachow.dk"), for a device's server setting. */
    public static function host(): string
    {
        return (string) preg_replace('#^https?://#', '', self::base());
    }
}
