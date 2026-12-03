---
name: uploader-development
description: Storing, serving and processing uploaded files with pharaonic/laravel-uploader (upload() and uploaded() helpers, the Upload model, disks, hashed URLs, temporary URLs, S3 visibility, thumbnails, Image processing, Video and Audio processing with FFmpeg on the queue, statuses, events and the uploader:process command). Use when storing a file from a request or a path, showing or linking a stored file, resizing or converting images, transcoding video or audio, or testing code that uploads files.
---

# Laravel Uploader Development

## When to use this skill

Use this skill when you store a file a user sends (an avatar, a document, a video), link to a stored file from a view or an API, change who can read a file on S3, resize or convert images, transcode video or audio, react to processing results, or write tests for that code.

## Setup

The package is auto-discovered and loads its migrations, so `php artisan migrate` creates the `uploads` table. Publish the configuration only to change a default:

```bash
php artisan vendor:publish --tag=uploader-config   # config/pharaonic/uploader.php
php artisan vendor:publish --tag=uploader-migrations
php artisan vendor:publish --tag=uploader-translations  # lang/vendor/uploader (English and Arabic)
```

```php
'disk' => env('FILESYSTEM_DISK', env('FILESYSTEM_DRIVER', 'local')),
'events' => true,           // false: no UploadProcessed or UploadProcessingFailed
'path' => '/',              // base directory on the disk
'expire' => 30,             // temporary URL lifetime, in minutes
'visibility' => 'private',  // new files on disks that are not local
'extensional' => true,      // /file/{hash}.pdf for local files
'controller' => \Pharaonic\Laravel\Uploader\Http\Controllers\UploadController::class,
'uri' => '/file',
'thumbnail' => ['width' => 400, 'height' => null, 'ratio' => true],
'max_pixels' => 50000000,   // larger images and video frames are rejected; null disables
'ffmpeg' => ['binary' => 'ffmpeg', 'ffprobe' => 'ffprobe', 'timeout' => 3600, 'threads' => 0],
'processing' => ['sync' => false, 'connection' => null, 'queue' => null, 'tries' => 3, 'backoff' => 60, 'timeout' => 3600],
```

Files are stored at `{path}/{upload path option}/{Y-m-d}/{hash}.{extension}`. Thumbnails and image processing need the GD or Imagick extension (GD by default; the Thumbnails page of the package docs says how to pick Imagick on your Laravel version), video and audio processing need the FFmpeg and FFprobe binaries and a queue worker, and S3 needs `league/flysystem-aws-s3-v3`.

## Features

### Store a file

`upload(UploadedFile|string $file, array $options = [])` (or `Uploader::upload()` from `Pharaonic\Laravel\Uploader\Facades\Uploader`) stores the file and returns the saved `Pharaonic\Laravel\Uploader\Models\Upload`. A string is the path of a file on the server, which stays where it is; a missing path throws `InvalidArgumentException`.

```php
$request->validate(['document' => 'required|file|max:10240']);

$upload = upload($request->file('document'), [
    'disk' => 's3',            // any disk from config/filesystems.php
    'path' => 'invoices/2026', // under the configured base path
    'visibility' => 'private', // ignored on local disks
]);

$order->update(['invoice' => $upload->hash]);
```

Options: `disk`, `path`, `visibility`, `thumbnail` (`['width' => ?, 'height' => ?, 'ratio' => ?]`) and `processing` (an `Image`, `Video` or `Audio`). `thumbnail` and `processing` cannot be combined.

### Find, link and delete

```php
$upload = uploaded($order->invoice); // ModelNotFoundException (404) for an unknown hash

$upload->url;              // same as url()
$upload->temporaryUrl(5);  // signed for 5 minutes; RuntimeException on disks without temporary URLs
$upload->temporary_url;    // configured `expire`
$upload->size();           // "1.2 MB"; size(false) uses KiB, MiB
$upload->info();           // the URL
$upload->load('thumbnail')->info('details'); // id, name, extension, mime, size, url, content (SVG only), thumbnail
$upload->info('url', true, 10);              // a temporary URL for 10 minutes

$upload->delete();         // deletes the file, its thumbnail and its kept original after the deletion commits
```

