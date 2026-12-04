<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Uploader\Events;

use Pharaonic\Laravel\Uploader\Models\Upload;

/**
 * Dispatched once when media processing of an upload fails for good (its last
 * attempt, a synchronous run, or a queue that refused the job).
 *
 * The upload still points to the original file; $message never contains local paths.
 */
final class UploadProcessingFailed
{
    public function __construct(public Upload $upload, public string $message)
    {
    }
}
