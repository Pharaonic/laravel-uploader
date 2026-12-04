<?php

declare(strict_types=1);

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Pharaonic\Laravel\Uploader\Events\UploadProcessed;
use Pharaonic\Laravel\Uploader\Events\UploadProcessingFailed;
use Pharaonic\Laravel\Uploader\Exceptions\ProcessingUnavailableException;
use Pharaonic\Laravel\Uploader\Facades\Uploader;
use Pharaonic\Laravel\Uploader\Jobs\ProcessUpload;
use Pharaonic\Laravel\Uploader\Models\Upload;
use Pharaonic\Laravel\Uploader\Processing\Audio;
use Pharaonic\Laravel\Uploader\Processing\Ffmpeg;
use Pharaonic\Laravel\Uploader\Processing\MediaProcessor;
use Pharaonic\Laravel\Uploader\Processing\Video;
use Pharaonic\Laravel\Uploader\Tests\TestCase;

function sampleVideo(TestCase $test, string $name = 'clip.mp4'): UploadedFile
{
    return $test->media($name, ['-shortest', '-c:v', 'libx264', '-pix_fmt', 'yuv420p', '-c:a', 'aac']);
}

function sampleAudio(TestCase $test, string $name = 'tone.mp3'): UploadedFile
{
    return $test->media($name, ['-c:a', 'libmp3lame'], false);
}

function runProcessUpload(Upload $upload): void
{
    (new ProcessUpload($upload->id))->handle();
}

beforeEach(function () {
    Storage::fake('local');
    Ffmpeg::flush();
});

test('missing ffmpeg raises a clear error and stores nothing', function () {
    config(['pharaonic.uploader.ffmpeg.binary' => '/nonexistent/ffmpeg']);
    $file = $this->realFile('clip.mp4', "\0\0\0\x18ftypmp42\0\0\0\0mp42isom");

    try {
        Uploader::upload($file, ['processing' => Video::make()->compress(23)]);
        $this->fail('Processing should be unavailable.');
    } catch (ProcessingUnavailableException $e) {
        $this->assertStringContainsString('FFmpeg', $e->getMessage());
        $this->assertStringContainsString('/nonexistent/ffmpeg', $e->getMessage());
    }

    $this->assertSame([], Storage::disk('local')->allFiles());
    $this->assertSame(0, Upload::query()->count());
});

test('media without processing needs no ffmpeg', function () {
    config(['pharaonic.uploader.ffmpeg.binary' => '/nonexistent/ffmpeg']);

    $upload = Uploader::upload($this->realFile('clip.mp4', "\0\0\0\x18ftypmp42\0\0\0\0mp42isom"), ['processing' => Video::make()]);

    $this->assertSame('video/mp4', $upload->mime);

    $this->assertNull($upload->status);
    Storage::disk('local')->assertExists($upload->path);
});

test('a video is stored pending and queued', function () {
    Queue::fake();

    $upload = Uploader::upload(sampleVideo($this), ['processing' => Video::make()->compress(crf: 30)]);

    $this->assertSame(Upload::STATUS_PENDING, $upload->status);
    $this->assertSame('video', $upload->processing['type'] ?? null);
    $this->assertSame(320, $upload->metadata['width'] ?? null);
    $this->assertSame(240, $upload->metadata['height'] ?? null);
    $this->assertEqualsWithDelta(2.0, $upload->metadata['duration'] ?? 0, 0.1);
    $this->assertSame('h264', $upload->metadata['video_codec'] ?? null);
    $this->assertSame('aac', $upload->metadata['audio_codec'] ?? null);
    Storage::disk('local')->assertExists($upload->path);

    Queue::assertPushed(ProcessUpload::class, fn (ProcessUpload $job) => $job->uploadId === $upload->id);
});

test('the job is queued only after the transaction commits', function () {
    Queue::fake();

    DB::transaction(function () {
        Uploader::upload(sampleVideo($this), ['processing' => Video::make()->compress(crf: 30)]);

        Queue::assertNothingPushed();
    });

    Queue::assertPushed(ProcessUpload::class, 1);
});