`url` is the package file route (`route('uploader.file', $hash)`, `GET /file/{hash}`) for the disk named `local`, a temporary URL for a private file on S3, and `Storage::disk($disk)->url($path)` otherwise. The route streams local files without session or cookies, sends `nosniff`, and serves SVG, HTML, XML and JavaScript as attachments.

Relate your models to uploads through the hash:

```php
public function avatarUpload()
{
    return $this->belongsTo(Upload::class, 'avatar', 'hash');
}
```

### Visibility on S3

```php
$upload->public()->save();
$upload->private()->save();
$upload->visibility('public')->save(); // the stored object changes on save
```

These throw `LogicException` on disks that use the local driver, whose files have a `null` visibility.

### Thumbnails

```php
$upload = upload($request->file('photo'), ['thumbnail' => ['width' => 300, 'ratio' => true]]);

$upload->thumbnail->url;  // its own Upload, linked by thumbnail_id
$upload->thumbnail->name; // "photo-thumbnail.jpg"
```

With `ratio`, the thumbnail is scaled to `width` (or `height`); without it, it is resized to exactly `width` × `height`. A `thumbnail` option without a size throws `InvalidArgumentException`. Only `image/*` files other than SVG get one; others ignore the option.

### Image processing

`Pharaonic\Laravel\Uploader\Processing\Image` runs during the upload, before anything is stored. Each method returns a new instance.

```php
use Pharaonic\Laravel\Uploader\Processing\Image;

$upload = upload($request->file('photo'), [
    'processing' => Image::make()
        ->resize(maxWidth: 1920, maxHeight: null, upscale: false) // keeps the ratio
        ->compress(80)                                              // quality 1-100
        ->convert('webp')                                           // jpg, png, gif, webp, avif
        ->thumbnail()                                               // config size, or thumbnail(300, null, true)
        ->preserveOriginal(),                                       // $upload->original
]);

$upload->mime;     // "image/webp"
$upload->metadata; // ['width' => 1920, 'height' => 1280]
$upload->status;   // "completed"; null when nothing was re-encoded
```

`Image::make()` alone processes nothing and makes no thumbnail. An animated GIF, WebP or PNG is stored unchanged with `status` `skipped`. `withoutThumbnail()` removes a requested thumbnail.

### Video and audio processing

`Pharaonic\Laravel\Uploader\Processing\Video` and `Audio` store the original at once with `status` `pending`, then a `ProcessUpload` job runs FFmpeg after the transaction commits.

```php
use Pharaonic\Laravel\Uploader\Processing\Audio;
use Pharaonic\Laravel\Uploader\Processing\Video;

upload($request->file('intro'), [
    'processing' => Video::make()
        ->resize(maxWidth: 1280)   // never enlarges
        ->compress(crf: 23)        // or bitrate(2500), not both
        ->codec('h264')            // h264, h265, vp9, av1
        ->convert('mp4')           // mp4, mov, mkv, webm
        ->frameRate(30)
        ->thumbnail(at: 3)         // JPEG at 3 s, config width
        ->preserveOriginal(),
]);

upload($request->file('episode'), [
    'processing' => Audio::make()->convert('mp3')->bitrate(128)->sampleRate(44100)->channels(2),
]);
```

Other methods: `Video::mute()`, `withoutThumbnail()`, and `synchronous()` on both (process during the request; on failure the upload is deleted and the exception thrown). `Video` applies to `video/*` files, `Audio` to `audio/*` and `video/*`.

