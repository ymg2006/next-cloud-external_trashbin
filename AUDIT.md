# Final hardcoding and portability audit

Release **2.4.2**

Reviewed on **Nextcloud 34 and 35**

## Runtime values not hardcoded

The application contains no deployment-specific runtime values for:

- Nextcloud hostname or public URL
- IP address, SMB server, share, domain, username, or password
- Nextcloud user ID such as `admin`
- External mount names such as `Cloud` or `Files`
- Database engine, database name, or table prefix such as `oc_`
- Docker container name, Unix account, app path, data path, or `occ` path

The database table is referenced as `external_trash_items`; Nextcloud's database layer applies the configured table prefix automatically.

## Intentional constants

These values are application or Nextcloud protocol identifiers, not deployment assumptions:

- App ID: `external_trashbin`
- External recycle directory: `.recycle`
- Nextcloud mount types: `external` and `external-session`
- DAV deleted-file suffix: `.d<timestamp>`
- Nextcloud compatibility: minimum major version 34
- Background retention interval: 30 minutes

## Hardening changes in 2.4.0

- The storage wrapper is now attached only to external and external-session mounts. It no longer changes `fopen`, `unlink`, or `rmdir` behavior on primary/internal storage.
- Supported mount-type strings are centralized in one class.
- Deletion time uses Nextcloud's `ITimeFactory` rather than PHP's global `time()`.
- User-relative display paths are derived from `IRootFolder::getUserFolder()->getPath()` rather than assuming `/<uid>/files/`.
- SMB-specific comments were generalized because the runtime code uses `IStorage` and can operate on any writable external backend that supports the required storage operations.

## Permanent deletion investigation

The [35.0.4 release](https://github.com/nextcloud/server/blob/v35.0.4/version.php) identifies build 35.0.4.3.
The [file node](https://github.com/nextcloud/server/blob/v35.0.4/lib/private/Files/Node/File.php#L115)
delegates to the [View delete pipeline](https://github.com/nextcloud/server/blob/v35.0.4/lib/private/Files/View.php#L1212).
View takes a shared lock before hooks and upgrades it before mutation.
The [Redis locking provider](https://github.com/nextcloud/server/blob/v35.0.4/lib/private/Lock/MemcacheLockingProvider.php#L122)
can upgrade only when the shared count is one. The same sequence exists in
[Nextcloud 34](https://github.com/nextcloud/server/blob/stable34/lib/private/Files/View.php).

On a disposable 35.0.4.3 Local mount, listing and resolving the payload left
zero locks in the provider. Holding a separate shared reader and calling the
old node deletion reproduced the exact two-shared-lock error. One lock was
the reader's and one came from View. The production trace cannot identify
the other reader. No application code should unlock a guessed owner.

Activity resolves access through the share manager, which [walks parent nodes](https://github.com/nextcloud/server/blob/v35.0.4/lib/private/Share20/Manager.php#L1757).
A hidden or uncached parent can fail that lookup. The production reason for
the missing parent remains unknown. [SMB](https://github.com/nextcloud/server/blob/v35.0.4/apps/files_external/lib/Lib/Storage/SMB.php)
can filter hidden or denied entries and report false on forbidden lookups.
The old broad NotFound catch could discard a live record. The new purge
does not run generic node delete hooks or infer absence from a node lookup.

[Core trash storage](https://github.com/nextcloud/server/blob/v35.0.4/apps/files_trashbin/lib/Storage.php)
can attempt to re-trash an uncached payload without dispatching a move event.
The app omits that specific wrapper during purge. For the original move, the
app wrapper now runs inside the core wrapper, so it can consume the one-time
bypass after the move event. Local and SMB implement recursive directory
removal. Neither takes the View payload lock in these methods.
[Updater removal](https://github.com/nextcloud/server/blob/v35.0.4/lib/private/Files/Cache/Updater.php#L97)
removes cache entries and propagates the size change.

## Compatibility boundary

The trash backend and wrapper classes are private Nextcloud APIs. Review
their contracts on upgrade. The app trusts the backend's storage identity
and delete result. A server-side replacement at the same path with an
unchanged storage ID cannot always be distinguished from the original file.

## 2.4.2 investigation

A production request reached the 2.4.1 lock handler. Its log level excluded
the app warning, so the trace alone did not identify the lock holder.
In a disposable Nextcloud 35.0.4.3 Redis environment, an independent reader
held a nested file for 480 ms. Version 2.4.1 stopped after about 187 ms.
Version 2.4.2 succeeded after about 840 ms on the same fixture. A reader
lasting nine seconds still prevented deletion. The file and row remained,
and the reader retained its locks. After release the individual DAV DELETE
returned 204. This demonstrates a timing failure without identifying the
production reader.

## 2.4.1 validation

The standalone suite passed on PHP 8.2.37 and 8.5.14. Disposable Podman
projects running Nextcloud 34.0.7.2 and 35.0.4.3 with MariaDB, Redis and Local
storage passed all scenarios in `tests/integration/run.ps1`. The lock probe
checks the provider before PHP shutdown. The DAV checks inspect the physical
tree, database, cache, Redis and subsequent listing.

Additional disposable checks on 35.0.4.3 used SQLite, Redis, Samba and the
command-line SMB client. File download, purge, nested directory purge and
restore passed. A second user's DAV request for the first user's trash
entry returned 404. Disabling the Samba account or pointing the mount at
a different share preserved the payload and row. Retrying after recovery
succeeded. A session-credential share retained a record during expiry
without a login and allowed the authenticated user to purge it. Activity
logged a file-ID lookup error during the session mount upload. That upload
succeeded. The specific production parent lookup error was not reproduced.

These checks used the official Nextcloud Apache images and DAV requests.
The LinuxServer.io deployment, Dragonfly and browser rendering were outside
this test environment.