test('a rolled back upload queues nothing and deletes its file', function () {
    Queue::fake();

    try {
        DB::transaction(function () {
            Uploader::upload(sampleVideo($this), ['processing' => Video::make()->compress(crf: 30)]);

            throw new RuntimeException('boom');
        });
    } catch (RuntimeException $e) {
    }

    Queue::assertNothingPushed();
    $this->assertSame([], Storage::disk('local')->allFiles());
});

test('the job swaps in the processed video', function () {
    Queue::fake();
    Event::fake([UploadProcessed::class, UploadProcessingFailed::class]);

    $upload = Uploader::upload(sampleVideo($this), ['processing' => Video::make()->resize(maxWidth: 160)->compress(crf: 35)]);
    $originalPath = $upload->path;

    runProcessUpload($upload);
    $upload->refresh();

    $this->assertSame(Upload::STATUS_COMPLETED, $upload->status);
    $this->assertNotSame($originalPath, $upload->path);
    $this->assertSame('mp4', $upload->extension);
    $this->assertSame('video/mp4', $upload->mime);
    $this->assertSame(160, $upload->metadata['width'] ?? null);
    $this->assertSame(120, $upload->metadata['height'] ?? null);
    $this->assertSame(Storage::disk('local')->size($upload->path), $upload->size);
    $this->assertNull($upload->processing['error'] ?? null);
    Storage::disk('local')->assertMissing($originalPath);
    Storage::disk('local')->assertExists($upload->path);

    Event::assertDispatched(UploadProcessed::class, 1);
    Event::assertNotDispatched(UploadProcessingFailed::class);

    // A retried or duplicated job leaves a completed upload alone.
    runProcessUpload($upload);
    $this->assertSame($upload->path, $upload->fresh()->path ?? null);
    Event::assertDispatched(UploadProcessed::class, 1);
});

test('synchronous processing converts during the upload', function () {
    Queue::fake();

    $upload = Uploader::upload(sampleVideo($this), ['processing' => Video::make()->convert('webm')->compress(crf: 50)->resize(maxWidth: 64)->synchronous()]);

    Queue::assertNothingPushed();
    $this->assertSame(Upload::STATUS_COMPLETED, $upload->status);
    $this->assertSame('webm', $upload->extension);
    $this->assertSame('video/webm', $upload->mime);
    $this->assertSame('clip.webm', $upload->name);
    $this->assertSame('vp9', $upload->metadata['video_codec'] ?? null);
    $this->assertSame('opus', $upload->metadata['audio_codec'] ?? null);
    $this->assertSame(1, Upload::query()->count());

    // Links made with the old extension still reach the file.
    $this->get('/file/'.$upload->hash.'.mp4')->assertOk()->assertHeader('Content-Type', 'video/webm');
});

test('the sync config option processes during the upload', function () {
    config(['pharaonic.uploader.processing.sync' => true]);

    $upload = Uploader::upload(sampleVideo($this), ['processing' => Video::make()->mute()]);

    $this->assertSame(Upload::STATUS_COMPLETED, $upload->status);
    $this->assertArrayNotHasKey('audio_codec', $upload->metadata ?? []);
});

test('it preserves the original video', function () {
    $upload = Uploader::upload(sampleVideo($this), ['processing' => Video::make()->compress(crf: 40)->preserveOriginal()->synchronous()]);
    $original = $upload->original;

    $this->assertInstanceOf(Upload::class, $original);
    $this->assertSame('clip.mp4', $original->name);
    Storage::disk('local')->assertExists($original->path);
    Storage::disk('local')->assertExists($upload->path);

    $upload->delete();

    $this->assertSame([], Storage::disk('local')->allFiles());
    $this->assertSame(0, Upload::query()->count());
});

