# Changelog

## 2.4.2

- Route individual DAV deletions using existing cache metadata when possible. Keep physical checks, authorization and locking in the shared purge implementation.
- Allow short-lived readers up to 1.55 seconds of backoff. Retry only lock acquisition.
- Log persistent lock conflicts at error level with the operation stage, scope, provider, known lock state and retry count. Do not include raw exception text or paths in the diagnostic context.

## 2.4.1

- Purge external files and non-empty directories through validated storage operations. Keep core trash handling for internal storage.
- Take an exclusive payload lock without a shared upgrade. Retry contention twice and release only locks acquired by the current attempt.
- Verify owner, mount, storage identity, paths and permissions. Preserve records on ambiguous absence and failed deletion.
- Remove cached descendants and propagate parent changes after deletion. Serialize purge and restore on the same payload.
- Fix the initial folder delete returning 403 after a successful move and the missing timestamp in restore cache propagation.
- Add structured failure logs, standalone regression tests, disposable Nextcloud 34/35 integration tests and a LinuxServer.io upgrade script.
- Keep the existing database schema, recycle layout and original filenames.

## 2.4.0

- Completed deployment-specific hardcoding audit.
- Restricted the DAV/download/delete storage wrapper to external mounts only.
- Centralized supported external mount types.
- Replaced `time()` with Nextcloud's `ITimeFactory`.
- Removed the hardcoded `/<uid>/files/` path assumption.
- Generalized runtime documentation from SMB-only wording to external storage.
- Added final audit documentation and release validation.

## 2.3.2

- Restored items through a direct same-storage rename.
- Avoided the generic cache move path that produced null metadata errors.
- Rebuilt cache state after a successful restore.

## 2.3.1

- Replaced unsupported `QueryBuilder::selectLiteral()` usage.

## 2.3.0

- Stored new recycle payloads below `.recycle/<timestamp>/<original-path>` while preserving the original basename.
