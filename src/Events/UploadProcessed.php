<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Uploader\Events;

use Pharaonic\Laravel\Uploader\Models\Upload;

/**
 * Dispatched when media processing of an upload completes, after its transaction commits.
 *
 * The upload already points to the processed file.
 */
final class UploadProcessed
{
    public function __construct(public Upload $upload)
    {
    }
}
