<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Uploader\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Pharaonic\Laravel\Uploader\Facades\Uploader;
use Pharaonic\Laravel\Uploader\Models\Upload;
use Pharaonic\Laravel\Uploader\Tests\TestCase;
use RuntimeException;

class LifecycleTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    public function test_deleting_an_upload_deletes_its_file_and_thumbnail(): void
    {
        $upload = Uploader::upload($this->image('photo.jpg'), ['thumbnail' => ['width' => 100]]);
        $thumbnail = $upload->thumbnail;
        $this->assertInstanceOf(Upload::class, $thumbnail);

        $upload->delete();

        Storage::disk('local')->assertMissing($upload->path);
        Storage::disk('local')->assertMissing($thumbnail->path);
        $this->assertSame(0, Upload::query()->count());
    }

    public function test_a_deletion_that_rolls_back_keeps_the_files(): void
    {
        $upload = Uploader::upload($this->image('photo.jpg'), ['thumbnail' => ['width' => 100]]);
        $thumbnail = $upload->thumbnail;
        $this->assertInstanceOf(Upload::class, $thumbnail);

        try {
            DB::transaction(function () use ($upload) {
                $upload->delete();

                throw new RuntimeException('boom');
            });
        } catch (RuntimeException $e) {
        }

        Storage::disk('local')->assertExists($upload->path);
        Storage::disk('local')->assertExists($thumbnail->path);
        $this->assertSame(2, Upload::query()->count());
    }

    public function test_a_deletion_inside_a_transaction_deletes_the_file_after_commit(): void
    {
        $upload = Uploader::upload($this->realFile('notes.txt', 'Hello'));

        DB::transaction(function () use ($upload) {
            $upload->delete();

            Storage::disk('local')->assertExists($upload->path);
        });

        Storage::disk('local')->assertMissing($upload->path);
    }

    public function test_an_upload_inside_a_transaction_that_rolls_back_deletes_its_files(): void
    {
        $this->requiresGd();

        $paths = [];

        try {
            DB::transaction(function () use (&$paths) {
                $upload = Uploader::upload($this->image('photo.png', 300, 200), ['thumbnail' => ['width' => 50]]);
                $paths = [$upload->path, $upload->thumbnail->path ?? ''];

                throw new RuntimeException('boom');
            });
        } catch (RuntimeException $e) {
        }

        $this->assertCount(2, $paths);

        foreach ($paths as $path) {
            Storage::disk('local')->assertMissing($path);
        }

        $this->assertSame(0, Upload::query()->count());
    }

    public function test_a_record_that_cannot_be_saved_leaves_no_file_or_thumbnail(): void
    {
        $this->requiresGd();

        Upload::creating(function (Upload $upload) {
            if (! str_contains($upload->name, '-thumbnail')) {
                throw new RuntimeException('Database unavailable.');
            }
        });

        try {
            Uploader::upload($this->image('photo.jpg', 300, 200), ['thumbnail' => ['width' => 50]]);
            $this->fail('The upload should have failed.');
        } catch (RuntimeException $e) {
            $this->assertSame('Database unavailable.', $e->getMessage());
        }

        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame(0, Upload::query()->count());
    }

    public function test_a_failed_related_deletion_keeps_the_upload_and_every_file(): void
    {
        $upload = Uploader::upload($this->image('photo.jpg'), ['thumbnail' => ['width' => 100]]);
        $thumbnail = $upload->thumbnail;
        $this->assertInstanceOf(Upload::class, $thumbnail);

        Upload::deleting(function (Upload $deleting) use ($thumbnail) {
            if ($deleting->id === $thumbnail->id) {
                throw new RuntimeException('thumbnail locked');
            }
        });

        try {
            $upload->delete();
            $this->fail('The deletion should fail.');
        } catch (RuntimeException $e) {
            $this->assertSame('thumbnail locked', $e->getMessage());
        }

        // The upload row's deletion rolled back with its thumbnail's.
        $this->assertSame(2, Upload::query()->count());
        Storage::disk('local')->assertExists($upload->path);
        Storage::disk('local')->assertExists($thumbnail->path);
    }

    public function test_a_failed_processed_image_keeps_no_preserved_original(): void
    {
        $this->requiresGd();
        Upload::creating(function (Upload $creating) {
            if ($creating->original_id !== null) {
                throw new RuntimeException('cannot save');
            }
        });

        try {
            Uploader::upload($this->image('photo.jpg'), [
                'processing' => \Pharaonic\Laravel\Uploader\Processing\Image::make()->resize(maxWidth: 200)->preserveOriginal(),
            ]);
            $this->fail('The upload should fail.');
        } catch (RuntimeException $e) {
            $this->assertSame('cannot save', $e->getMessage());
        }

        $this->assertSame(0, Upload::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }
}
