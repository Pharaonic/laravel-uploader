## Configuration

Publish the file with `php artisan vendor:publish --tag=uploader-config` and edit `config/pharaonic/uploader.php`. Every option has a default, so you only need the ones you change.

```php title="config/pharaonic/uploader.php"
return [
    'disk' => env('FILESYSTEM_DISK', env('FILESYSTEM_DRIVER', 'local')),
    'events' => true,
    'path' => '/',
    'expire' => 30,
    'visibility' => 'private',
    'extensional' => true,
    'controller' => \Pharaonic\Laravel\Uploader\Http\Controllers\UploadController::class,
    'uri' => '/file',
    'thumbnail' => ['width' => 400, 'height' => null, 'ratio' => true],
    'max_pixels' => 50000000,
    'ffmpeg' => [
        'binary' => env('FFMPEG_BINARY', 'ffmpeg'),
        'ffprobe' => env('FFPROBE_BINARY', 'ffprobe'),
        'timeout' => 3600,
        'threads' => 0,
    ],
    'processing' => [
        'sync' => false,
        'connection' => null,
        'queue' => null,
        'tries' => 3,
        'backoff' => 60,
        'timeout' => 3600,
    ],
];
```

| Option | Default | Description |
| --- | --- | --- |
| `disk` | `FILESYSTEM_DISK`, then `FILESYSTEM_DRIVER`, then `local` | Disk used when an upload has no `disk` option. |
| `events` | `true` | Dispatch the package's events (`UploadProcessed`, `UploadProcessingFailed`). |
| `path` | `/` | Base directory for every upload on the disk. |
| `expire` | `30` | Lifetime of temporary URLs, in minutes. |
| `visibility` | `private` | Visibility of new files on disks that are not local (S3). |
| `extensional` | `true` | Add the file extension to local file URLs (`/file/{hash}.pdf`). |
| `controller` | `UploadController::class` | Invokable controller of the file route. |
| `uri` | `/file` | URI prefix of the file route; the hash follows it. |
| `thumbnail` | 400 px wide, with the ratio | Thumbnail size of `Image` processing without its own `thumbnail()` size, and the width of video thumbnails. |
| `max_pixels` | `50000000` | Largest image or video frame (width × height) decoded for a thumbnail or processing; larger ones, and images whose size cannot be read, are rejected. `null` disables it. |
| `ffmpeg.binary` / `ffmpeg.ffprobe` | `ffmpeg` / `ffprobe` | Names searched on `PATH`, or absolute paths. Needed only for video and audio processing. |
| `ffmpeg.timeout` | `3600` | Seconds one FFmpeg or FFprobe command may run. |
| `ffmpeg.threads` | `0` | FFmpeg threads; `0` lets FFmpeg decide. |
| `processing.sync` | `false` | Process video and audio during the upload instead of on the queue. |
| `processing.connection` / `processing.queue` | `null` | Queue connection and name of the `ProcessUpload` job; `null` uses the defaults. |
| `processing.tries` / `processing.backoff` / `processing.timeout` | `3` / `60` / `3600` | Attempts, seconds between them, and seconds one attempt may run. |

Options are read from the configuration on every call, so a value changed at runtime (per tenant, for example) applies to the next upload.

### Where files are stored

Each file is stored at the base `path`, then the upload's own `path` option, then the upload date, then the hash and extension:

```text no-copy no-line-numbers
uploads/avatars/2026-10-28/{hash}.jpg
```

:::warning Route changes
`uri` and `controller` are read when the routes load. If you change them after caching routes, run `php artisan route:clear`. Changing `uri` changes the URL of every local file already shared.
:::
