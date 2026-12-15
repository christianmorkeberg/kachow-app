<?php

declare(strict_types=1);

// AppUrl: the one place links the assistant hands out get their address from. Run: php bin/app-url-test.php

require __DIR__ . '/../vendor/autoload.php';

use App\Support\AppUrl;

$pass = 0; $fail = 0;
function check(string $l, bool $ok, string $d = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? '  ✓ ' : '  ✗ ') . $l . ($ok || $d === '' ? '' : "  ($d)") . "\n"; }

unset($_ENV['APP_BASE_URL'], $_SERVER['HTTP_HOST'], $_SERVER['HTTPS']);
check('a cron run (no request) links to the live app, not localhost', AppUrl::base() === AppUrl::LIVE, AppUrl::base());
$_SERVER['HTTP_HOST'] = 'assistant.example.com';
check('a request: its own host, over https', AppUrl::base() === 'https://assistant.example.com', AppUrl::base());
check('host() is the bare host', AppUrl::host() === 'assistant.example.com', AppUrl::host());
$_SERVER['HTTP_HOST'] = 'localhost:8000';
check('a local dev server stays on http', AppUrl::base() === 'http://localhost:8000', AppUrl::base());
$_SERVER['HTTPS'] = 'on';
check('… unless it runs https', AppUrl::base() === 'https://localhost:8000', AppUrl::base());
$_ENV['APP_BASE_URL'] = 'https://kachow.example.org/';
check('APP_BASE_URL wins, without its trailing slash', AppUrl::base() === 'https://kachow.example.org', AppUrl::base());
check('… and host() follows it', AppUrl::host() === 'kachow.example.org', AppUrl::host());

printf("\n%d passed, %d failed\n", $pass, $fail);
exit($fail > 0 ? 1 : 0);
