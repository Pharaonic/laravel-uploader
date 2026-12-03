<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Uploader\Observers;

use Illuminate\Support\Facades\Storage;
use Pharaonic\Laravel\Uploader\Actions\DeleteFile;
use Pharaonic\Laravel\Uploader\Models\Upload;

class UploadObserver
{
    /**
     * Handle the Upload "updated" event.
     *
     * @return void
     */
    public function updated(Upload $upload)
    {
        if ($upload->wasChanged('visibility') && $upload->visibility !== null) {
            Storage::disk($upload->disk)->setVisibility($upload->path, $upload->visibility);
        }
    }

    /**
     * Handle the Upload "deleted" event: the file goes only once the row is gone.
     *
     * @return void
     */
    public function deleted(Upload $upload)
    {
        (new DeleteFile)->handle($upload);
    }
}