test('it extracts a thumbnail and clamps its time', function () {
    $upload = Uploader::upload(sampleVideo($this), ['processing' => Video::make()->thumbnail(at: 60)->synchronous()]);
    $thumbnail = $upload->thumbnail;

    $this->assertInstanceOf(Upload::class, $thumbnail);
    $this->assertSame('image/jpeg', $thumbnail->mime);
    $this->assertSame('clip-thumbnail.jpg', $thumbnail->name);

    $size = getimagesizefromstring((string) Storage::disk('local')->get($thumbnail->path));
    $this->assertIsArray($size);
    $this->assertSame(320, $size[0]);

    // Only a thumbnail was asked for: the video itself is unchanged.
    $this->assertSame('clip.mp4', $upload->name);
    $this->assertNull($upload->original_id);
});

test('a video thumbnail follows the path option', function () {
    $upload = Uploader::upload(sampleVideo($this), ['path' => 'videos', 'processing' => Video::make()->thumbnail()->synchronous()]);

    $this->assertInstanceOf(Upload::class, $upload->thumbnail);
    $this->assertStringContainsString('/videos/', $upload->path);
    $this->assertSame(dirname($upload->path), dirname($upload->thumbnail->path));
});

test('it converts audio', function () {
    $upload = Uploader::upload(sampleAudio($this), ['processing' => Audio::make()->convert('ogg')->sampleRate(22050)->channels(1)->synchronous()]);

    $this->assertSame(Upload::STATUS_COMPLETED, $upload->status);
    $this->assertSame('ogg', $upload->extension);
    $this->assertSame('audio/ogg', $upload->mime);
    $this->assertSame('vorbis', $upload->metadata['audio_codec'] ?? null);
    $this->assertSame(22050, $upload->metadata['sample_rate'] ?? null);
    $this->assertSame(1, $upload->metadata['channels'] ?? null);
});

test('audio keeps its format when only the bitrate changes', function () {
    $upload = Uploader::upload(sampleAudio($this), ['processing' => Audio::make()->bitrate(64)->synchronous()]);

    $this->assertSame('mp3', $upload->extension);
    $this->assertSame('audio/mpeg', $upload->mime);
});

test('audio processing needs an audio stream', function () {
    $file = $this->media('silent.mp4', ['-c:v', 'libx264', '-pix_fmt', 'yuv420p'], true, false);

    $this->expectException(InvalidArgumentException::class);
    $this->expectExceptionMessage('no audio stream');

    Uploader::upload($file, ['processing' => Audio::make()->convert('mp3')]);
});

test('a file that is not media is rejected before storing', function () {
    $file = new UploadedFile($this->temporaryFile('fake.mp4', str_repeat("\0", 64)), 'fake.mp4', 'video/mp4', null, true);
    $this->requiresFfmpeg();

    try {
        (new MediaProcessor(new Ffmpeg))->prepare($file, Video::make()->compress(23));
        $this->fail('The file should be rejected.');
    } catch (InvalidArgumentException $e) {
        $this->assertStringContainsString('not a readable media file', $e->getMessage());
    }

    $this->assertSame([], Storage::disk('local')->allFiles());
});

test('ffmpeg refuses playlists disguised as video', function () {
    $this->requiresFfmpeg();
    $playlist = "#EXTM3U\n#EXT-X-MEDIA-SEQUENCE:0\n#EXTINF:10.0,\nfile:///etc/passwd\n#EXT-X-ENDLIST\n";

    foreach (['evil.mp4', 'evil.m3u8'] as $name) {
        try {
            (new Ffmpeg)->probe($this->temporaryFile($name, $playlist));
            $this->fail('FFprobe should have refused ['.$name.'].');
        } catch (RuntimeException $e) {
            // FFmpeg 4 detects the playlist and refuses the hls demuxer; later
            // releases trust the extension and fail in the mov demuxer.
            $this->assertMatchesRegularExpression('/not on whitelist|Invalid data found/', $e->getMessage());
        }
    }
});

test('file names never reach a shell', function () {
    $marker = 'pharaonic-uploader-pwned';
    @unlink($marker);

    $file = sampleVideo($this, '$(touch '.$marker.');`touch '.$marker.'`.mp4');
    $upload = Uploader::upload($file, ['processing' => Video::make()->compress(crf: 40)->thumbnail()->synchronous()]);

    $this->assertSame(Upload::STATUS_COMPLETED, $upload->status);
    $this->assertFileDoesNotExist($marker);
    $this->assertFileDoesNotExist(sys_get_temp_dir().'/'.$marker);
});

