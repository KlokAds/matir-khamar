<?php

return [

    /*
    | Farm name shown across the app and on printed reports.
    */
    'name' => env('KHAMAR_NAME', 'Klok মাটির খামার'),

    /*
    | Admins and managers must switch on two-factor login before they can
    | use the books. Keep this on in production.
    */
    'require_two_factor' => (bool) env('KHAMAR_REQUIRE_2FA', true),

    /*
    | Largest voucher image or PDF accepted, in kilobytes.
    */
    'max_voucher_kb' => (int) env('KHAMAR_MAX_VOUCHER_KB', 5120),

    /*
    | Updates from GitHub. Every push to main is built into the hostinger-dist
    | branch by .github/workflows/hostinger-deploy.yml; the live site checks
    | that branch out (Setup → App update, or `php artisan khamar:update`).
    | auto: the scheduler pulls a newer build by itself every 10 minutes.
    */
    'updates' => [
        'branch' => env('KHAMAR_UPDATE_BRANCH', 'hostinger-dist'),
        'auto' => (bool) env('KHAMAR_AUTO_UPDATE', false),
        'repository' => env('KHAMAR_REPOSITORY', 'https://github.com/KlokAds/matir-khamar'),
    ],

    /*
    | No hPanel cron: web traffic starts `schedule:run` at most once a minute
    | (App\Support\WebCron). On for the live server through .env.
    */
    'web_cron' => (bool) env('KHAMAR_WEB_CRON', false),

    /*
    | Command-line php for processes the web app starts (updates). Empty: the
    | php next to the web one (Hostinger: /opt/alt/php85/usr/bin/php).
    */
    'php_cli' => env('KHAMAR_PHP_CLI'),

    /*
    | The assistant (AI button, bottom right). Its thinking is done by Klok's hub, which runs the
    | AI the owner logged in there (one connection for all his apps). url: the hub
    | (https://hub.klokads.com); key: this app's key there (`klok app key add khamar`, shown
    | once). Empty: the chat says the assistant is not connected yet and how to connect it.
    */
    'agent' => [
        'url' => env('KLOK_APP_URL'),
        'key' => env('KLOK_APP_KEY'),
        // This app's MCP address the hub's AI reads through (default: this site's /mcp).
        'mcp_url' => env('KLOK_APP_MCP_URL'),
        // A question with no answer after this long is told as failed, with why and what to do. Momo runs on Opus
        // (owner 21 Dec), which the hub gives 330 s for a big job (photos of several memo pages), so wait a bit longer.
        'answer_seconds' => (int) env('KLOK_APP_ANSWER_SECONDS', 360),
    ],

];
