# Changelog

All notable changes to this project will be documented in this file.

## 13.5.0 - 2026-12-04

### Added

- Supports PHP 8.6. Its fileinfo reports an animated PNG as `image/apng` instead of `image/png`; Image processing reads both as PNG, so such an upload is still stored unchanged with the `skipped` status.

### Fixed

- In an application's tests that use `RefreshDatabase`, the package's after-commit work (`UploadProcessed`, `UploadProcessingFailed`, the `ProcessUpload` job and file deletions) waited for the transaction it opens around each test, which never commits, so `Event::fake()` and `Storage::fake()` never saw it. Levels opened without Laravel's transaction events no longer count: the work runs as if that transaction were not there.
- The AI Ready docs say Boost 2 installs the guideline and the `uploader-development` skill. A test renders the Boost guideline through Blade and checks its code comes out as written.

## 13.4.0 - 2026-12-04

### Added

- The `events` config option (default `true`) and `Uploader::withoutEvents()`, which suppress the package's events for the work done inside the callback, including the queued processing of an upload made there. Scopes nest and end even when the callback throws.
- English and Arabic translations of every package-owned message (exceptions, the file route's 404 message, `uploader:process` output) under the `uploader` namespace, published with the `uploader-translations` and `pharaonic-translations` tags (also `pharaonic` and `laravel-uploader`). The English text is unchanged.

### Changed

- Behavior change from 13.3.x: the uploader reads `pharaonic.uploader` on every call instead of keeping the values it read first, so a configuration changed during a request or a queue worker's lifetime applies to the next upload.
- Behavior change from 13.3.x: injecting `Classes\Uploader` resolves the same instance as the facade and the helpers.
- Behavior change from 13.3.x: an upload and its thumbnail record, and a processed image and its preserved original, are saved in one transaction; deleting an upload deletes its thumbnail and original records in the same transaction.
- Behavior change from 13.3.x: `UploadProcessingFailed` is dispatched once the outermost transaction commits, and not when it rolls back.
- Every PHP file declares `strict_types=1`; internal actions and observers have native return types.
- The helpers file is `src/helpers.php`.
- The package requires `illuminate/container`, `illuminate/events` and `illuminate/translation`, which it uses directly, and `composer-runtime-api` ^2.0.
- The upgrade guide is the last docs section; the docs show a request and response of the file route and the `events` option.
- The Boost skill covers the `events` option, `Uploader::withoutEvents()` and the translations.

## 13.3.1 - 2026-11-29

### Fixed

- After-commit work (file deletions, processing jobs, rollback clean-ups) registered in a transaction that ended without a transaction event, as Laravel does when a commit fails, no longer runs in a later, unrelated transaction. It is discarded as rolled back once a transaction begins, commits or rolls back at that level or below.

## 13.3.0 - 2026-11-28

### Added

- Laravel Boost resources: a guideline and the `uploader-development` skill, so coding agents in applications that use Boost learn the package. The README, the package page and the docs show that the package is AI ready, with a new AI Ready section.

### Changed

- A new cover for the package page and the README.

## 13.2.0 - 2026-11-28

### Added

- Image processing through the new `processing` upload option and `Processing\Image`: `resize()` (keeps the ratio, no upscaling unless asked), `compress()`, `convert()` to jpg, png, gif, webp or avif, `thumbnail()` / `withoutThumbnail()` and `preserveOriginal()`. A thumbnail is made only with `thumbnail()`, which uses the new `thumbnail` config size when given no size. JPEG EXIF orientation is applied, transparency becomes white in JPEG, and animated images are stored unchanged with the `skipped` status.
- Video and audio processing with FFmpeg through `Processing\Video` (`thumbnail()`, `resize()`, `compress()`, `codec()`, `convert()`, `bitrate()`, `frameRate()`, `mute()`, `preserveOriginal()`, `synchronous()`) and `Processing\Audio` (`convert()`, `bitrate()`, `sampleRate()`, `channels()`, `preserveOriginal()`, `synchronous()`). FFmpeg and FFprobe are optional; asking for processing without them throws `Exceptions\ProcessingUnavailableException` before anything is stored.
- The `Jobs\ProcessUpload` job, dispatched after the upload's transaction commits, with the `processing.connection`, `queue`, `tries`, `backoff`, `timeout` and `sync` config options.
- The `status`, `processing`, `metadata` and `original_id` columns, through the new `2026_11_27_000001_add_processing_to_uploads_table.php` migration, the `Upload::STATUS_*` constants and the `original` relation.
- The `UploadProcessed` and `UploadProcessingFailed` events.
- The `uploader:process` command, which lists, or with `--apply` queues again, pending and failed uploads and those left `processing` by a worker that died.
- The `thumbnail`, `max_pixels` and `ffmpeg` config options. `max_pixels` also limits the frames of processed videos.

### Changed

- Behavior change from 13.1.x: deleting an upload deletes its file, and its thumbnail's, once the row is deleted and the transaction commits (`deleted` instead of `deleting`). A deletion that rolls back keeps the files.
- Behavior change from 13.1.x: an upload stored inside a transaction that rolls back has its files deleted, and a record that cannot be saved leaves no file or thumbnail behind.
- Behavior change from 13.1.x: an image with more pixels than `max_pixels` (50 megapixels) is rejected with `InvalidArgumentException` before it is decoded for a thumbnail, and so is an image whose size cannot be read (such an image used to fail later with Intervention's `ImageDecoderException`). Set it to `null` to disable the limit.
- The package requires `illuminate/bus`, `illuminate/console` and `illuminate/queue`.

## 13.1.0 - 2026-11-06

### Changed

- Thumbnails are generated with Intervention Image 4 (`intervention/image` `^4.0`) instead of 2, the same major Laravel 13's image component uses. Applications that use Intervention Image 2 themselves can no longer install this release next to it; see the upgrade guide.
- The thumbnail driver follows Laravel's `images.default` setting (`IMAGE_DRIVER`): `imagick` uses Imagick, anything else GD. Intervention Image 2's `config/image.php` is no longer read.
- An image the driver cannot read throws `Intervention\Image\Exceptions\ImageDecoderException` instead of `Intervention\Image\Exception\NotReadableException`.
- Lines `6.x`–`12.x` keep Intervention Image 2.

## 13.0.0 - 2026-10-29

`13.x` supports Laravel 13 on PHP 8.3, 8.4 and 8.5.

### Compatibility

- Laravel 13.0+ on PHP 8.3, 8.4 or 8.5. PHP 8.2 is no longer supported on this line.
- Requires `pharaonic/laravel-readable` `^13.0`.
- The same API, configuration, route, migrations and behavior as 12.0.0, including the deprecated `Pharaonic.uploader` key.
- Thumbnails still use Intervention Image 2 and its `image` configuration. Laravel 13 binds `image` to its own image manager, so the package creates the Intervention manager itself instead of using the `Image` facade.

## 12.0.0 - Unreleased

`12.x` supports Laravel 12 on PHP 8.2, 8.3, 8.4 and 8.5.

### Compatibility

- Laravel 12.0+ on PHP 8.2, 8.3, 8.4 or 8.5.
- Requires `pharaonic/laravel-readable` `^12.0`.
- The same API, configuration, route, migrations and behavior as 11.0.0, including the deprecated `Pharaonic.uploader` key.
- `temporaryUrl()` on a `local` disk that Laravel serves (`'serve' => true`, the Laravel 12 default) returns the framework's signed URL instead of throwing; `url()` still uses the package file route for the `local` disk.

## 11.0.0 - Unreleased

`11.x` supports Laravel 11 on PHP 8.2, 8.3 and 8.4.

### Compatibility

- Laravel 11.0+ on PHP 8.2, 8.3 or 8.4. PHP 8.1 is no longer supported on this line.
- Requires `pharaonic/laravel-readable` `^11.0`.
- The same API, configuration, route, migrations and behavior as 10.0.0, including the deprecated `Pharaonic.uploader` key.

## 10.0.0 - Unreleased

`10.x` supports Laravel 10 on PHP 8.1, 8.2 and 8.3.

### Compatibility

- Laravel 10.0+ on PHP 8.1, 8.2 or 8.3. PHP 8.0 is no longer supported on this line.
- Requires `pharaonic/laravel-readable` `^10.0`.
- The same API, configuration, route, migrations and behavior as 9.0.0, including the deprecated `Pharaonic.uploader` key.

## 9.0.0 - 2026-10-28

`9.x` supports Laravel 9 on PHP 8.0, 8.1 and 8.2.

### Compatibility

- Laravel 9.33+ on PHP 8.0, 8.1 or 8.2. `pharaonic/laravel-readable` 9.x needs Laravel 9.33, the first 9.x release that requires a Carbon release working on PHP 8.2.
- Requires `pharaonic/laravel-readable` `^9.0`.
- The same API, configuration, route, migrations and behavior as 8.0.0, including the deprecated `Pharaonic.uploader` key.

## 8.0.0 - 2026-10-28

`8.x` supports Laravel 8 on PHP 8.0 and 8.1.

### Compatibility

- Laravel 8.75+ on PHP 8.0 or 8.1.
- Requires `pharaonic/laravel-readable` `^8.0`.
- The same API, configuration, route, migrations and behavior as 7.0.0, including the deprecated `Pharaonic.uploader` key.

## 7.0.0 - 2026-10-28

`7.x` supports Laravel 7 on PHP 8.0.

### Compatibility

- Laravel 7.30+ on PHP 8.0.
- Requires `pharaonic/laravel-readable` `^7.0`.
- The same API, configuration, route, migrations and behavior as 6.0.0, including the deprecated `Pharaonic.uploader` key.

## 6.1.0 - 2026-10-28

### Changed

- Behavior change from 6.0.x: a thumbnail's `name` puts `-thumbnail` before the extension and ends with the thumbnail's own extension (`photo-thumbnail.jpg` instead of `photo.jpg-thumbnail`), so the file route's `Content-Disposition` filename keeps a usable extension. Thumbnails stored before keep their name.

## 6.0.0 - 2026-10-28

The first release of the per-Laravel-major lines. `6.x` supports Laravel 6 on PHP 8.0.

### Added

- Support for Laravel 6, 7 and 8 again, on PHP 8.0, through the `6.x`, `7.x` and `8.x` lines.
- Publish tags per resource: `uploader-config`, `pharaonic-config`, `uploader-migrations` and `pharaonic-migrations`. `pharaonic` and `laravel-uploader` still publish both.
- `X-Content-Type-Options: nosniff` and a `Content-Disposition` header on files served by the file route.
- Feature and unit test suites, PHPStan, Laravel Pint, GitHub community files, Dependabot and a CI matrix.

### Changed

- The file route serves types a browser can run script from (SVG, HTML, XML, JavaScript, and any type not known to be safe) as `attachment`. Images, audio, video, PDF and plain text stay `inline`.
- The file route no longer runs the `web` middleware group, so it starts no session and sets no cookies. Its name (`uploader.file`) and URI (`/file/{hash}`) are unchanged.
- The configuration is merged under `pharaonic.uploader` and published to `config/pharaonic/uploader.php`.
- A thumbnail is generated only for raster images; the `thumbnail` option is ignored for SVG files.
- Temporary thumbnail files are written to the system temporary directory instead of `storage/app/public/pharaonic-thumbs`.
- `upload()` with a file path stores the file name with its extension (`report.txt`, not `report`).
- The `disk` option defaults to `FILESYSTEM_DISK`, then `FILESYSTEM_DRIVER` (Laravel 6–8), then `local`.
- The package requires the `illuminate/*` components it uses instead of `laravel/framework`, and `pharaonic/laravel-readable` `^6.0`.
- The migration class is named (`CreateUploadsTable`) so it runs on Laravel 6–8. Its file name and schema are unchanged.
- A new migration makes `uploads.hash` unique instead of only indexed. Run `php artisan migrate`; it fails only if the table already holds duplicate hashes.
- Exceptions are SPL subclasses of `Exception`: `InvalidArgumentException` for a missing path or thumbnail size, `LogicException` for visibility on a local disk, `RuntimeException` for a disk without temporary URLs. Existing `catch (\Exception)` blocks still catch them.

### Deprecated

- The `Pharaonic.uploader` configuration key and `config/Pharaonic/uploader.php`. A file published there by 4.x is still applied, and `config('Pharaonic.uploader')` still returns the options. `config/pharaonic/uploader.php` takes precedence when both exist.

### Removed

- `Pharaonic\Laravel\Uploader\Traits\Urls` and `Traits\Visibility`. The `Upload` model uses `Concerns\HasUrls` and `Concerns\HasVisibility` instead; a model of your own that used the old traits must switch to the new names.

### Fixed

- Stored paths use `/` on Windows, so S3 keys and saved paths no longer contain backslashes.
- A thumbnail without a width or height is rejected before the original file is stored.
- When the image driver cannot read an image, the original file is deleted from the disk instead of being left there without a record.
- A file deleted from the disk returns 404 from the file route instead of an empty response.
- The `Content-Disposition` file name of temporary URLs is escaped.
- `temporaryUrl()` declares its nullable `$expire` explicitly, so PHP 8.4 reports no deprecation.