test('a command that runs too long is stopped', function () {
    $file = sampleVideo($this);
    config(['pharaonic.uploader.ffmpeg.timeout' => 0.001]);

    $this->expectException(RuntimeException::class);
    $this->expectExceptionMessage('timed out');

    (new Ffmpeg)->probe((string) $file->getRealPath());
});

test('a failed attempt goes back to pending and the last one fails once', function () {
    Queue::fake();
    Event::fake([UploadProcessed::class, UploadProcessingFailed::class]);

    $upload = Uploader::upload(sampleVideo($this), ['processing' => Video::make()->compress(crf: 30)]);
    Storage::disk('local')->delete($upload->path);

    $processor = $this->app->make(MediaProcessor::class);

    try {
        $processor->process($upload->id, false);
        $this->fail('Processing should fail.');
    } catch (RuntimeException $e) {
        $this->assertStringContainsString('missing', $e->getMessage());
    }

    $this->assertSame(Upload::STATUS_PENDING, $upload->fresh()->status ?? null);
    Event::assertNotDispatched(UploadProcessingFailed::class);

    try {
        $processor->process($upload->id, true);
    } catch (RuntimeException $e) {
    }

    $failed = $upload->fresh();
    $this->assertInstanceOf(Upload::class, $failed);
    $this->assertSame(Upload::STATUS_FAILED, $failed->status);
    $this->assertSame('The original file is missing from the disk.', $failed->processing['error'] ?? null);

    // The queue calls failed() after the last attempt; it must not report twice.
    (new ProcessUpload($upload->id))->failed(new RuntimeException('again'));
    Event::assertDispatched(UploadProcessingFailed::class, 1);
});

test('a deleted upload is left alone', function () {
    Queue::fake();

    $upload = Uploader::upload(sampleVideo($this), ['processing' => Video::make()->compress(crf: 30)]);
    $upload->delete();

    runProcessUpload($upload);

    $this->assertSame([], Storage::disk('local')->allFiles());
    $this->assertSame(0, Upload::query()->count());
});

test('a stale processing upload can be claimed again but not a running one', function () {
    Queue::fake();

    $upload = Uploader::upload(sampleVideo($this), ['processing' => Video::make()->compress(crf: 40)]);
    Upload::query()->whereKey($upload->id)->update(['status' => Upload::STATUS_PROCESSING]);

    runProcessUpload($upload);
    $this->assertSame(Upload::STATUS_PROCESSING, $upload->fresh()->status ?? null);

    Upload::query()->whereKey($upload->id)->update(['updated_at' => now()->subHours(3)]);

    runProcessUpload($upload);
    $this->assertSame(Upload::STATUS_COMPLETED, $upload->fresh()->status ?? null);
});

test('a retry that finds the upload still processing is released until it is stale', function () {
    Queue::fake();

    $upload = Uploader::upload(sampleVideo($this), ['processing' => Video::make()->compress(crf: 40)]);
    Upload::query()->whereKey($upload->id)->update(['status' => Upload::STATUS_PROCESSING]);

    $queueJob = Mockery::mock(Job::class);
    $queueJob->shouldReceive('attempts')->andReturn(2);
    $queueJob->shouldReceive('release')->once()->with(Mockery::on(fn ($delay) => $delay > 3600 && $delay <= 3660));

    $job = new ProcessUpload($upload->id);
    $job->setJob($queueJob);
    $job->handle();

    $this->assertSame(Upload::STATUS_PROCESSING, $upload->fresh()->status ?? null);
});

test('a finished job is not released', function () {
    $upload = Uploader::upload(sampleVideo($this), ['processing' => Video::make()->compress(crf: 40)->synchronous()]);

    $queueJob = Mockery::mock(Job::class);
    $queueJob->shouldReceive('attempts')->andReturn(1);
    $queueJob->shouldNotReceive('release');

    $job = new ProcessUpload($upload->id);
    $job->setJob($queueJob);
    $job->handle();

    $this->assertSame(Upload::STATUS_COMPLETED, $upload->fresh()->status ?? null);
});