`status` moves `pending` → `processing` → `completed` (or `failed`, with `processing['error']`). The constants are `Upload::STATUS_PENDING`, `STATUS_PROCESSING`, `STATUS_COMPLETED`, `STATUS_FAILED` and `STATUS_SKIPPED`. The upload keeps its `id` and `hash`; `path`, `extension`, `mime`, `size`, `name` and `metadata` switch to the result in one step, so `url` serves the original until then.

```php
use Pharaonic\Laravel\Uploader\Events\UploadProcessed;
use Pharaonic\Laravel\Uploader\Events\UploadProcessingFailed;

Event::listen(UploadProcessed::class, fn (UploadProcessed $event) => $event->upload->url);
Event::listen(UploadProcessingFailed::class, fn (UploadProcessingFailed $event) => logger($event->message));
```

Both events are dispatched once the outermost transaction commits, and not when it rolls back. `Uploader::withoutEvents(fn () => upload($file, ['processing' => Video::make()]))` returns the callback's result and dispatches neither event for the work done inside, including the queued processing of an upload made there; scopes nest. The `events` option turns them off everywhere.

```bash
php artisan queue:work --queue=media --timeout=3600
php artisan uploader:process                     # list pending, failed and abandoned uploads
php artisan uploader:process --status=failed --apply
```

## Pitfalls

- Validate size and type before `upload()`; the package stores any file it is given.
- Store the `hash`, never the `path` or a URL: paths change when a video is processed, and private S3 URLs expire.
- Never delete files with `Storage`; delete the `Upload` model so the thumbnail and the kept original go too, after the deletion commits. An upload inside a transaction that rolls back has its files deleted.
- The extension and MIME type come from the file contents, not the client name; the client name is kept in `name`.
- Local files are reachable by anyone with the URL (the hash is the only secret). Use a private S3 disk with temporary URLs, or set the `controller` option to an invokable controller that adds middleware, for files that need access control.
- `info('details')` returns SVG contents; inline SVG only from trusted sources.
- Asking for `Video` or `Audio` processing without FFmpeg or FFprobe, or with an encoder the build lacks, throws `ProcessingUnavailableException` before anything is stored. Uploads without processing never need FFmpeg.
- Images over `max_pixels`, or whose size cannot be read, throw `InvalidArgumentException` before they are stored.
- Exception messages and `uploader:process` output are translated (`uploader::messages.*`, English and Arabic) and follow the application locale; match on exception classes, not on message text.
- Changing `uri` or `controller` needs `php artisan route:clear` after `route:cache`, and changes every local file URL already shared.

## Testing

```php
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Pharaonic\Laravel\Uploader\Jobs\ProcessUpload;
use Pharaonic\Laravel\Uploader\Models\Upload;

test('the avatar is stored with a thumbnail', function () {
    Storage::fake('local'); // or the disk your code passes

    $this->actingAs($user)->post('/avatar', ['avatar' => UploadedFile::fake()->image('me.jpg', 400, 400)]);

    $upload = uploaded($user->fresh()->avatar);
    Storage::disk('local')->assertExists($upload->path);
    expect($upload->thumbnail)->toBeInstanceOf(Upload::class);
});

test('the video is queued', function () {
    Queue::fake();
    // ... post a real video file ...
    Queue::assertPushed(ProcessUpload::class);
});
```

- `UploadedFile::fake()->image()` needs GD; thumbnails and image processing do too.
- `UploadedFile::fake()->create('clip.mp4')` has no real streams: video and audio processing need a real file and FFmpeg, so skip those tests when FFmpeg is missing, or fake the queue and assert the job.
- Set `config(['pharaonic.uploader.processing.sync' => true])` to run media processing inside the test.
- The `ProcessUpload` job is dispatched, and a deleted upload's files removed, only when the outermost transaction commits. `RefreshDatabase` on in-memory SQLite opens no transaction, so they run at once. On MySQL or PostgreSQL it wraps each test in a transaction that never commits, and so does `DatabaseTransactions`: nothing is queued and no file is deleted. Use `DatabaseMigrations` (or in-memory SQLite) for those tests, or `processing.sync`.
