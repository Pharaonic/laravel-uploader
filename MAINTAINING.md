# Maintaining This Package

This file records package-specific maintainer facts that are safe to keep in the public repository.

## Purpose

Upload files to any Laravel disk with hashed names, optional image thumbnails, S3 visibility control, temporary URLs, and a route that streams files from local disks.

## Supported Laravel lines

One branch per Laravel major, from `6.x` to the newest major. Each line's PHP range, `illuminate/*` constraint, and tools follow the Pharaonic Laravel line table. `6.x` runs PHPUnit, because Pest cannot install on Laravel 6; later lines run Pest.

Releases 1.x–3.x supported Laravel 6+, and 4.x supported Laravel 9+. The `N.x` lines replace them; 4.x receives no further releases.

## Core library

None. File sizes are formatted by `pharaonic/laravel-readable` (`readable_file_size()`), required at the same Laravel line. Thumbnails and image processing use `intervention/image` 4.x from `13.x` (13.1.0), whose PHP 8.3 floor only that line meets; `6.x`–`12.x` stay on 2.x, because 3.x needs PHP 8.1 and drops the Laravel facade. Every Intervention call lives in `Processing\ImageProcessor`, so that class and the driver-dependent image tests are the one place where the lines' code differs. On 4.x the driver follows Laravel's `images.default` (`imagick`, otherwise GD), the same setting Laravel's own image component uses. Video and audio processing run the optional FFmpeg and FFprobe binaries; there is no PHP dependency for them.

## Public API invariants

Configuration keys (`pharaonic.uploader.*`), publish tags, and registered Blade, Artisan, macro, and validation names are public API.

- Global helpers `upload()` and `uploaded()`, declared only when a function with the same name does not exist.
- The `Uploader` facade (`options()`, `route()`, `upload()`, `withoutEvents()`), bound as `pharaonic.uploader` and aliased to `Classes\Uploader`, so injection, the facade and the helpers share one instance. `options()` reads the configuration on every call; nothing is cached in the singleton. `route()` returns a `Classes\Router`.
- The `Upload` model, its `uploads` table, its `thumbnail` relation, and its `url()`, `temporaryUrl()`, `info()`, `size()`, `visibility()`, `public()` and `private()` methods.
- Upload options: `disk`, `path`, `visibility`, `thumbnail` (`width`, `height`, `ratio`), `processing` (a `Processing\Image`, `Video` or `Audio`).
- The `Processing\Image`, `Video` and `Audio` option classes (immutable; their `toArray()` shape is stored in `uploads.processing` and read back by `fromArray()`), `Jobs\ProcessUpload`, `Events\UploadProcessed` and `UploadProcessingFailed`, `Exceptions\ProcessingUnavailableException`, the `Upload::STATUS_*` values and the `original` relation. `Actions\*`, `Observers\*`, `Processing\Ffmpeg`, `ImageProcessor`, `MediaProcessor` and `Support\*` are `@internal`.
- The `events` config switch and `Uploader::withoutEvents()`. Suppression is decided when the work is done and kept until the after-commit dispatch; an upload made with events off stores `processing.events = false`, so its queued processing dispatches none either.
- The `uploader:process` command (dry run unless `--apply`).
- The route name `uploader.file` and URI `{uri}/{hash}` (default `/file/{hash}`). Stored content links to these URLs; never change them on an existing line.
- The migration files `2021_02_01_000001_create_uploads_table.php`, `2026_10_28_000001_make_uploads_hash_unique.php` and `2026_11_27_000001_add_processing_to_uploads_table.php` keep their names; schema changes always come as new migrations. Their classes stay named while `6.x`–`8.x` exist.
- Publish tags: `pharaonic`, `laravel-uploader`, `pharaonic-config`, `uploader-config`, `pharaonic-migrations`, `uploader-migrations`, `pharaonic-translations`, `uploader-translations`.
- Translations: `resources/lang/{en,ar}/messages.php`, namespace `uploader`, published to `lang_path('vendor/uploader')` (`resourcePath('lang/vendor/uploader')` on 6.x–8.x). Every package-owned message (exceptions, the 404 message, `uploader:process` output) goes through `Support\Messages`, which falls back to the English file when no translator is bound. Keep the English text unchanged: applications may match on it. Artisan option descriptions stay English (the signature is static).
- Model traits live in `Concerns` (`HasUrls`, `HasVisibility`). The 4.x `Traits\*` names were removed in 6.0.0.
- The deprecated `Pharaonic.uploader` key is applied from `config/Pharaonic/uploader.php` and kept in sync with `pharaonic.uploader`. It is removed only in the first line that supports PHP 8.6.

## Package-specific constraints

- The file route has no middleware group: it must set no session or cookies. It sends `X-Content-Type-Options: nosniff` and serves only the types listed in `Support\Disposition` inline; everything else is an attachment.
- Files on local disks are reachable by anyone holding the URL; the hash (67 random characters) is the only secret.
- `providesTemporaryUrls()` exists from Laravel 9; older lines treat an `s3` driver as supporting temporary URLs.
- Thumbnail and image tests need ext-gd and are skipped without it; CI installs it.
- Related records are written in one transaction on the `Upload` connection: an upload and its thumbnail, a processed image and its preserved original, and a deletion with its thumbnail and original (`Upload::delete()` wraps it). Files are deleted only after the row's deletion commits, and files stored inside a transaction that rolls back are deleted. Laravel's after-commit support exists only from 8.19, so `Support\Transactions` keeps its own callbacks on every line through `TransactionCommitted` and `TransactionRolledBack`; the `ProcessUpload` job, `UploadProcessed` and `UploadProcessingFailed` are dispatched the same way. Levels opened without a transaction event, as the never-committed transaction of a test's `RefreshDatabase`, do not count as the outermost transaction.
- FFmpeg and FFprobe are optional. They run through `proc_open()` with argument arrays (no shell), the `file` protocol only and the `Processing\Ffmpeg::DEMUXERS` allowlist, so playlists and network inputs are refused. Media tests generate their fixtures with FFmpeg and are skipped without it; the missing-binary tests always run.
- The test suite runs on SQLite by default. `UPLOADER_DB=mysql|mariadb|pgsql` with `UPLOADER_DB_HOST`, `_PORT`, `_DATABASE`, `_USERNAME` and `_PASSWORD` runs it on a server; those runs migrate afresh per test instead of wrapping it in a transaction, because after-commit callbacks only run on a real commit. CI installs FFmpeg on Ubuntu and runs the suite on MySQL 8.4, MariaDB 11 and PostgreSQL 16 in the `databases` job of `build.yml`, a package-specific addition to the template workflow; keep both when syncing the workflow from the template.

## Branch notes

Fixes land on the oldest affected line and are ported to every later line and `develop`.

From `10.x` the package ships Laravel Boost resources (`resources/boost/`: the guideline and the `uploader-development` skill), with `BoostResourcesTest`, the README `AI Ready` badge and the docs `ai-ready` section. They describe only public API, are the same on every line from `10.x`, and a change to them is ported like a fix. The lines below `10.x` have none, because Boost needs Laravel 10.

## Documentation

https://pharaonic.dev/packages/laravel/uploader

Keep this file factual and package-specific. General Pharaonic engineering policy belongs in the private engineering repository, not here.
