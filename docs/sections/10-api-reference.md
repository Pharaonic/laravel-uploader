## API Reference

### Helpers

| Function | Description | Returns |
| --- | --- | --- |
| `upload(UploadedFile\|string $file, array $options = [])` | Store an uploaded file, or a file from a path, and save its record. | `Upload` |
| `uploaded(string $hash)` | Find an upload by hash; throws `ModelNotFoundException`. | `Upload` |

Both helpers are declared only when no function with the same name exists.

### Uploader facade

`Pharaonic\Laravel\Uploader\Facades\Uploader`, bound as `pharaonic.uploader`.

| Method | Description | Returns |
| --- | --- | --- |
| `upload(UploadedFile\|string $file, array $options = [])` | Same as the `upload()` helper. | `Upload` |
| `options()` | The resolved configuration options. | `array` |
| `route()` | The file route's URI and controller, as read from the configuration. | `Router` |
| `withoutEvents(callable $callback)` | Run the callback without dispatching the package's events; returns its result. | `mixed` |

The same instance is injected when a class type-hints `Pharaonic\Laravel\Uploader\Classes\Uploader`. Its options are read from the configuration on every call.

### Upload model

`Pharaonic\Laravel\Uploader\Models\Upload`, stored in the `uploads` table.

| Method | Description | Returns |
| --- | --- | --- |
| `url()` | URL for the file's disk and visibility. | `string` |
| `temporaryUrl(?int $expire = null)` | Temporary URL valid for `$expire` minutes, or the configured `expire`; throws `RuntimeException` on disks without temporary URLs. | `string` |
| `size(bool $decimal = true)` | Readable size such as "1.2 MB"; `false` uses binary units (KiB, MiB). | `string\|null` |
| `info(string $target = 'url', bool $isTemporary = false, ?int $expire = null)` | The URL for `url`, otherwise an array of file details. | `string\|array` |
| `visibility(string $visibility)` | Set the visibility; apply it with `save()`. Throws `LogicException` on local disks. | `static` |
| `public()` / `private()` | Shortcuts for `visibility('public')` and `visibility('private')`. | `static` |
| `thumbnail()` | Relation to the thumbnail upload. | `HasOne` |
| `original()` | Relation to the original kept by `preserveOriginal()`. | `HasOne` |

| Property | Type | Description |
| --- | --- | --- |
| `id` | `int` | Primary key. |
| `hash` | `string` | Random 67-character identifier, used in URLs. |
| `name` | `string` | Original file name. |
| `path` | `string` | Path on the disk. |
| `size` | `int` | Size in bytes. |
| `extension` | `string` | Extension detected from the file contents. |
| `mime` | `string` | MIME type detected from the file contents. |
| `disk` | `string` | Disk name. |
| `visibility` | `string\|null` | `public` or `private`; `null` on local disks. |
| `thumbnail_id` | `int\|null` | ID of the thumbnail upload. |
| `thumbnail` | `Upload\|null` | The thumbnail upload. |
| `original_id` | `int\|null` | ID of the original kept by `preserveOriginal()`. |
| `original` | `Upload\|null` | The original upload. |
| `status` | `string\|null` | Processing status: `null`, `pending`, `processing`, `completed`, `failed` or `skipped`. |
| `processing` | `array\|null` | The requested processing (`type`, `options`), and `error` after a failure. |
| `metadata` | `array\|null` | Image `width`/`height`, or FFprobe's `duration`, `width`, `height`, `video_codec`, `audio_codec`, `bitrate`, `frame_rate`, `sample_rate`, `channels`. |
| `url` | `string` | Same as `url()`. |
| `temporary_url` | `string` | Same as `temporaryUrl()`. |
| `created_at` / `updated_at` | `Carbon` | Timestamps. |

### Upload options

| Option | Description |
| --- | --- |
| `disk` | Disk name; default from the config. |
| `path` | Directory under the base path. |
| `visibility` | `public` or `private` on disks that are not local. |
| `thumbnail` | `['width' => ?, 'height' => ?, 'ratio' => ?]`, see [Thumbnails](#thumbnails). |
| `processing` | An `Image`, `Video` or `Audio` object, see [Image Processing](#image-processing) and [Video & Audio](#video-and-audio). It cannot be combined with `thumbnail`. |

### Processing

| Class | Description |
| --- | --- |
| `Pharaonic\Laravel\Uploader\Processing\Image` | Image options: `make()`, `resize()`, `compress()`, `convert()`, `thumbnail()`, `withoutThumbnail()`, `preserveOriginal()`, `edits()`, `toArray()`. |
| `Pharaonic\Laravel\Uploader\Processing\Video` | Video options: `make()`, `fromArray()`, `thumbnail()`, `withoutThumbnail()`, `resize()`, `compress()`, `codec()`, `convert()`, `bitrate()`, `frameRate()`, `mute()`, `preserveOriginal()`, `synchronous()`, `edits()`, `processes()`, `validate()`, `toArray()`. |
| `Pharaonic\Laravel\Uploader\Processing\Audio` | Audio options: `make()`, `fromArray()`, `convert()`, `bitrate()`, `sampleRate()`, `channels()`, `preserveOriginal()`, `synchronous()`, `processes()`, `validate()`, `toArray()`. |
| `Pharaonic\Laravel\Uploader\Jobs\ProcessUpload` | The queued job; `public int $uploadId`. |
| `Pharaonic\Laravel\Uploader\Events\UploadProcessed` | `public Upload $upload`. |
| `Pharaonic\Laravel\Uploader\Events\UploadProcessingFailed` | `public Upload $upload`, `public string $message`. |
| `Pharaonic\Laravel\Uploader\Exceptions\ProcessingUnavailableException` | `RuntimeException`: FFmpeg, FFprobe or an encoder is missing, or the image driver cannot process the format. |

Every option object is immutable: each method returns a new instance. Invalid values throw `InvalidArgumentException`.

### Artisan command

| Command | Description |
| --- | --- |
| `uploader:process {--status=pending,failed,processing} {--apply}` | List, or with `--apply` queue again, the uploads whose processing is pending, failed, or left `processing` by a worker that died. |

### Concerns

The model's URL and visibility methods come from two traits you can reuse on a model with the same columns:

| Trait | Methods |
| --- | --- |
| `Pharaonic\Laravel\Uploader\Concerns\HasUrls` | `url()`, `temporaryUrl()`, `url` and `temporary_url` attributes |
| `Pharaonic\Laravel\Uploader\Concerns\HasVisibility` | `visibility()`, `public()`, `private()` |

### Publish tags

| Tag | Publishes |
| --- | --- |
| `uploader-config`, `pharaonic-config` | `config/pharaonic/uploader.php` |
| `uploader-migrations`, `pharaonic-migrations` | The `create_uploads_table`, `make_uploads_hash_unique` and `add_processing_to_uploads_table` migrations |
| `laravel-uploader`, `pharaonic` | Both |
