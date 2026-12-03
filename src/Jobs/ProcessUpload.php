<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Uploader\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Config;
use Pharaonic\Laravel\Uploader\Processing\MediaProcessor;
use Pharaonic\Laravel\Uploader\Support\Resolve;
use Throwable;

/**
 * Processes a video or audio upload with FFmpeg.
 *
 * It carries only the upload id: the options are stored on the upload, so a retry
 * or a re-dispatch by `uploader:process` runs the same work.
 */
class ProcessUpload implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    /**
     * The number of times the job may be attempted.
     *
     * @var int
     */
    public $tries;

    /**
     * The number of seconds the job can run.
     *
     * @var int
     */
    public $timeout;

    /**
     * Seconds to wait before a retry (Laravel 8 and later).
     *
     * @var int
     */
    public $backoff;

    /**
     * Seconds to wait before a retry (Laravel 6 and 7).
     *
     * @var int
     */
    public $retryAfter;

    public function __construct(public int $uploadId)
    {
        $this->tries = max(1, self::option('tries', 3));
        $this->timeout = max(1, self::option('timeout', 3600));
        $this->backoff = $this->retryAfter = max(0, self::option('backoff', 60));

        $connection = Config::get('pharaonic.uploader.processing.connection');
        $queue = Config::get('pharaonic.uploader.processing.queue');

        $this->connection = is_string($connection) ? $connection : null;
        $this->queue = is_string($queue) ? $queue : null;
    }

    /**
     * Run the job.
     *
     * When the upload is still `processing` from an earlier attempt whose worker
     * died, the job is released until that upload can be claimed again.
     *
     * @throws Throwable when processing fails; the queue retries it.
     */
    public function handle(): void
    {
        $processor = $this->processor();
        $processor->process($this->uploadId, $this->attempts() >= $this->tries);

        $delay = $processor->busy($this->uploadId);

        if ($delay !== null) {
            $this->release($delay);
        }
    }

    /**
     * Mark the upload as failed when the queue gives up (including a timeout).
     */
    public function failed(Throwable $e): void
    {
        $this->processor()->fail($this->uploadId, $e);
    }

    private function processor(): MediaProcessor
    {
        return Resolve::make(MediaProcessor::class);
    }

    private static function option(string $key, int $default): int
    {
        $value = Config::get('pharaonic.uploader.processing.'.$key);

        return is_numeric($value) ? (int) $value : $default;
    }
}
