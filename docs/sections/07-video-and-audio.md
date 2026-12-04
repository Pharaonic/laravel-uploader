## Video & Audio

Pass a `Video` or `Audio` object as the `processing` option to transcode a file with FFmpeg after it is stored. Processing runs on your queue by default, so the upload returns at once with the original file.

```php
use Pharaonic\Laravel\Uploader\Processing\Video;

$upload = upload($request->file('intro'), [
    'processing' => Video::make()->resize(maxWidth: 1280)->compress(crf: 23)->thumbnail(at: 3),
]);

$upload->status;   // "pending"
$upload->metadata; // ['duration' => 12.5, 'width' => 1920, 'height' => 1080, 'video_codec' => 'h264', ...]
```

### Requirements

FFmpeg and FFprobe are optional. Without them, ordinary uploads work as usual, and an upload that asks for video or audio processing throws `ProcessingUnavailableException` before anything is stored. Uploads without processing never need them.

```bash title="Terminal" no-line-numbers
sudo apt install ffmpeg     # Debian / Ubuntu
brew install ffmpeg         # macOS
```

The package looks for `ffmpeg` and `ffprobe` on `PATH`. Set `FFMPEG_BINARY` and `FFPROBE_BINARY`, or the `ffmpeg` config option, to use other paths. The encoders you ask for must be built in: `libx264` (H.264), `libx265` (H.265), `libvpx-vp9` (VP9), `libsvtav1` or `libaom-av1` (AV1), `aac`, `libopus`, `libmp3lame`, `libvorbis`, `flac` and `mjpeg` for thumbnails. A missing encoder throws `ProcessingUnavailableException`.

### Video options

| Method | Description |
| --- | --- |
| `thumbnail(?float $at = null, ?int $width = null)` | Extract a JPEG thumbnail at `$at` seconds (default 1 second, or the middle of a shorter video), `$width` wide (default: the config thumbnail width). A time past the end uses the last frame. |
| `withoutThumbnail()` | No thumbnail (the default). |
| `resize(?int $maxWidth = null, ?int $maxHeight = null)` | Fit inside the bounds, keeping the aspect ratio, never enlarging. |
| `compress(int $crf)` | Constant rate factor: lower is better quality. H.264 and H.265 take 0–51, VP9 and AV1 0–63. |
| `codec(string $codec)` | `h264`, `h265`, `vp9` or `av1`. |
| `convert(string $format)` | `mp4`, `mov`, `mkv` or `webm`. |
| `bitrate(int $kilobits)` | Target video bitrate. It cannot be combined with `compress()`. |
| `frameRate(float $fps)` | Frames per second, 1–240. |
| `mute(bool $mute = true)` | Remove the audio track. |
| `preserveOriginal(bool $preserve = true)` | Keep the original as its own upload (`$upload->original`). |
| `synchronous(?bool $synchronous = true)` | Process during the upload instead of on the queue. |

Containers take these codecs: `mp4` H.264, H.265 or AV1; `mov` H.264 or H.265; `mkv` all four; `webm` VP9 or AV1. A conflicting combination throws `InvalidArgumentException` before the upload is stored. Without `convert()`, an MP4, MOV, MKV or WebM keeps its container and anything else becomes MP4. Without `codec()`, WebM uses VP9 and the others H.264. Audio is re-encoded as AAC (Opus in WebM).

Only `thumbnail()` keeps the video itself unchanged: the processed upload gets a thumbnail and nothing else. The thumbnail is stored under the upload's `path` option, like the video.

### Audio options

| Method | Description |
| --- | --- |
| `convert(string $format)` | `mp3`, `aac`, `m4a`, `ogg` (Vorbis), `opus`, `wav` or `flac`. |
| `bitrate(int $kilobits)` | 8–512 kbit/s. WAV and FLAC are lossless and take none. |
| `sampleRate(int $hertz)` | One of 8000, 11025, 12000, 16000, 22050, 24000, 32000, 44100, 48000, 88200 or 96000 (Opus: 8000, 12000, 16000, 24000 or 48000). |
| `channels(int $channels)` | 1–8; MP3 takes at most 2. |
| `preserveOriginal(bool $preserve = true)` | Keep the original as its own upload. |
| `synchronous(?bool $synchronous = true)` | Process during the upload instead of on the queue. |

Without `convert()`, the file keeps its format when it is one of the formats above.

```php
use Pharaonic\Laravel\Uploader\Processing\Audio;

upload($request->file('episode'), [
    'processing' => Audio::make()->convert('mp3')->bitrate(128)->sampleRate(44100)->channels(2),
]);
```

A video with a stream, cover art included, whose frames have more pixels than `max_pixels` (default 50 megapixels), or whose frame size cannot be read, throws `InvalidArgumentException` before it is stored. The job checks it again before running FFmpeg, and FFmpeg and FFprobe get the same limit (`-max_pixels`), so their decoders refuse larger frames too. Such an upload fails at once instead of being retried.

`Video` applies only to `video/*` files and `Audio` to `audio/*` and `video/*` files. A file without a video (or audio) stream, or one FFprobe cannot read, throws `InvalidArgumentException` before it is stored.

### Status

The `status` column tells where processing stands. It is independent of anything else that uses the upload.

