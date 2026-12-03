<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Uploader\Actions;

use Illuminate\Support\Facades\Storage;
use Pharaonic\Laravel\Uploader\Models\Upload;
use Pharaonic\Laravel\Uploader\Support\Resolve;
use Pharaonic\Laravel\Uploader\Support\Transactions;

/**
 * @internal
 */
class DeleteFile
{
    /**
     * Delete the thumbnail and original records of a deleted upload, then its
     * file once the deletion is committed.
     *
     * A deletion inside a transaction that rolls back keeps every file.
     */
    public function handle(Upload $file): void
    {
        if ($file->thumbnail_id !== null && $file->thumbnail instanceof Upload) {
            $file->thumbnail->delete();
        }

        if ($file->original_id !== null && $file->original instanceof Upload) {
            $file->original->delete();
        }

        $disk = $file->disk;
        $path = $file->path;

        Resolve::make(Transactions::class)->afterCommit($file->getConnection(), function () use ($disk, $path) {
            $fs = Storage::disk($disk);

            if ($fs->exists($path)) {
                $fs->delete($path);
            }
        });
    }
}
