<?php

declare(strict_types=1);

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

beforeEach(function () {
    Storage::fake('local');
    Event::fake([UploadProcessed::class, UploadProcessingFailed::class]);
});

/**
 * An upload waiting for media processing, without a file: enough to fail it.
 */
function eventsPendingUpload(): Upload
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

function eventsFailProcessing(Upload $upload): void
{
    app(MediaProcessor::class)->fail($upload->id, new RuntimeException('boom'));
}

test('the failure event is dispatched once with its payload', function () {
    $upload = eventsPendingUpload();

    eventsFailProcessing($upload);
    eventsFailProcessing($upload);

    Event::assertDispatched(UploadProcessingFailed::class, 1);
    Event::assertDispatched(UploadProcessingFailed::class, function (UploadProcessingFailed $event) use ($upload) {
        return $event->upload->is($upload) && $event->message === 'boom' && $event->upload->status === Upload::STATUS_FAILED;
    });
});

test('the failure event waits for the outermost commit', function () {
    $upload = eventsPendingUpload();

    DB::transaction(function () use ($upload) {
        DB::transaction(fn () => eventsFailProcessing($upload));

        Event::assertNotDispatched(UploadProcessingFailed::class);
    });

    Event::assertDispatched(UploadProcessingFailed::class, 1);
});

test('a rolled back failure dispatches nothing', function () {
    $upload = eventsPendingUpload();

    try {
        DB::transaction(function () use ($upload) {
            DB::transaction(fn () => eventsFailProcessing($upload));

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
});

test('the events switch turns them off', function () {
    config(['pharaonic.uploader.events' => false]);

    eventsFailProcessing(eventsPendingUpload());

    Event::assertNotDispatched(UploadProcessingFailed::class);
    $this->assertSame(Upload::STATUS_FAILED, Upload::query()->value('status'));
});

test('withoutEvents suppresses only the package events and returns the result', function () {
    $upload = eventsPendingUpload();
    $seen = [];
    Event::listen('audit.custom', function () use (&$seen) {
        $seen[] = 'custom';
    });

    $result = Uploader::withoutEvents(function () use ($upload) {
        eventsFailProcessing($upload);
        Event::dispatch('audit.custom');

        return 'done';
    });

    $this->assertSame('done', $result);
    $this->assertSame(['custom'], $seen);
    Event::assertNotDispatched(UploadProcessingFailed::class);
});

test('scopes nest and restore even when the callback throws', function () {
    $events = app(Events::class);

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
    eventsFailProcessing(eventsPendingUpload());
    Event::assertDispatched(UploadProcessingFailed::class, 1);
});

test('work done in a scope stays suppressed when its transaction commits later', function () {
    $upload = eventsPendingUpload();

    DB::beginTransaction();
    Uploader::withoutEvents(fn () => eventsFailProcessing($upload));
    DB::commit();

    Event::assertNotDispatched(UploadProcessingFailed::class);
});

test('media queued in a scope is processed without events', function () {
    Queue::fake();
    $arguments = ['-shortest', '-c:v', 'libx264', '-pix_fmt', 'yuv420p', '-c:a', 'aac'];
    $file = $this->media('clip.mp4', $arguments);

    $quiet = Uploader::withoutEvents(fn () => Uploader::upload($file, ['processing' => Video::make()->compress(crf: 35)]));
    $this->assertFalse($quiet->processing['events'] ?? true);

    (new ProcessUpload($quiet->id))->handle();

    $this->assertSame(Upload::STATUS_COMPLETED, $quiet->fresh()->status ?? null);
    Event::assertNotDispatched(UploadProcessed::class);

    $loud = Uploader::upload($this->media('other.mp4', $arguments), ['processing' => Video::make()->compress(crf: 35)]);
    $this->assertArrayNotHasKey('events', $loud->processing ?? []);

    (new ProcessUpload($loud->id))->handle();

    Event::assertDispatched(UploadProcessed::class, 1);
});