| `status` | Meaning |
| --- | --- |
| `null` | No processing was requested. |
| `pending` | Waiting for a queue worker. The stored file is the original. |
| `processing` | A worker is running FFmpeg. The stored file is still the original. |
| `completed` | The stored file is the processed one. |
| `failed` | Processing failed for good; `processing['error']` says why. The stored file is still the original. |
| `skipped` | Processing was not applied, such as resizing an animated image. |

The upload keeps its `id` and `hash` through processing, so links made earlier keep working. When the result is ready, `path`, `extension`, `mime`, `size`, `name` and `metadata` switch to the processed file in one step. Until then `url` serves the original, and a half-written result is never exposed. The original file is deleted once the swap commits, unless you preserve it.

The constants `Upload::STATUS_PENDING`, `STATUS_PROCESSING`, `STATUS_COMPLETED`, `STATUS_FAILED` and `STATUS_SKIPPED` hold these values.

### The queue

The `ProcessUpload` job is dispatched only after the transaction the upload ran in commits. If that transaction rolls back, nothing is queued and the stored file is deleted. Run a worker for the connection and queue you configure:

```bash title="Terminal" no-line-numbers
php artisan queue:work --queue=media --timeout=3600
```

```php title="config/pharaonic/uploader.php"
'processing' => [
    'sync' => false,      // true processes every upload during the request
    'connection' => null, // the default queue connection
    'queue' => 'media',
    'tries' => 3,
    'backoff' => 60,      // seconds between attempts
    'timeout' => 3600,    // seconds a job may run
],
```

The job carries only the upload id, and the options are stored on the upload, so retries are safe. A completed or deleted upload is left alone, and an upload deleted while it is being processed keeps nothing the job made. After a failed attempt that will be retried, the upload goes back to `pending`; after the last attempt it becomes `failed`. An upload left `processing` by a worker that died is taken for abandoned once it has not changed for longer than `processing.timeout` or `ffmpeg.timeout`, whichever is longer, plus a minute. A retry that finds it still `processing` is released back to the queue until then, and `uploader:process` queues it again.

With `synchronous()` or `sync`, processing runs before `upload()` returns. If it fails, the upload and its files are deleted and the exception is thrown.

:::warning Synchronous processing inside a transaction
Synchronous processing runs inside the caller's transaction when `upload()` is called in one, so the transaction stays open, with its row locks, for as long as FFmpeg runs. Other writes to the locked rows wait, and on MySQL they fail once `innodb_lock_wait_timeout` (50 seconds by default) passes. Keep video and audio on the queue, or upload before opening the transaction.
:::

If the queue refuses the job, the upload is marked `failed` and the exception is reported.

### Retrying

`uploader:process` queues processing again for `pending` and `failed` uploads, and for abandoned `processing` ones. It only lists them unless you pass `--apply`:

```bash title="Terminal" no-line-numbers
php artisan uploader:process                    # list what would be queued
php artisan uploader:process --apply            # queue pending, failed and abandoned uploads
php artisan uploader:process --status=failed --apply
```

### Events

| Event | When |
| --- | --- |
| `Pharaonic\Laravel\Uploader\Events\UploadProcessed` | Processing completed and its transaction committed. `$event->upload` already points to the processed file. |
| `Pharaonic\Laravel\Uploader\Events\UploadProcessingFailed` | Processing failed for good (its last attempt, a synchronous run, or a refused job). `$event->upload` and `$event->message`, which never contains local paths. |

```php title="app/Listeners/NotifyVideoReady.php"
use Pharaonic\Laravel\Uploader\Events\UploadProcessed;

public function handle(UploadProcessed $event): void
{
    $event->upload->url; // the processed video
}
```

Both events wait for the outermost database transaction to commit, also inside your own transaction, and are not dispatched when it rolls back.

#### Tests with RefreshDatabase

`RefreshDatabase` runs each test inside a transaction that it opens without Laravel's transaction events and never commits. The package does not count it: in a test, the events, the `ProcessUpload` job and file deletions happen right after work done outside the test's own transactions, and when the test's outermost `DB::transaction()` commits otherwise, so `Event::assertDispatched()` and `Storage::assertMissing()` see them.

```php title="tests/Feature/AttachmentTest.php"
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

class AttachmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_deleted_upload_loses_its_file(): void
    {
        Storage::fake('local');

        $upload = upload(UploadedFile::fake()->create('notes.txt', 10));
        $upload->delete();

        Storage::disk('local')->assertMissing($upload->path);
    }
}
```

#### Turning events off

Set the `events` option to `false` to dispatch none. To suppress them for one piece of work, wrap it in `Uploader::withoutEvents()`, which returns the callback's result:

```php
use Pharaonic\Laravel\Uploader\Facades\Uploader;
use Pharaonic\Laravel\Uploader\Processing\Video;

$upload = Uploader::withoutEvents(function () use ($request) {
    return upload($request->file('video'), ['processing' => Video::make()->compress()]);
});
```

The upload remembers it: its processing dispatches no event, even when it runs later on the queue. Scopes nest, end even when the callback throws, and do not affect Laravel's own events or other packages' events.

:::warning Security
FFmpeg runs without a shell, with argument arrays only. It reads uploads only through the `file` protocol and a fixed list of demuxers, so a crafted file cannot make it open playlists, network URLs or other local files. Commands stop after the `ffmpeg.timeout` seconds.
:::
