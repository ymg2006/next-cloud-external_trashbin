#!/usr/bin/env bash
set -Eeuo pipefail

APP_ID='external_trashbin'
RELEASE_VERSION='2.4.1'

usage() {
    printf 'Usage: %s <running-linuxserver-nextcloud-container>\n' "$0" >&2
    exit 2
}

[[ $# -eq 1 ]] || usage
CONTAINER=$1

SCRIPT_DIR=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
APP_SRC=$(cd -- "$SCRIPT_DIR/.." && pwd)

[[ -f "$APP_SRC/appinfo/info.xml" && -d "$APP_SRC/lib" && -f "$APP_SRC/LICENSE" ]] || {
    printf 'Checkout is missing appinfo/info.xml, lib, or LICENSE: %s\n' "$APP_SRC" >&2
    exit 1
}
grep -Fq "<version>${RELEASE_VERSION}</version>" "$APP_SRC/appinfo/info.xml" || {
    printf 'Checkout is not External Trashbin %s.\n' "$RELEASE_VERSION" >&2
    exit 1
}

docker inspect --type container "$CONTAINER" >/dev/null
RUNNING=$(docker inspect --format '{{.State.Running}}' "$CONTAINER")
[[ "$RUNNING" == true ]] || {
    printf 'Container is not running: %s\n' "$CONTAINER" >&2
    exit 1
}
IMAGE=$(docker inspect --format '{{.Config.Image}}' "$CONTAINER")
case "$IMAGE" in
    lscr.io/linuxserver/nextcloud|lscr.io/linuxserver/nextcloud:*|linuxserver/nextcloud|linuxserver/nextcloud:*) ;;
    *)
        printf 'Container image is not recognized as LinuxServer.io Nextcloud: %s\n' "$IMAGE" >&2
        exit 1
        ;;
esac

docker exec "$CONTAINER" occ status >/dev/null
APP_PATH=$(docker exec "$CONTAINER" occ app:getpath "$APP_ID")
[[ "$APP_PATH" == /* && "${APP_PATH##*/}" == "$APP_ID" ]] || {
    printf 'occ app:getpath returned an unexpected app path: %s\n' "$APP_PATH" >&2
    exit 1
}

APP_LIST=$(docker exec "$CONTAINER" occ app:list --enabled)
APP_WAS_ENABLED=no
if grep -Eq "^[[:space:]]*-[[:space:]]+$APP_ID:" <<<"$APP_LIST"; then
    APP_WAS_ENABLED=yes
fi

BACKUP_DIR=$(mktemp -d "${HOME:-/tmp}/external-trashbin-${RELEASE_VERSION}-backup.XXXXXX")
chmod 700 "$BACKUP_DIR"
BACKUP_ARCHIVE="$BACKUP_DIR/${APP_ID}-installed-files.tar.gz"
SOURCE_ARCHIVE="$BACKUP_DIR/${APP_ID}-${RELEASE_VERSION}.tar.gz"

# Keep a host-side copy of exactly the paths this procedure may overwrite.
docker exec "$CONTAINER" tar -C "$APP_PATH" -czf - appinfo lib LICENSE >"$BACKUP_ARCHIVE"
tar -tzf "$BACKUP_ARCHIVE" >/dev/null
tar -czf "$SOURCE_ARCHIVE" -C "$APP_SRC" appinfo lib LICENSE
tar -tzf "$SOURCE_ARCHIVE" >/dev/null

printf 'Backup of the replaced app files: %s\n' "$BACKUP_ARCHIVE"
if [[ "$APP_WAS_ENABLED" == yes ]]; then
    docker exec "$CONTAINER" occ app:disable "$APP_ID"
fi

# On a partial extraction leave the app disabled for recovery.
docker exec -i "$CONTAINER" tar -xzf - -C "$APP_PATH" <"$SOURCE_ARCHIVE"
docker exec "$CONTAINER" chown -R abc:abc "$APP_PATH/appinfo" "$APP_PATH/lib"
docker exec "$CONTAINER" chown abc:abc "$APP_PATH/LICENSE"
docker exec "$CONTAINER" grep -Fq "<version>${RELEASE_VERSION}</version>" "$APP_PATH/appinfo/info.xml"

if [[ "$APP_WAS_ENABLED" == yes ]]; then
    docker exec "$CONTAINER" occ app:enable "$APP_ID"
fi

printf 'Installed External Trashbin %s in %s.\n' "$RELEASE_VERSION" "$APP_PATH"
printf 'Original app state preserved: %s\n' "$APP_WAS_ENABLED"