test('a queue that refuses the job marks the upload failed', function () {
    Event::fake([UploadProcessingFailed::class]);

    $this->app->instance(Dispatcher::class, new class implements Dispatcher
    {
        public function dispatch($command)
        {
            throw new RuntimeException('Queue unavailable.');
        }

        public function dispatchNow($command, $handler = null)
        {
        }

        public function hasCommandHandler($command)
        {
            return false;
        }

        public function getCommandHandler($command)
        {
            return false;
        }

        public function pipeThrough(array $pipes)
        {
            return $this;
        }

        public function map(array $map)
        {
            return $this;
        }
    });

    $upload = Uploader::upload(sampleVideo($this), ['processing' => Video::make()->compress(crf: 30)]);

    $failed = $upload->fresh();
    $this->assertInstanceOf(Upload::class, $failed);
    $this->assertSame(Upload::STATUS_FAILED, $failed->status);
    $this->assertSame('Queue unavailable.', $failed->processing['error'] ?? null);
    Storage::disk('local')->assertExists($failed->path);
    Event::assertDispatched(UploadProcessingFailed::class, 1);
});

test('a failed synchronous run removes the upload and raises', function () {
    $file = sampleVideo($this);
    $this->app->instance(Ffmpeg::class, new class extends Ffmpeg
    {
        public function run(string $path, array $input, array $output): void
        {
            throw new RuntimeException('ffmpeg failed: boom');
        }
    });

    try {
        Uploader::upload($file, ['processing' => Video::make()->compress(crf: 30)->synchronous()]);
        $this->fail('Processing should fail.');
    } catch (RuntimeException $e) {
        $this->assertSame('ffmpeg failed: boom', $e->getMessage());
    }

    $this->assertSame([], Storage::disk('local')->allFiles());
    $this->assertSame(0, Upload::query()->count());
});

test('the job reads its queue settings from the config', function () {
    config(['pharaonic.uploader.processing' => [
        'connection' => 'redis', 'queue' => 'media', 'tries' => 5, 'backoff' => 30, 'timeout' => 600,
    ]]);

    $job = new ProcessUpload(7);

    $this->assertSame(7, $job->uploadId);
    $this->assertSame('redis', $job->connection);
    $this->assertSame('media', $job->queue);
    $this->assertSame(5, $job->tries);
    $this->assertSame(30, $job->backoff);
    $this->assertSame(30, $job->retryAfter);
    $this->assertSame(600, $job->timeout);
});

test('the process command lists by default and queues with apply', function () {
    Queue::fake();

    $failed = Uploader::upload(sampleVideo($this), ['processing' => Video::make()->compress(crf: 30)]);
    Upload::query()->whereKey($failed->id)->update(['status' => Upload::STATUS_FAILED]);
    Uploader::upload($this->realFile('notes.txt', 'Hello'));
    Queue::fake();

    $this->artisan('uploader:process')
        ->expectsOutput('1 upload(s) would be queued: '.$failed->id.'.')
        ->assertExitCode(0);
    Queue::assertNothingPushed();
    $this->assertSame(Upload::STATUS_FAILED, $failed->fresh()->status ?? null);

    $this->artisan('uploader:process', ['--apply' => true])->assertExitCode(0);
    Queue::assertPushed(ProcessUpload::class, 1);
    $this->assertSame(Upload::STATUS_PENDING, $failed->fresh()->status ?? null);

    $this->artisan('uploader:process', ['--status' => 'completed'])->assertExitCode(1);
});

