<?php

declare(strict_types=1);

return [
    /**
     * Storage disk (local, public, s3, ...).
     */
    'disk' => env('FILESYSTEM_DISK', env('FILESYSTEM_DRIVER', 'local')),

    /**
     * Dispatch the package's events (UploadProcessed, UploadProcessingFailed).
     * Uploader::withoutEvents() suppresses them for one piece of work.
     */
    'events' => true,

    /**
     * Base path of the uploaded files on the disk.
     */
    'path' => '/',

    /**
     * Expiry time of temporary URLs, in minutes (S3).
     */
    'expire' => 30,

    /**
     * Visibility of the uploaded files (S3).
     */
    'visibility' => 'private',

    /**
     * Include the file extension in the URL (local).
     */
    'extensional' => true,

    /**
     * Controller of the file route.
     */
    'controller' => \Pharaonic\Laravel\Uploader\Http\Controllers\UploadController::class,

    /**
     * URI of the file route (/file/{hash}).
     */
    'uri' => '/file',

    /**
     * Thumbnail size used by Image processing when thumbnail() is not given a
     * size, and the width of video thumbnails. With ratio, the width wins.
     */
    'thumbnail' => [
        'width' => 400,
        'height' => null,
        'ratio' => true,
    ],

    /**
     * Largest image, or video frame, (width × height) that is decoded for a thumbnail
     * or processing. Larger ones are rejected. Null disables the limit.
     */
    'max_pixels' => 50000000,

    /**
     * FFmpeg and FFprobe, needed only for video and audio processing: a name
     * searched on PATH or an absolute path. Timeout is per command, in seconds;
     * threads 0 lets FFmpeg decide.
     */
    'ffmpeg' => [
        'binary' => env('FFMPEG_BINARY', 'ffmpeg'),
        'ffprobe' => env('FFPROBE_BINARY', 'ffprobe'),
        'timeout' => 3600,
        'threads' => 0,
    ],

    /**
     * Video and audio processing jobs. Null connection or queue uses the
     * application default. With sync, processing runs during the upload.
     */
    'processing' => [
        'sync' => false,
        'connection' => null,
        'queue' => null,
        'tries' => 3,
        'backoff' => 60,
        'timeout' => 3600,
    ],
];
