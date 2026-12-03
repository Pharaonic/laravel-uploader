<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Uploader\Tests\Feature;

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Mockery;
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
use RuntimeException;

class MediaProcessingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Ffmpeg::flush();
    }

    private function video(string $name = 'clip.mp4'): UploadedFile
    {
        return $this->media($name, ['-shortest', '-c:v', 'libx264', '-pix_fmt', 'yuv420p', '-c:a', 'aac']);
    }

    private function audio(string $name = 'tone.mp3'): UploadedFile
    {
        return $this->media($name, ['-c:a', 'libmp3lame'], false);
    }

    private function process(Upload $upload): void
    {
        (new ProcessUpload($upload->id))->handle();
    }

    public function test_missing_ffmpeg_raises_a_clear_error_and_stores_nothing(): void
    {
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
    }

    public function test_media_without_processing_needs_no_ffmpeg(): void
    {
        config(['pharaonic.uploader.ffmpeg.binary' => '/nonexistent/ffmpeg']);

        $upload = Uploader::upload($this->realFile('clip.mp4', "\0\0\0\x18ftypmp42\0\0\0\0mp42isom"), ['processing' => Video::make()]);

        $this->assertSame('video/mp4', $upload->mime);

        $this->assertNull($upload->status);
        Storage::disk('local')->assertExists($upload->path);
    }

    public function test_a_video_with_too_many_pixels_per_frame_is_rejected_before_storing(): void
    {
        $file = $this->video();
        config(['pharaonic.uploader.max_pixels' => 320 * 240 - 1]);

        try {
            Uploader::upload($file, ['processing' => Video::make()->thumbnail()]);
            $this->fail('The video should be rejected.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('more than 76799 pixels', $e->getMessage());
        }

        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame(0, Upload::query()->count());
    }

    public function test_every_video_stream_is_checked_against_max_pixels(): void
    {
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
    }

    public function test_a_video_frame_size_that_cannot_be_read_is_rejected(): void
    {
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

        (new MediaProcessor($ffmpeg))->prepare($this->video(), Video::make()->thumbnail());
    }

    public function test_ffmpeg_itself_refuses_frames_over_max_pixels(): void
    {
        $file = $this->video();
        config(['pharaonic.uploader.max_pixels' => 1000]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('more than 1000 pixels');

        (new Ffmpeg)->run((string) $file->getRealPath(), [], ['-frames:v', '1', '-f', 'image2', 'file:'.$this->temporaryFile('frame.jpg', '')]);
    }

    public function test_the_job_checks_the_frame_size_again_before_running_ffmpeg(): void
    {
        Queue::fake();

        $upload = Uploader::upload($this->video(), ['processing' => Video::make()->compress(crf: 30)]);
        config(['pharaonic.uploader.max_pixels' => 1000]);

        try {
            $this->process($upload);
            $this->fail('Processing should be refused.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('more than 1000 pixels', $e->getMessage());
        }

        $this->assertSame(Upload::STATUS_FAILED, $upload->fresh()->status ?? null);
    }

    public function test_a_video_is_stored_pending_and_queued(): void
    {
        Queue::fake();

        $upload = Uploader::upload($this->video(), ['processing' => Video::make()->compress(crf: 30)]);

        $this->assertSame(Upload::STATUS_PENDING, $upload->status);
        $this->assertSame('video', $upload->processing['type'] ?? null);
        $this->assertSame(320, $upload->metadata['width'] ?? null);
        $this->assertSame(240, $upload->metadata['height'] ?? null);
        $this->assertEqualsWithDelta(2.0, $upload->metadata['duration'] ?? 0, 0.1);
        $this->assertSame('h264', $upload->metadata['video_codec'] ?? null);
        $this->assertSame('aac', $upload->metadata['audio_codec'] ?? null);
        Storage::disk('local')->assertExists($upload->path);

        Queue::assertPushed(ProcessUpload::class, fn (ProcessUpload $job) => $job->uploadId === $upload->id);
    }

    public function test_the_job_is_queued_only_after_the_transaction_commits(): void
    {
        Queue::fake();

        DB::transaction(function () {
            Uploader::upload($this->video(), ['processing' => Video::make()->compress(crf: 30)]);

            Queue::assertNothingPushed();
        });

        Queue::assertPushed(ProcessUpload::class, 1);
    }

    public function test_a_rolled_back_upload_queues_nothing_and_deletes_its_file(): void
    {
        Queue::fake();

        try {
            DB::transaction(function () {
                Uploader::upload($this->video(), ['processing' => Video::make()->compress(crf: 30)]);

                throw new RuntimeException('boom');
            });
        } catch (RuntimeException $e) {
        }

        Queue::assertNothingPushed();
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_the_job_swaps_in_the_processed_video(): void
    {
        Queue::fake();
        Event::fake([UploadProcessed::class, UploadProcessingFailed::class]);

        $upload = Uploader::upload($this->video(), ['processing' => Video::make()->resize(maxWidth: 160)->compress(crf: 35)]);
        $originalPath = $upload->path;

        $this->process($upload);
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
        $this->process($upload);
        $this->assertSame($upload->path, $upload->fresh()->path ?? null);
        Event::assertDispatched(UploadProcessed::class, 1);
    }

    public function test_synchronous_processing_converts_during_the_upload(): void
    {
        Queue::fake();

        $upload = Uploader::upload($this->video(), ['processing' => Video::make()->convert('webm')->compress(crf: 50)->resize(maxWidth: 64)->synchronous()]);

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
    }

    public function test_the_sync_config_option_processes_during_the_upload(): void
    {
        config(['pharaonic.uploader.processing.sync' => true]);

        $upload = Uploader::upload($this->video(), ['processing' => Video::make()->mute()]);

        $this->assertSame(Upload::STATUS_COMPLETED, $upload->status);
        $this->assertArrayNotHasKey('audio_codec', $upload->metadata ?? []);
    }

    public function test_it_preserves_the_original_video(): void
    {
        $upload = Uploader::upload($this->video(), ['processing' => Video::make()->compress(crf: 40)->preserveOriginal()->synchronous()]);
        $original = $upload->original;

        $this->assertInstanceOf(Upload::class, $original);
        $this->assertSame('clip.mp4', $original->name);
        Storage::disk('local')->assertExists($original->path);
        Storage::disk('local')->assertExists($upload->path);

        $upload->delete();

        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame(0, Upload::query()->count());
    }

    public function test_it_extracts_a_thumbnail_and_clamps_its_time(): void
    {
        $upload = Uploader::upload($this->video(), ['processing' => Video::make()->thumbnail(at: 60)->synchronous()]);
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
    }

    public function test_a_video_thumbnail_follows_the_path_option(): void
    {
        $upload = Uploader::upload($this->video(), ['path' => 'videos', 'processing' => Video::make()->thumbnail()->synchronous()]);

        $this->assertInstanceOf(Upload::class, $upload->thumbnail);
        $this->assertStringContainsString('/videos/', $upload->path);
        $this->assertSame(dirname($upload->path), dirname($upload->thumbnail->path));
    }

    public function test_it_converts_audio(): void
    {
        $upload = Uploader::upload($this->audio(), ['processing' => Audio::make()->convert('ogg')->sampleRate(22050)->channels(1)->synchronous()]);

        $this->assertSame(Upload::STATUS_COMPLETED, $upload->status);
        $this->assertSame('ogg', $upload->extension);
        $this->assertSame('audio/ogg', $upload->mime);
        $this->assertSame('vorbis', $upload->metadata['audio_codec'] ?? null);
        $this->assertSame(22050, $upload->metadata['sample_rate'] ?? null);
        $this->assertSame(1, $upload->metadata['channels'] ?? null);
    }

    public function test_audio_keeps_its_format_when_only_the_bitrate_changes(): void
    {
        $upload = Uploader::upload($this->audio(), ['processing' => Audio::make()->bitrate(64)->synchronous()]);

        $this->assertSame('mp3', $upload->extension);
        $this->assertSame('audio/mpeg', $upload->mime);
    }

    public function test_audio_processing_needs_an_audio_stream(): void
    {
        $file = $this->media('silent.mp4', ['-c:v', 'libx264', '-pix_fmt', 'yuv420p'], true, false);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('no audio stream');

        Uploader::upload($file, ['processing' => Audio::make()->convert('mp3')]);
    }

    public function test_a_file_that_is_not_media_is_rejected_before_storing(): void
    {
        $file = new UploadedFile($this->temporaryFile('fake.mp4', str_repeat("\0", 64)), 'fake.mp4', 'video/mp4', null, true);
        $this->requiresFfmpeg();

        try {
            (new MediaProcessor(new Ffmpeg))->prepare($file, Video::make()->compress(23));
            $this->fail('The file should be rejected.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('not a readable media file', $e->getMessage());
        }

        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_ffmpeg_refuses_playlists_disguised_as_video(): void
    {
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
    }

    public function test_file_names_never_reach_a_shell(): void
    {
        $marker = 'pharaonic-uploader-pwned';
        @unlink($marker);

        $file = $this->video('$(touch '.$marker.');`touch '.$marker.'`.mp4');
        $upload = Uploader::upload($file, ['processing' => Video::make()->compress(crf: 40)->thumbnail()->synchronous()]);

        $this->assertSame(Upload::STATUS_COMPLETED, $upload->status);
        $this->assertFileDoesNotExist($marker);
        $this->assertFileDoesNotExist(sys_get_temp_dir().'/'.$marker);
    }

    public function test_a_command_that_runs_too_long_is_stopped(): void
    {
        $file = $this->video();
        config(['pharaonic.uploader.ffmpeg.timeout' => 0.001]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('timed out');

        (new Ffmpeg)->probe((string) $file->getRealPath());
    }

    public function test_a_failed_attempt_goes_back_to_pending_and_the_last_one_fails_once(): void
    {
        Queue::fake();
        Event::fake([UploadProcessed::class, UploadProcessingFailed::class]);

        $upload = Uploader::upload($this->video(), ['processing' => Video::make()->compress(crf: 30)]);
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
    }

    public function test_a_deleted_upload_is_left_alone(): void
    {
        Queue::fake();

        $upload = Uploader::upload($this->video(), ['processing' => Video::make()->compress(crf: 30)]);
        $upload->delete();

        $this->process($upload);

        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame(0, Upload::query()->count());
    }

    public function test_a_stale_processing_upload_can_be_claimed_again_but_not_a_running_one(): void
    {
        Queue::fake();

        $upload = Uploader::upload($this->video(), ['processing' => Video::make()->compress(crf: 40)]);
        Upload::query()->whereKey($upload->id)->update(['status' => Upload::STATUS_PROCESSING]);

        $this->process($upload);
        $this->assertSame(Upload::STATUS_PROCESSING, $upload->fresh()->status ?? null);

        Upload::query()->whereKey($upload->id)->update(['updated_at' => now()->subHours(3)]);

        $this->process($upload);
        $this->assertSame(Upload::STATUS_COMPLETED, $upload->fresh()->status ?? null);
    }

    public function test_a_retry_that_finds_the_upload_still_processing_is_released_until_it_is_stale(): void
    {
        Queue::fake();

        $upload = Uploader::upload($this->video(), ['processing' => Video::make()->compress(crf: 40)]);
        Upload::query()->whereKey($upload->id)->update(['status' => Upload::STATUS_PROCESSING]);

        $queueJob = Mockery::mock(Job::class);
        $queueJob->shouldReceive('attempts')->andReturn(2);
        $queueJob->shouldReceive('release')->once()->with(Mockery::on(fn ($delay) => $delay > 3600 && $delay <= 3660));

        $job = new ProcessUpload($upload->id);
        $job->setJob($queueJob);
        $job->handle();

        $this->assertSame(Upload::STATUS_PROCESSING, $upload->fresh()->status ?? null);
    }

    public function test_a_finished_job_is_not_released(): void
    {
        $upload = Uploader::upload($this->video(), ['processing' => Video::make()->compress(crf: 40)->synchronous()]);

        $queueJob = Mockery::mock(Job::class);
        $queueJob->shouldReceive('attempts')->andReturn(1);
        $queueJob->shouldNotReceive('release');

        $job = new ProcessUpload($upload->id);
        $job->setJob($queueJob);
        $job->handle();

        $this->assertSame(Upload::STATUS_COMPLETED, $upload->fresh()->status ?? null);
    }

    public function test_a_queue_that_refuses_the_job_marks_the_upload_failed(): void
    {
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

        $upload = Uploader::upload($this->video(), ['processing' => Video::make()->compress(crf: 30)]);

        $failed = $upload->fresh();
        $this->assertInstanceOf(Upload::class, $failed);
        $this->assertSame(Upload::STATUS_FAILED, $failed->status);
        $this->assertSame('Queue unavailable.', $failed->processing['error'] ?? null);
        Storage::disk('local')->assertExists($failed->path);
        Event::assertDispatched(UploadProcessingFailed::class, 1);
    }

    public function test_a_failed_synchronous_run_removes_the_upload_and_raises(): void
    {
        $file = $this->video();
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
    }

    public function test_the_job_reads_its_queue_settings_from_the_config(): void
    {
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
    }

    public function test_the_process_command_lists_by_default_and_queues_with_apply(): void
    {
        Queue::fake();

        $failed = Uploader::upload($this->video(), ['processing' => Video::make()->compress(crf: 30)]);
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
    }

    public function test_the_process_command_queues_only_stale_processing_uploads(): void
    {
        Queue::fake();

        $stale = Uploader::upload($this->video('stale.mp4'), ['processing' => Video::make()->compress(crf: 30)]);
        $running = Uploader::upload($this->video('running.mp4'), ['processing' => Video::make()->compress(crf: 30)]);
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
    }
}