test('the process command queues only stale processing uploads', function () {
    Queue::fake();

    $stale = Uploader::upload(sampleVideo($this, 'stale.mp4'), ['processing' => Video::make()->compress(crf: 30)]);
    $running = Uploader::upload(sampleVideo($this, 'running.mp4'), ['processing' => Video::make()->compress(crf: 30)]);
    Upload::query()->whereKey([$stale->id, $running->id])->update(['status' => Upload::STATUS_PROCESSING]);
    Upload::query()->whereKey($stale->id)->update(['updated_at' => now()->subHours(3)]);
    Queue::fake();

    $this->artisan('uploader:process')
        ->expectsOutput('1 upload(s) would be queued: '.$stale->id.'.')
        ->assertExitCode(0);

    $this->artisan('uploader:process', ['--apply' => true])->assertExitCode(0);
    Queue::assertPushed(ProcessUpload::class, fn (ProcessUpload $job) => $job->uploadId === $stale->id);
    Queue::assertPushed(ProcessUpload::class, 1);
    $this->assertSame(Upload::STATUS_PENDING, $stale->fresh()->status ?? null);
    $this->assertSame(Upload::STATUS_PROCESSING, $running->fresh()->status ?? null);

    $this->artisan('uploader:process', ['--status' => 'failed'])
        ->expectsOutput('No uploads to process.')
        ->assertExitCode(0);
});

test('a video with too many pixels per frame is rejected before storing', function () {
    $file = sampleVideo($this);
    config(['pharaonic.uploader.max_pixels' => 320 * 240 - 1]);

    try {
        Uploader::upload($file, ['processing' => Video::make()->thumbnail()]);
        $this->fail('The video should be rejected.');
    } catch (InvalidArgumentException $e) {
        $this->assertStringContainsString('more than 76799 pixels', $e->getMessage());
    }

    $this->assertSame([], Storage::disk('local')->allFiles());
    $this->assertSame(0, Upload::query()->count());
});

test('the job checks the frame size again before running ffmpeg', function () {
    Queue::fake();

    $upload = Uploader::upload(sampleVideo($this), ['processing' => Video::make()->compress(crf: 30)]);
    config(['pharaonic.uploader.max_pixels' => 1000]);

    try {
        runProcessUpload($upload);
        $this->fail('Processing should be refused.');
    } catch (InvalidArgumentException $e) {
        $this->assertStringContainsString('more than 1000 pixels', $e->getMessage());
    }

    $this->assertSame(Upload::STATUS_FAILED, $upload->fresh()->status ?? null);
});

test('every video stream is checked against max_pixels', function () {
    $this->requiresFfmpeg();

    // A small first video stream (320×240) and a larger second one (640×480).
    $path = $this->temporaryFile('two-streams.mkv', '');
    $process = proc_open([
        'ffmpeg', '-hide_banner', '-loglevel', 'error', '-y',
        '-f', 'lavfi', '-i', 'testsrc=duration=1:size=320x240:rate=5',
        '-f', 'lavfi', '-i', 'testsrc=duration=1:size=640x480:rate=5',
        '-map', '0', '-map', '1', '-c:v', 'libx264', '-pix_fmt', 'yuv420p', $path,
    ], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $this->assertIsResource($process);
    stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    $this->assertSame(0, proc_close($process));

    config(['pharaonic.uploader.max_pixels' => 320 * 240]);

    $this->expectException(InvalidArgumentException::class);
    $this->expectExceptionMessage('more than 76800 pixels');

    Uploader::upload(new UploadedFile($path, 'two-streams.mkv', null, null, true), ['processing' => Video::make()->thumbnail()]);
});

test('a video frame size that cannot be read is rejected', function () {
    $this->requiresFfmpeg();

    $ffmpeg = new class extends Ffmpeg
    {
        public function probe(string $path): array
        {
            return ['format' => ['duration' => '1.0'], 'streams' => [['codec_type' => 'video', 'width' => 0, 'height' => 0]]];
        }
    };

    $this->expectException(InvalidArgumentException::class);
    $this->expectExceptionMessage('frame size cannot be read');

    (new MediaProcessor($ffmpeg))->prepare(sampleVideo($this), Video::make()->thumbnail());
});

test('ffmpeg itself refuses frames over max_pixels', function () {
    $file = sampleVideo($this);
    config(['pharaonic.uploader.max_pixels' => 1000]);

    $this->expectException(InvalidArgumentException::class);
    $this->expectExceptionMessage('more than 1000 pixels');

    (new Ffmpeg)->run((string) $file->getRealPath(), [], ['-frames:v', '1', '-f', 'image2', 'file:'.$this->temporaryFile('frame.jpg', '')]);
});
