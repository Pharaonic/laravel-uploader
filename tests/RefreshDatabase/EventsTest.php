<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Pharaonic\Laravel\Uploader\Events\UploadProcessed;
use Pharaonic\Laravel\Uploader\Events\UploadProcessingFailed;
use Pharaonic\Laravel\Uploader\Facades\Uploader;
use Pharaonic\Laravel\Uploader\Models\Upload;
use Pharaonic\Laravel\Uploader\Processing\MediaProcessor;
use Pharaonic\Laravel\Uploader\Support\Transactions;

// An application's tests that use RefreshDatabase run inside a transaction that is
// opened without Laravel's transaction events and never commits; the package's
// after-commit work still runs as if it were not there.

beforeEach(function () {
    Storage::fake('local');
    Event::fake([UploadProcessed::class, UploadProcessingFailed::class]);
});

/**
 * An upload waiting for media processing, without a file: enough to fail it.
 */
function refreshDatabasePendingUpload(): Upload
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

function refreshDatabaseFailProcessing(Upload $upload): void
{
    app(MediaProcessor::class)->fail($upload->id, new RuntimeException('boom'));
}

test('the test runs inside the RefreshDatabase transaction', function () {
    expect(DB::transactionLevel())->toBe(1);
});

test('events dispatch without a transaction of the test', function () {
    refreshDatabaseFailProcessing(refreshDatabasePendingUpload());

    Event::assertDispatched(UploadProcessingFailed::class, 1);
});

test('a deleted upload loses its file without a transaction of the test', function () {
    $upload = Uploader::upload($this->realFile('notes.txt', 'Hello'));
    Storage::disk('local')->assertExists($upload->path);

    $upload->delete();

    Storage::disk('local')->assertMissing($upload->path);
});

test('events wait for the outermost commit of the test', function () {
    $upload = refreshDatabasePendingUpload();

    DB::transaction(function () use ($upload) {
        DB::transaction(fn () => refreshDatabaseFailProcessing($upload));

        Event::assertNotDispatched(UploadProcessingFailed::class);
    });

    Event::assertDispatched(UploadProcessingFailed::class, 1);
});

test('a rolled back transaction of the test dispatches nothing and deletes its files', function () {
    $upload = refreshDatabasePendingUpload();
    $path = null;

    try {
        DB::transaction(function () use ($upload, &$path) {
            refreshDatabaseFailProcessing($upload);
            $path = Uploader::upload($this->realFile('notes.txt', 'Hello'))->path;
            Storage::disk('local')->assertExists($path);

            throw new RuntimeException('rollback');
        });
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('rollback');
    }

    Event::assertNotDispatched(UploadProcessingFailed::class);
    expect($path)->toBeString();
    Storage::disk('local')->assertMissing((string) $path);
    expect(Upload::query()->count())->toBe(1);

    // A later commit of the test does not bring the event back.
    DB::transaction(fn () => null);
    Event::assertNotDispatched(UploadProcessingFailed::class);
});

test('callbacks registered before any transaction event run now', function () {
    $calls = [];
    $transactions = app(Transactions::class);

    $transactions->afterRollback(DB::connection(), function () use (&$calls) {
        $calls[] = 'rollback';
    });
    $transactions->afterCommit(DB::connection(), function () use (&$calls) {
        $calls[] = 'commit';
    });

    expect($calls)->toBe(['commit']);
});
