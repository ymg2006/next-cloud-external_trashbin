# Upgrade External Trashbin to 2.4.2 on LinuxServer.io Nextcloud

This procedure copies only `appinfo/`, `lib/`, and `LICENSE` from this 2.4.2 checkout to an existing app installation. It does not update or recreate the Docker container. LinuxServer.io documents Nextcloud image upgrades as image pulls followed by container recreation, and notes that its containers persist `/config` and `/data`; this app-only procedure leaves those mounts and container settings alone. LinuxServer.io generally does not recommend updating software inside containers, so use this only for the app-file update described here. See [LinuxServer.io Nextcloud](https://docs.linuxserver.io/images/docker-nextcloud/) and [container update guidance](https://docs.linuxserver.io/general/updating-our-containers/).

Nextcloud documents `occ app:getpath` for locating an installed app and `occ app:disable` / `occ app:enable` for managing it. The script uses those commands and the LinuxServer-provided `occ` entry point. See [Nextcloud apps commands](https://docs.nextcloud.com/server/stable/admin_manual/occ_apps.html) and [LinuxServer.io Nextcloud](https://docs.linuxserver.io/images/docker-nextcloud/).

## Before running

1. Use a host shell on the 1Panel machine where Docker and this checkout are available. Confirm that the checkout is version 2.4.2 and that the installed Nextcloud meets the app requirements (Nextcloud 34+, PHP 8.2+).
2. Take a restorable backup of the Nextcloud database using its normal database procedure. The script separately saves the currently installed `appinfo/`, `lib/`, and `LICENSE` files in a private host directory outside the apps directory. Keep both backups until the app has been checked.
3. Identify the exact running LinuxServer.io Nextcloud container by its name or ID. Do not use a generic container name if multiple Nextcloud instances are running.

## Deploy

From the checkout root, run these commands during a quiet maintenance window.
Pause external file changes and scheduled cleanup until the app is enabled again.
Back up the external storage, including its recycle files, before the upgrade.

```bash
docker ps --format 'table {{.ID}}\t{{.Image}}\t{{.Names}}'
read -rp 'LinuxServer Nextcloud container name or ID: ' CONTAINER
bash scripts/upgrade-linuxserver.sh "$CONTAINER" &&
  docker exec "$CONTAINER" occ app:list | grep -F 'external_trashbin: 2.4.2'
```

If extraction fails, the script leaves a previously enabled app disabled.
Use the host backup path printed before the copy to recover.

The script checks the image and running state, confirms the checkout version, asks the container's `occ app:getpath external_trashbin` for the installed app path, and backs up the three paths it will overwrite. If the app is currently enabled, it disables the app for the file copy and enables it again afterward. If it is disabled, that state is preserved. The script does not copy other checkout files, remove existing app files, run `maintenance:repair`, alter container configuration, or touch Nextcloud data files. It prints the host-side backup location when complete.

Version 2.4.2 adds no database migration. Enabling the app can update its installed version in Nextcloud. That is why a database backup is recommended before updating. This procedure does not update the Nextcloud server image or perform a Nextcloud major-version upgrade.

## Restore the previous app files

Use the backup archive path printed by the script. The following example restores the app code using the running container's current app path; replace the two values with the actual container name/ID and archive path. Run it from a host shell with Docker access:

```bash
CONTAINER='nextcloud'
BACKUP_ARCHIVE='/path/printed/by/the/script/external_trashbin-installed-files.tar.gz'
APP_PATH=$(docker exec "$CONTAINER" occ app:getpath external_trashbin)
docker exec "$CONTAINER" occ app:disable external_trashbin
docker exec -i "$CONTAINER" tar -xzf - -C "$APP_PATH" <"$BACKUP_ARCHIVE"
docker exec "$CONTAINER" chown -R abc:abc "$APP_PATH/appinfo" "$APP_PATH/lib"
docker exec "$CONTAINER" chown abc:abc "$APP_PATH/LICENSE"
docker exec "$CONTAINER" occ app:enable external_trashbin
```

Only run the final `app:enable` command if the app was enabled before the update. If restoring app files is not sufficient because the database changed, restore the database backup using the matching database-engine procedure as well. This does not require deleting the container or its volumes.
