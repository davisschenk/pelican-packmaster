<?php

return [
    'curseforge_api_key' => env('PACKMASTER_CURSEFORGE_API_KEY', ''),
    'modrinth_token'     => env('PACKMASTER_MODRINTH_TOKEN', ''),

    // The Modpacks page only shows on servers whose egg has one of these tags
    // (case-insensitive). Default: minecraft. An empty list disables the filter
    // and shows the page on every server. Edited via the plugin settings UI,
    // persisted as a comma-separated PACKMASTER_EGG_TAGS env value.
    'required_egg_tags' => array_values(array_filter(
        array_map('trim', explode(',', (string) env('PACKMASTER_EGG_TAGS', 'minecraft'))),
        fn ($t) => $t !== ''
    )),

    // Comma-separated external IDs of servers whose pack is managed elsewhere.
    // The Modpacks and Mods pages are hidden and refuse changes on them.
    'locked_servers' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('PACKMASTER_LOCKED_SERVERS', ''))
    ), fn ($id) => $id !== '')),

    // JSON file of update policies declared outside the panel, keyed by server
    // external ID. They win over policies set on the Pack updates page.
    'policies_file' => env('PACKMASTER_POLICIES_FILE') ?: null,

    // Where the panel reaches game ports allocated on a loopback or wildcard address.
    'loopback_address' => env('PACKMASTER_LOOPBACK_ADDRESS') ?: '127.0.0.1',

    // Optional ntfy topic URL for update results.
    'ntfy_url' => env('PACKMASTER_NTFY_URL') ?: null,
    'ntfy_token' => env('PACKMASTER_NTFY_TOKEN') ?: null,

    // Files always preserved during a modpack update
    'preserved_files' => [
        'eula.txt',
        'ops.json',
        'whitelist.json',
        'banned-players.json',
        'banned-ips.json',
        'usercache.json',
    ],

    // Operational server.properties values that may safely carry across installs.
    // World generation, datapack selection, seed, level type, generator settings,
    // resource-pack settings, and other pack-owned values intentionally are not here.
    'preserved_server_properties' => [
        'server-ip',
        'server-port',
        'query.port',
        'rcon.port',
        'rcon.password',
        'enable-query',
        'enable-rcon',
        'motd',
        'max-players',
        'online-mode',
        'white-list',
        'enforce-whitelist',
        'enable-status',
        'hide-online-players',
        'broadcast-console-to-ops',
        'broadcast-rcon-to-ops',
        'op-permission-level',
        'function-permission-level',
        'difficulty',
        'gamemode',
        'force-gamemode',
        'hardcore',
        'pvp',
        'allow-flight',
        'enable-command-block',
        'spawn-protection',
        'view-distance',
        'simulation-distance',
        'player-idle-timeout',
        'max-tick-time',
    ],

    // When enabled, modpack installs leave the server's current egg, variables,
    // startup command, and Docker image untouched (no egg switching or loader reinstall).
    'disable_egg_switching' => filter_var(env('PACKMASTER_DISABLE_EGG_SWITCHING', false), FILTER_VALIDATE_BOOLEAN),

    // When enabled, the installer writes a small .packmaster.json file into
    // each server's own files after a successful install, and the Modpacks page
    // reads it to recover the "currently installed" pack when no database record
    // exists (e.g. records lost on a plugin re-install). Disabled by default.
    'store_metadata' => filter_var(env('PACKMASTER_STORE_METADATA', false), FILTER_VALIDATE_BOOLEAN),

    // Sort weight for the "Modpacks" entry in the server-panel sidebar. Lower
    // numbers appear higher in the list. Edited via the plugin settings UI and
    // persisted as PACKMASTER_NAV_SORT.
    'navigation_sort' => (int) env('PACKMASTER_NAV_SORT', 50),

    // Max download size in MB before job times out
    'download_timeout' => 300,

    // How many files Wings pulls onto the server at once during install. Each
    // file is fetched by Wings directly from its source (e.g. CurseForge's CDN),
    // so this caps both Wings' simultaneous remote downloads and concurrent
    // CurseForge fetches. Wings rejects extra simultaneous downloads past its own
    // limit (3 by default); raise this only if your Wings config and API limits allow.
    'remote_download_concurrency' => max(1, (int) env('PACKMASTER_REMOTE_DOWNLOAD_CONCURRENCY', 3)),

    // FTB's dist.modpacks.ch downloads (and gzipped text files from
    // files.feed-the-beast.com) do not provide Content-Length, so Wings
    // cannot pull them directly. The Panel fallback downloads a small bounded
    // batch concurrently, then writes each completed file to Wings. Four is a
    // conservative default; advanced users can raise it to at most 8.
    'panel_fallback_concurrency' => max(1, min(8, (int) env('PACKMASTER_PANEL_FALLBACK_CONCURRENCY', 4))),

    // Queue connection for install jobs. Empty uses the panel's default. Set it to
    // 'packmaster' for a database queue of its own, served by
    // `php artisan queue:work packmaster`: installs then never block the panel's
    // queue, and the Modpacks page can track and cancel them on a Redis panel.
    'queue_connection' => env('PACKMASTER_QUEUE_CONNECTION') ?: null,

    // ─── Scheduled update checks ───────────────────────────────────────────────
    // Periodically check installed modpacks for newer versions and notify the
    // server owner (panel bell) when a new version first appears.
    'update_checks_enabled' => env('PACKMASTER_UPDATE_CHECKS', true),

    // How often the scheduler runs the check. One of:
    //   'hourly' | 'every_six_hours' | 'twice_daily' | 'daily' | 'weekly'
    'update_check_frequency' => env('PACKMASTER_UPDATE_FREQUENCY', 'daily'),
];
