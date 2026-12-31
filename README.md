# Packmaster

Painless Minecraft modpack hosting for [Pelican](https://pelican.dev).

Packmaster is a fork of [Modpack Manager](https://github.com/cosmii02/pelican-modpackmanager) by cosmii02, which provides the pack browser and installer. The fork adds automatic updates that undo themselves when the server does not start. One-step server creation is planned.

Do not install it next to Modpack Manager: both use the same PHP namespace and database tables.

## Dedicated install queue

Installs can take an hour. Set `PACKMASTER_QUEUE_CONNECTION=packmaster` in the panel's `.env` to give them their own database queue, and run a worker for it:

```console
php artisan queue:work packmaster --timeout=3600
```

This is needed for install tracking and cancellation to work when the panel's own queue uses Redis.

## Automatic updates

The **Pack updates** page turns on automatic updates for a CurseForge or Modrinth pack. The server needs at least 2 backup slots. An update:

1. waits for the update window, and for players to leave;
2. stops the server and takes a full backup;
3. replaces the pack's files, keeping the world, `server.properties`, `user_jvm_args.txt`, player lists and any files you list;
4. starts the server and waits until it answers a status request for 30 seconds;
5. if anything fails after the backup, restores the backup, egg and variables, and does not try that version again.

CurseForge versions without an official server pack are skipped by default, because a server built from the client pack can include client-only mods. Turn that off with `"require_server_pack": false` or on the page.

Changing Minecraft version or mod loader, and downgrading, always needs approval. Rollback only catches packs that fail to install or start.

`php artisan packmaster:run-updates` checks every server; the panel's scheduler runs it every five minutes.

Policies can also be declared outside the panel. Point `PACKMASTER_POLICIES_FILE` at a JSON object keyed by server external ID:

```json
{"my-server": {"provider": "curseforge", "project": "924189", "version": "latest", "channel": "release", "window": "04:00-06:00", "timezone": "America/Denver"}}
```

Other settings: `PACKMASTER_NTFY_URL` and `PACKMASTER_NTFY_TOKEN` for notifications, and `PACKMASTER_LOOPBACK_ADDRESS` when the panel cannot reach loopback allocations on `127.0.0.1`.

## Tests

`php tests/support.php` needs only PHP. `php tests/updater.php /path/to/panel` writes to the panel's database, so only run it on a disposable one.

## Servers managed elsewhere

Set `PACKMASTER_LOCKED_SERVERS` to a comma-separated list of server external IDs to keep Packmaster away from servers whose pack is managed by another tool.

## Pack browser and installer

Browse, install, update and switch Minecraft modpacks directly from the Pelican server panel.

Supports **CurseForge, Modrinth, FTB and ATLauncher**, with automatic handling for **Forge, NeoForge, Fabric and Quilt**. If the server does not already have the loader egg a selected pack needs, Modpack Manager can pull the current official egg from Pelican's `pelican-eggs/minecraft` repository, switch the server to it, configure the loader/Minecraft/Java settings, install the runtime and prepare the pack automatically.

The browser also includes descriptions, galleries, project links, pagination, multi-loader/category filters, provider-failure recovery and a final install confirmation. Individual **Mods / Plugins** have the same description/gallery/project-link and paging/filter experience. Plugins can also be installed from **SpigotMC** (via the Spiget mirror; latest free, SpigotMC-hosted jar only) and **PaperMC Hangar**.

When switching packs, Modpack Manager can back up the server, clean files from the old pack, preserve player/admin data and safe server settings, optionally keep or delete the existing world, and avoid carrying old world-generation settings into the new pack. Successful installs can also use the modpack artwork as the Pelican server icon.

For the complete 1.6.9 change list and implementation details, see `NOTES.md`.

> If the panel behaves unexpectedly after installing/updating the plugin, restart the Pelican queue worker. Example on Ubuntu: `sudo systemctl restart pelican-queue`

Docker-deployed Pelican panels may not support plugins in the same way as a normal panel installation.
