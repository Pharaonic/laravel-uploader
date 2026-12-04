<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Uploader\Tests\Feature;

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
use Pharaonic\Laravel\Uploader\Tests\TestCase;
use RuntimeException;

/**
 * An application's tests that use RefreshDatabase run inside a transaction
 * that is opened without Laravel's transaction events and never commits; the
 * package's after-commit work still runs as if it were not there.
 */
class RefreshDatabaseEventsTest extends TestCase
{
    /**
     * Migrate, then open the transaction RefreshDatabase opens around a test
     * on a conventional database.
     */
    public function refreshDatabase()
    {
        parent::refreshDatabase();

        $this->beginDatabaseTransaction();
    }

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

    public function test_the_test_runs_inside_the_refresh_database_transaction(): void
    {
        $this->assertSame(1, DB::transactionLevel());
    }

    public function test_events_dispatch_without_a_transaction_of_the_test(): void
    {
        $this->failProcessing($this->pendingUpload());

        Event::assertDispatched(UploadProcessingFailed::class, 1);
    }

    public function test_a_deleted_upload_loses_its_file_without_a_transaction_of_the_test(): void
    {
        $upload = Uploader::upload($this->realFile('notes.txt', 'Hello'));
        Storage::disk('local')->assertExists($upload->path);

        $upload->delete();

        Storage::disk('local')->assertMissing($upload->path);
    }

    public function test_events_wait_for_the_outermost_commit_of_the_test(): void
    {
        $upload = $this->pendingUpload();

        DB::transaction(function () use ($upload) {
            DB::transaction(fn () => $this->failProcessing($upload));

            Event::assertNotDispatched(UploadProcessingFailed::class);
        });

        Event::assertDispatched(UploadProcessingFailed::class, 1);
    }

    public function test_a_rolled_back_transaction_of_the_test_dispatches_nothing_and_deletes_its_files(): void
    {
        $upload = $this->pendingUpload();
        $path = null;

        try {
            DB::transaction(function () use ($upload, &$path) {
                $this->failProcessing($upload);
                $path = Uploader::upload($this->realFile('notes.txt', 'Hello'))->path;
                Storage::disk('local')->assertExists($path);

                throw new RuntimeException('rollback');
            });
        } catch (RuntimeException $e) {
            $this->assertSame('rollback', $e->getMessage());
        }

        Event::assertNotDispatched(UploadProcessingFailed::class);
        $this->assertIsString($path);
        Storage::disk('local')->assertMissing($path);
        $this->assertSame(1, Upload::query()->count());

        // A later commit of the test does not bring the event back.
        DB::transaction(fn () => null);
        Event::assertNotDispatched(UploadProcessingFailed::class);
    }

    public function test_callbacks_registered_before_any_transaction_event_run_now(): void
    {
        $calls = [];
        $transactions = $this->app->make(Transactions::class);

        $transactions->afterRollback(DB::connection(), function () use (&$calls) {
            $calls[] = 'rollback';
        });
        $transactions->afterCommit(DB::connection(), function () use (&$calls) {
            $calls[] = 'commit';
        });

        $this->assertSame(['commit'], $calls);
    }
}
