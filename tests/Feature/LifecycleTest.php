<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Pharaonic\Laravel\Uploader\Facades\Uploader;
use Pharaonic\Laravel\Uploader\Models\Upload;
use Pharaonic\Laravel\Uploader\Processing\Image;

beforeEach(function () {
    Storage::fake('local');
});

test('deleting an upload deletes its file and thumbnail', function () {
    $upload = Uploader::upload($this->image('photo.jpg'), ['thumbnail' => ['width' => 100]]);
    $thumbnail = $upload->thumbnail;
    $this->assertInstanceOf(Upload::class, $thumbnail);

    $upload->delete();

    Storage::disk('local')->assertMissing($upload->path);
    Storage::disk('local')->assertMissing($thumbnail->path);
    $this->assertSame(0, Upload::query()->count());
});

test('a deletion that rolls back keeps the files', function () {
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
});

test('a deletion inside a transaction deletes the file after commit', function () {
    $upload = Uploader::upload($this->realFile('notes.txt', 'Hello'));

    DB::transaction(function () use ($upload) {
        $upload->delete();

        Storage::disk('local')->assertExists($upload->path);
    });

    Storage::disk('local')->assertMissing($upload->path);
});

test('an upload inside a transaction that rolls back deletes its files', function () {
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
});

test('a record that cannot be saved leaves no file or thumbnail', function () {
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
});

test('a failed related deletion keeps the upload and every file', function () {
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
});

test('a failed processed image keeps no preserved original', function () {
    $this->requiresGd();
    Upload::creating(function (Upload $creating) {
        if ($creating->original_id !== null) {
            throw new RuntimeException('cannot save');
        }
    });

    try {
        Uploader::upload($this->image('photo.jpg'), [
            'processing' => Image::make()->resize(maxWidth: 200)->preserveOriginal(),
        ]);
        $this->fail('The upload should fail.');
    } catch (RuntimeException $e) {
        $this->assertSame('cannot save', $e->getMessage());
    }

    $this->assertSame(0, Upload::query()->count());
    $this->assertSame([], Storage::disk('local')->allFiles());
});
