<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Uploader\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Pharaonic\Laravel\Uploader\Events\UploadProcessed;
use Pharaonic\Laravel\Uploader\Events\UploadProcessingFailed;
use Pharaonic\Laravel\Uploader\Facades\Uploader;
use Pharaonic\Laravel\Uploader\Jobs\ProcessUpload;
use Pharaonic\Laravel\Uploader\Models\Upload;
use Pharaonic\Laravel\Uploader\Processing\MediaProcessor;
use Pharaonic\Laravel\Uploader\Processing\Video;
use Pharaonic\Laravel\Uploader\Support\Events;
use Pharaonic\Laravel\Uploader\Tests\TestCase;
use RuntimeException;

class EventsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Event::fake([UploadProcessed::class, UploadProcessingFailed::class]);
    }

    /**
     * An upload waiting for media processing, without a file: enough to fail it.
     */
    private function pendingUpload(): Upload
    {
        $upload = new Upload([
            'hash' => Str::random(67),
            'name' => 'clip.mp4',
            'path' => 'clip.mp4',
            'size' => 1,
            'extension' => 'mp4',
            'mime' => 'video/mp4',
            'disk' => 'local',
            'status' => Upload::STATUS_PENDING,
        ]);
        $upload->processing = ['type' => 'video', 'options' => [], 'error' => null];
        $upload->save();

        return $upload;
    }

    private function failProcessing(Upload $upload): void
    {
        $this->app->make(MediaProcessor::class)->fail($upload->id, new RuntimeException('boom'));
    }

    public function test_the_failure_event_is_dispatched_once_with_its_payload(): void
    {
        $upload = $this->pendingUpload();

        $this->failProcessing($upload);
        $this->failProcessing($upload);

        Event::assertDispatched(UploadProcessingFailed::class, 1);
        Event::assertDispatched(UploadProcessingFailed::class, function (UploadProcessingFailed $event) use ($upload) {
            return $event->upload->is($upload) && $event->message === 'boom' && $event->upload->status === Upload::STATUS_FAILED;
        });
    }

    public function test_the_failure_event_waits_for_the_outermost_commit(): void
    {
        $upload = $this->pendingUpload();

        DB::transaction(function () use ($upload) {
            DB::transaction(fn () => $this->failProcessing($upload));

            Event::assertNotDispatched(UploadProcessingFailed::class);
        });

        Event::assertDispatched(UploadProcessingFailed::class, 1);
    }

    public function test_a_rolled_back_failure_dispatches_nothing(): void
    {
        $upload = $this->pendingUpload();

        try {
            DB::transaction(function () use ($upload) {
                DB::transaction(fn () => $this->failProcessing($upload));

                throw new RuntimeException('rollback');
            });
        } catch (RuntimeException $e) {
            $this->assertSame('rollback', $e->getMessage());
        }

        Event::assertNotDispatched(UploadProcessingFailed::class);
        $this->assertSame(Upload::STATUS_PENDING, $upload->fresh()->status ?? null);

        // A later, unrelated commit does not bring it back.
        DB::transaction(fn () => null);
        Event::assertNotDispatched(UploadProcessingFailed::class);
    }

    public function test_the_events_switch_turns_them_off(): void
    {
        config(['pharaonic.uploader.events' => false]);

        $this->failProcessing($this->pendingUpload());

        Event::assertNotDispatched(UploadProcessingFailed::class);
        $this->assertSame(Upload::STATUS_FAILED, Upload::query()->value('status'));
    }

    public function test_without_events_suppresses_only_the_package_events_and_returns_the_result(): void
    {
        $upload = $this->pendingUpload();
        $seen = [];
        Event::listen('audit.custom', function () use (&$seen) {
            $seen[] = 'custom';
        });

        $result = Uploader::withoutEvents(function () use ($upload) {
            $this->failProcessing($upload);
            Event::dispatch('audit.custom');

            return 'done';
        });

        $this->assertSame('done', $result);
        $this->assertSame(['custom'], $seen);
        Event::assertNotDispatched(UploadProcessingFailed::class);
    }

    public function test_scopes_nest_and_restore_even_when_the_callback_throws(): void
    {
        $events = $this->app->make(Events::class);

        Uploader::withoutEvents(function () use ($events) {
            Uploader::withoutEvents(fn () => $this->assertFalse($events->enabled()));

            $this->assertFalse($events->enabled());
        });
        $this->assertTrue($events->enabled());

        try {
            Uploader::withoutEvents(function () {
                throw new RuntimeException('inside');
            });
        } catch (RuntimeException $e) {
            $this->assertSame('inside', $e->getMessage());
        }

        $this->assertTrue($events->enabled());

        // The next operation in the same lifecycle dispatches again.
        $this->failProcessing($this->pendingUpload());
        Event::assertDispatched(UploadProcessingFailed::class, 1);
    }

    public function test_work_done_in_a_scope_stays_suppressed_when_its_transaction_commits_later(): void
    {
        $upload = $this->pendingUpload();

        DB::beginTransaction();
        Uploader::withoutEvents(fn () => $this->failProcessing($upload));
        DB::commit();

        Event::assertNotDispatched(UploadProcessingFailed::class);
    }

    public function test_media_queued_in_a_scope_is_processed_without_events(): void
    {
        Queue::fake();
        $file = $this->media('clip.mp4', ['-shortest', '-c:v', 'libx264', '-pix_fmt', 'yuv420p', '-c:a', 'aac']);

        $quiet = Uploader::withoutEvents(fn () => Uploader::upload($file, ['processing' => Video::make()->compress(crf: 35)]));
        $this->assertFalse($quiet->processing['events'] ?? true);

        (new ProcessUpload($quiet->id))->handle();

        $this->assertSame(Upload::STATUS_COMPLETED, $quiet->fresh()->status ?? null);
        Event::assertNotDispatched(UploadProcessed::class);

        $loud = Uploader::upload($this->media('other.mp4', ['-shortest', '-c:v', 'libx264', '-pix_fmt', 'yuv420p', '-c:a', 'aac']), [
            'processing' => Video::make()->compress(crf: 35),
        ]);
        $this->assertArrayNotHasKey('events', $loud->processing ?? []);

        (new ProcessUpload($loud->id))->handle();

        Event::assertDispatched(UploadProcessed::class, 1);
    }
}
