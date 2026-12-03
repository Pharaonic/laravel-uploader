<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Uploader\Observers;

use Illuminate\Support\Facades\Storage;
use Pharaonic\Laravel\Uploader\Actions\DeleteFile;
use Pharaonic\Laravel\Uploader\Models\Upload;

/**
 * @internal
 */
class UploadObserver
{
    /**
     * Handle the Upload "updated" event.
     */
    public function updated(Upload $upload): void
    {
        if ($upload->wasChanged('visibility') && $upload->visibility !== null) {
            Storage::disk($upload->disk)->setVisibility($upload->path, $upload->visibility);
        }
    }

    /**
     * Handle the Upload "deleted" event: the file goes only once the row is gone.
     */
    public function deleted(Upload $upload): void
    {
        (new DeleteFile)->handle($upload);
    }
}
