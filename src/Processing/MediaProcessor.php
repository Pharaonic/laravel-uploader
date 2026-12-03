<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Uploader\Processing;

use Exception;
use Illuminate\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\File;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Pharaonic\Laravel\Uploader\Actions\CreateFile;
use Pharaonic\Laravel\Uploader\Events\UploadProcessed;
use Pharaonic\Laravel\Uploader\Events\UploadProcessingFailed;
use Pharaonic\Laravel\Uploader\Exceptions\ProcessingUnavailableException;
use Pharaonic\Laravel\Uploader\Models\Upload;
use Pharaonic\Laravel\Uploader\Support\Events;
use Pharaonic\Laravel\Uploader\Support\Messages;
use Pharaonic\Laravel\Uploader\Support\Resolve;
use Pharaonic\Laravel\Uploader\Support\Transactions;
use RuntimeException;
use Throwable;

/**
 * Plans and runs FFmpeg processing of video and audio uploads.
 *
 * @internal
 */
class MediaProcessor
{
    /**
     * FFmpeg encoders per codec, in order of preference.
     */
    private const VIDEO_ENCODERS = [
        'h264' => ['libx264'],
        'h265' => ['libx265'],
        'vp9' => ['libvpx-vp9'],
        'av1' => ['libsvtav1', 'libaom-av1'],
    ];

    /**
     * The CRF used when a codec is re-encoded without compress() or bitrate().
     */
    private const DEFAULT_CRF = ['h264' => 23, 'h265' => 28, 'vp9' => 32, 'av1' => 32];

    /**
     * FFmpeg muxer per video container.
     */
    private const VIDEO_MUXERS = ['mp4' => 'mp4', 'mov' => 'mov', 'mkv' => 'matroska', 'webm' => 'webm'];

    /**
     * FFmpeg encoder and muxer per audio format.
     */
    private const AUDIO_FORMATS = [
        'mp3' => ['libmp3lame', 'mp3'],
        'aac' => ['aac', 'adts'],
        'm4a' => ['aac', 'ipod'],
        'ogg' => ['libvorbis', 'ogg'],
        'opus' => ['libopus', 'opus'],
        'wav' => ['pcm_s16le', 'wav'],
        'flac' => ['flac', 'flac'],
    ];

    /**
     * Audio formats by file extension.
     */
    private const AUDIO_EXTENSIONS = [
        'mp3' => 'mp3', 'aac' => 'aac', 'm4a' => 'm4a', 'ogg' => 'ogg', 'oga' => 'ogg',
        'opus' => 'opus', 'wav' => 'wav', 'flac' => 'flac', 'mpga' => 'mp3',
    ];

    public function __construct(private Ffmpeg $ffmpeg)
    {
    }

    /**
     * Check an upload before it is stored, and probe it.
     *
     * @return array<string, mixed> The media metadata.
     *
     * @throws ProcessingUnavailableException if FFmpeg, FFprobe or an encoder is missing.
     * @throws InvalidArgumentException if the options conflict or the file is not that kind of media.
     */
    public function prepare(UploadedFile $file, Video|Audio $options): array
    {
        $options->validate();
        $this->ffmpeg->assertAvailable();

        $probe = $this->probe((string) $file->getRealPath());
        $metadata = $this->metadata($probe);
        $extension = strtolower((string) $file->extension());

        if ($options instanceof Video) {
            if (! isset($metadata['width'])) {
                throw new InvalidArgumentException(Messages::get('video_stream_missing'));
            }

            $this->assertFramePixels($probe);

            if ($options->edits()) {
                $this->videoPlan($options, $extension, $metadata);
            }

            if ($options->toArray()['thumbnail'] !== null) {
                $this->ffmpeg->assertEncoder('mjpeg');
            }
        } else {
            if (! isset($metadata['audio_codec'])) {
                throw new InvalidArgumentException(Messages::get('audio_stream_missing'));
            }

            $this->audioPlan($options, $extension);
        }

        return $metadata;
    }

    /**
     * Determine whether the options ask to process during the upload.
     */
    public function synchronous(Video|Audio $options): bool
    {
        $synchronous = $options->toArray()['synchronous'];

        return $synchronous ?? (bool) Config::get('pharaonic.uploader.processing.sync', false);
    }

    /**
     * Process a pending upload: claim it, run FFmpeg, then swap the result in.
     *
     * Retries are safe: a completed or deleted upload is left alone, and the original
     * stays the stored file until the result is complete. On a failure that will be
     * retried the upload goes back to `pending`; on the last one, or on invalid input,
     * it becomes `failed`.
     *
     * @throws Throwable when processing fails.
     */
    public function process(int $id, bool $lastAttempt = true): void
    {
        if (! $this->claim($id)) {
            return;
        }

        /** @var Upload|null $upload */
        $upload = Upload::query()->find($id);

        if ($upload === null) {
            return;
        }

        $temporary = [];
        $created = ['paths' => [], 'thumbnail' => null];

        try {
            $this->run($upload, $temporary, $created);
        } catch (Throwable $e) {
            $this->discard($upload->disk, $created);

            // Invalid input (such as frames over max_pixels) fails at once: a retry cannot fix it.
            if ($lastAttempt || $e instanceof InvalidArgumentException) {
                $this->fail($id, $e);
            } else {
                Upload::query()->whereKey($id)->where('status', Upload::STATUS_PROCESSING)->update(['status' => Upload::STATUS_PENDING]);
            }

            throw $e;
        } finally {
            foreach ($temporary as $path) {
                @unlink($path);
            }
        }
    }

    /**
     * Mark an upload as failed, once, and dispatch UploadProcessingFailed.
     */
    public function fail(int $id, Throwable $e): void
    {
        /** @var Upload|null $upload */
        $upload = Upload::query()->find($id);

        if ($upload === null || in_array($upload->status, [Upload::STATUS_FAILED, Upload::STATUS_COMPLETED], true)) {
            return;
        }

        $message = $this->message($e);
        $processing = is_array($upload->processing) ? $upload->processing : [];
        $processing['error'] = $message;

        $updated = Upload::query()
            ->whereKey($id)
            ->whereNotIn('status', [Upload::STATUS_FAILED, Upload::STATUS_COMPLETED])
            ->update(['status' => Upload::STATUS_FAILED, 'processing' => json_encode($processing)]);

        if ($updated > 0) {
            $upload->refresh();
            $dispatch = $this->dispatchesEvents($upload);

            // Only once the failure is committed: a rolled back one never happened.
            Resolve::make(Transactions::class)->afterCommit($upload->getConnection(), function () use ($dispatch, $upload, $message) {
                if ($dispatch) {
                    Event::dispatch(new UploadProcessingFailed($upload, $message));
                }
            });
        }
    }

    /**
     * Determine whether the events of this upload's processing are dispatched:
     * the `events` switch and withoutEvents() scopes, now and when it was uploaded.
     */
    private function dispatchesEvents(Upload $upload): bool
    {
        $processing = is_array($upload->processing) ? $upload->processing : [];

        return ($processing['events'] ?? true) !== false && Resolve::make(Events::class)->enabled();
    }

    /**
     * Report a failure that happened outside the job, such as a queue that refused it.
     */
    public function report(Throwable $e): void
    {
        if (Container::getInstance()->bound(ExceptionHandler::class)) {
            // Laravel 6 reports only Exception instances.
            Resolve::make(ExceptionHandler::class)->report($e instanceof Exception ? $e : new RuntimeException($e->getMessage(), 0, $e));
        }
    }

    /**
     * Seconds after which a `processing` upload is taken for abandoned by a worker
     * that died: the longer of the job and FFmpeg timeouts, plus a minute.
     */
    public function staleAfter(): int
    {
        $timeouts = array_map(function (string $key) {
            $value = Config::get('pharaonic.uploader.'.$key);

            return is_numeric($value) && (int) $value > 0 ? (int) $value : 3600;
        }, ['processing.timeout', 'ffmpeg.timeout']);

        return max($timeouts) + 60;
    }

    /**
     * Seconds until a `processing` upload can be claimed again, or null when it
     * is not `processing` (finished, failed, pending or deleted).
     */
    public function busy(int $id): ?int
    {
        /** @var Upload|null $upload */
        $upload = Upload::query()->find($id);

        if ($upload === null || $upload->status !== Upload::STATUS_PROCESSING) {
            return null;
        }

        $touched = $upload->updated_at !== null ? $upload->updated_at->getTimestamp() : 0;

        return max(1, $touched + $this->staleAfter() - Date::now()->getTimestamp());
    }

    /**
     * Atomically move an upload to `processing`. A `processing` upload whose worker
     * died (not touched for longer than staleAfter()) can be claimed again.
     */
    private function claim(int $id): bool
    {
        $stale = Date::now()->subSeconds($this->staleAfter());

        return Upload::query()
            ->whereKey($id)
            ->where(function (Builder $query) use ($stale) {
                $query->where('status', Upload::STATUS_PENDING)
                    ->orWhere(function (Builder $query) use ($stale) {
                        $query->where('status', Upload::STATUS_PROCESSING)->where('updated_at', '<=', $stale);
                    });
            })
            ->update(['status' => Upload::STATUS_PROCESSING, 'updated_at' => Date::now()]) > 0;
    }

    /**
     * @param  array<int, string>  $temporary
     * @param  array{paths: array<int, string>, thumbnail: Upload|null}  $created
     */
    private function run(Upload $upload, array &$temporary, array &$created): void
    {
        $processing = is_array($upload->processing) ? $upload->processing : [];
        $type = $processing['type'] ?? null;
        $optionsArray = is_array($processing['options'] ?? null) ? $processing['options'] : [];

        if ($type !== 'video' && $type !== 'audio') {
            throw new RuntimeException(Messages::get('media_nothing_to_run'));
        }

        $options = $type === 'video' ? Video::fromArray($optionsArray) : Audio::fromArray($optionsArray);
        $options->validate();
        $this->ffmpeg->assertAvailable();

        $source = $temporary[] = $this->download($upload);
        // Probe the stored file again: the limit is checked on what FFmpeg will decode.
        $probe = $this->probe($source);
        $metadata = $this->metadata($probe);

        if ($options instanceof Video) {
            $this->assertFramePixels($probe);
        }
        $output = null;

        if ($options instanceof Video) {
            if ($options->edits()) {
                $plan = $this->videoPlan($options, $upload->extension, $metadata);
                $output = ['path' => $temporary[] = $this->temporary(), 'extension' => $plan['extension']];
                $this->ffmpeg->run($source, [], array_merge($plan['arguments'], ['file:'.$output['path']]));
            }

            $thumbnail = $options->toArray()['thumbnail'];

            if ($thumbnail !== null) {
                $image = $temporary[] = $this->temporary();
                $frame = ['-map', '0:v:0', '-frames:v', '1', '-vf', 'scale=\'min(iw,'.$this->thumbnailWidth($thumbnail['width']).')\':-2', '-c:v', 'mjpeg', '-q:v', '3', '-f', 'image2', 'file:'.$image];

                $this->ffmpeg->run($source, $this->thumbnailSeek($thumbnail['at'], $metadata), $frame);

                if (! $this->written($image)) {
                    // The video stream can end before the container: fall back to the first frame.
                    $this->ffmpeg->run($source, [], $frame);
                }

                $this->assertWritten($image);
                $created['thumbnail'] = (new CreateFile)->handle(
                    new UploadedFile($image, pathinfo($upload->name, PATHINFO_FILENAME).'-thumbnail.jpg', 'image/jpeg', null, true),
                    array_filter([
                        'disk' => $upload->disk,
                        'visibility' => $upload->visibility,
                        'path' => is_string($processing['path'] ?? null) ? $processing['path'] : null,
                    ])
                );
            }
        } else {
            $plan = $this->audioPlan($options, $upload->extension);
            $output = ['path' => $temporary[] = $this->temporary(), 'extension' => $plan['extension']];
            $this->ffmpeg->run($source, [], array_merge($plan['arguments'], ['file:'.$output['path']]));
        }

        $stored = null;

        if ($output !== null) {
            $this->assertWritten($output['path']);
            $outputMetadata = $this->metadata($this->probe($output['path']));
            $stored = $this->store($upload, $output['path'], $output['extension']);
            $created['paths'][] = $stored['path'];
            $stored['metadata'] = $outputMetadata;
        }

        $this->finish($upload->id, $upload->disk, $stored, $created['thumbnail'], $options->toArray()['preserve_original']);
    }

    /**
     * Swap the processed file in, under a row lock, unless the upload changed meanwhile.
     *
     * @param  array{path: string, extension: string, mime: string, size: int, metadata?: array<string, mixed>}|null  $stored
     */
    private function finish(int $id, string $disk, ?array $stored, ?Upload $thumbnail, bool $preserveOriginal): void
    {
        $connection = (new Upload)->getConnection();
        $obsolete = [];

        $finished = $connection->transaction(function () use ($id, $stored, $thumbnail, $preserveOriginal, &$obsolete) {
            /** @var Upload|null $upload */
            $upload = Upload::query()->lockForUpdate()->find($id);

            if ($upload === null || $upload->status !== Upload::STATUS_PROCESSING) {
                return null;
            }

            $previousThumbnail = $thumbnail !== null ? $upload->thumbnail : null;
            $processing = is_array($upload->processing) ? $upload->processing : [];
            $processing['error'] = null;

            if ($stored !== null) {
                if ($preserveOriginal) {
                    $original = new Upload([
                        'hash' => CreateFile::newHash(),
                        'disk' => $upload->disk,
                        'visibility' => $upload->visibility,
                        'path' => $upload->path,
                        'extension' => $upload->extension,
                        'name' => $upload->name,
                        'mime' => $upload->mime,
                        'size' => $upload->size,
                    ]);
                    $original->metadata = $upload->metadata;
                    $original->save();

                    $upload->original_id = $original->id;
                } else {
                    $obsolete[] = $upload->path;
                }

                $upload->fill([
                    'path' => $stored['path'],
                    'extension' => $stored['extension'],
                    'mime' => $stored['mime'],
                    'size' => $stored['size'],
                    'name' => pathinfo($upload->name, PATHINFO_FILENAME).'.'.$stored['extension'],
                ]);
                $upload->metadata = $stored['metadata'] ?? $upload->metadata;
            }

            if ($thumbnail !== null) {
                $upload->thumbnail_id = $thumbnail->id;
            }

            $upload->status = Upload::STATUS_COMPLETED;
            $upload->processing = $processing;
            $upload->save();

            if ($thumbnail !== null && $previousThumbnail !== null && $previousThumbnail->id !== $thumbnail->id) {
                $previousThumbnail->delete();
            }

            return $upload;
        });

        if (! $finished instanceof Upload) {
            // Deleted or changed while processing: drop what this run created.
            $this->discard($disk, [
                'paths' => $stored !== null ? [$stored['path']] : [],
                'thumbnail' => $thumbnail,
            ]);

            return;
        }

        $transactions = Resolve::make(Transactions::class);
        $dispatch = $this->dispatchesEvents($finished);

        if ($stored !== null) {
            // Processing during a caller's transaction: its rollback restores the original row.
            $transactions->afterRollback($connection, fn () => Storage::disk($disk)->delete($stored['path']));
        }

        $transactions->afterCommit($connection, function () use ($obsolete, $finished, $dispatch) {
            foreach ($obsolete as $path) {
                Storage::disk($finished->disk)->delete($path);
            }

            if ($dispatch) {
                Event::dispatch(new UploadProcessed($finished));
            }
        });
    }

    /**
     * Build the FFmpeg output arguments of a video.
     *
     * @param  array<string, mixed>  $metadata
     * @return array{arguments: array<int, string>, extension: string}
     *
     * @throws InvalidArgumentException|ProcessingUnavailableException
     */
    private function videoPlan(Video $video, string $extension, array $metadata): array
    {
        $options = $video->toArray();
        $extension = strtolower($extension) === 'm4v' ? 'mp4' : strtolower($extension);

        $format = $options['format']
            ?? (isset(Video::CONTAINERS[$extension]) ? $extension : ($options['codec'] === 'vp9' ? 'webm' : 'mp4'));
        $codec = $options['codec'] ?? ($format === 'webm' ? 'vp9' : 'h264');

        if (! in_array($codec, Video::CONTAINERS[$format], true)) {
            throw new InvalidArgumentException(Messages::get('video_format_codec', ['format' => $format, 'codec' => $codec]));
        }

        if ($options['crf'] !== null && $options['crf'] > Video::MAX_CRF[$codec]) {
            throw new InvalidArgumentException(Messages::get('video_codec_crf', ['codec' => $codec, 'max' => Video::MAX_CRF[$codec]]));
        }

        $encoder = $this->videoEncoder($codec);
        $arguments = ['-map', '0:v:0'];

        if ($options['resize'] !== null) {
            $width = $options['resize']['max_width'] ?? 1000000;
            $height = $options['resize']['max_height'] ?? 1000000;
            $arguments[] = '-vf';
            $arguments[] = 'scale=w=\'min(iw,'.$width.')\':h=\'min(ih,'.$height.')\':force_original_aspect_ratio=decrease,scale=trunc(iw/2)*2:trunc(ih/2)*2';
        }

        array_push($arguments, '-c:v', $encoder, '-pix_fmt', 'yuv420p');

        if ($options['bitrate'] !== null) {
            array_push($arguments, '-b:v', $options['bitrate'].'k');
        } else {
            array_push($arguments, '-crf', (string) ($options['crf'] ?? self::DEFAULT_CRF[$codec]));

            if ($codec === 'vp9' || $encoder === 'libaom-av1') {
                array_push($arguments, '-b:v', '0');
            }
        }

        if ($encoder === 'libaom-av1') {
            array_push($arguments, '-cpu-used', '6', '-row-mt', '1');
        }

        if ($options['frame_rate'] !== null) {
            array_push($arguments, '-r', (string) $options['frame_rate']);
        }

        if ($options['mute'] || ! isset($metadata['audio_codec'])) {
            $arguments[] = '-an';
        } else {
            $audio = $format === 'webm' ? 'libopus' : 'aac';
            $this->ffmpeg->assertEncoder($audio);
            array_push($arguments, '-map', '0:a:0', '-c:a', $audio, '-b:a', $format === 'webm' ? '96k' : '128k');
        }

        if ($format === 'mp4' || $format === 'mov') {
            array_push($arguments, '-movflags', '+faststart');
        }

        array_push($arguments, '-f', self::VIDEO_MUXERS[$format]);

        return ['arguments' => $arguments, 'extension' => $format];
    }

    /**
     * Build the FFmpeg output arguments of an audio file.
     *
     * @return array{arguments: array<int, string>, extension: string}
     *
     * @throws InvalidArgumentException|ProcessingUnavailableException
     */
    private function audioPlan(Audio $audio, string $extension): array
    {
        $options = $audio->toArray();
        $format = $options['format'] ?? self::AUDIO_EXTENSIONS[strtolower($extension)] ?? null;

        if ($format === null) {
            throw new InvalidArgumentException(Messages::get('audio_needs_format', ['extension' => $extension]));
        }

        if ($options['bitrate'] !== null && in_array($format, ['wav', 'flac'], true)) {
            throw new InvalidArgumentException(Messages::get('audio_lossless_bitrate', ['format' => $format]));
        }

        [$encoder, $muxer] = self::AUDIO_FORMATS[$format];
        $this->ffmpeg->assertEncoder($encoder);

        $arguments = ['-vn', '-map', '0:a:0', '-c:a', $encoder];

        if ($options['bitrate'] !== null) {
            array_push($arguments, '-b:a', $options['bitrate'].'k');
        }

        if ($options['sample_rate'] !== null) {
            array_push($arguments, '-ar', (string) $options['sample_rate']);
        }

        if ($options['channels'] !== null) {
            array_push($arguments, '-ac', (string) $options['channels']);
        }

        array_push($arguments, '-f', $muxer);

        return ['arguments' => $arguments, 'extension' => $format];
    }

    /**
     * @throws ProcessingUnavailableException
     */
    private function videoEncoder(string $codec): string
    {
        $available = $this->ffmpeg->encoders();

        foreach (self::VIDEO_ENCODERS[$codec] as $encoder) {
            if (in_array($encoder, $available, true)) {
                return $encoder;
            }
        }

        throw ProcessingUnavailableException::missingEncoder(self::VIDEO_ENCODERS[$codec][0]);
    }

    /**
     * @return array{format: array<string, mixed>, streams: array<int, array<mixed>>}
     *
     * @throws InvalidArgumentException if FFprobe cannot read it as media.
     */
    private function probe(string $path): array
    {
        try {
            return $this->ffmpeg->probe($path);
        } catch (ProcessingUnavailableException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            throw new InvalidArgumentException(Messages::get('media_unreadable', ['error' => $e->getMessage()]), 0, $e);
        }
    }

    /**
     * Summarize an FFprobe result.
     *
     * @param  array{format: array<string, mixed>, streams: array<int, array<mixed>>}  $probe
     * @return array<string, mixed>
     */
    private function metadata(array $probe): array
    {
        $metadata = [];
        $duration = $probe['format']['duration'] ?? null;
        $bitrate = $probe['format']['bit_rate'] ?? null;

        if (is_numeric($duration)) {
            $metadata['duration'] = round((float) $duration, 3);
        }

        if (is_numeric($bitrate)) {
            $metadata['bitrate'] = (int) $bitrate;
        }

        foreach ($probe['streams'] as $stream) {
            $type = $stream['codec_type'] ?? null;
            $disposition = is_array($stream['disposition'] ?? null) ? $stream['disposition'] : [];

            if ($type === 'video' && ! isset($metadata['width']) && empty($disposition['attached_pic'])) {
                $metadata['width'] = is_numeric($stream['width'] ?? null) ? (int) $stream['width'] : null;
                $metadata['height'] = is_numeric($stream['height'] ?? null) ? (int) $stream['height'] : null;
                $metadata['video_codec'] = is_string($stream['codec_name'] ?? null) ? $stream['codec_name'] : null;

                $rate = is_string($stream['avg_frame_rate'] ?? null) ? explode('/', $stream['avg_frame_rate']) : [];

                if (count($rate) === 2 && is_numeric($rate[0]) && is_numeric($rate[1]) && (float) $rate[1] > 0) {
                    $metadata['frame_rate'] = round((float) $rate[0] / (float) $rate[1], 3);
                }
            }

            if ($type === 'audio' && ! isset($metadata['audio_codec'])) {
                $metadata['audio_codec'] = is_string($stream['codec_name'] ?? null) ? $stream['codec_name'] : null;
                $metadata['sample_rate'] = is_numeric($stream['sample_rate'] ?? null) ? (int) $stream['sample_rate'] : null;
                $metadata['channels'] = is_numeric($stream['channels'] ?? null) ? (int) $stream['channels'] : null;
            }
        }

        return $metadata;
    }

    /**
     * Seek to the thumbnail time: as asked, else 1 second (or the middle of a
     * shorter video). A time at or past the end seeks back from the end instead.
     *
     * @param  array<string, mixed>  $metadata
     * @return array<int, string>
     */
    private function thumbnailSeek(?float $at, array $metadata): array
    {
        $duration = is_numeric($metadata['duration'] ?? null) ? (float) $metadata['duration'] : null;
        $time = $at ?? ($duration !== null ? min(1.0, $duration / 2) : 0.0);

        if ($duration !== null && $time >= $duration) {
            return ['-sseof', '-'.number_format(min(1.0, $duration / 2), 3, '.', '')];
        }

        return ['-ss', number_format($time, 3, '.', '')];
    }

    /**
     * Reject a video whose frames, in any of its video streams (cover art included),
     * have more pixels than `max_pixels` allows, or whose frame size is unknown.
     * FFmpeg itself also refuses such frames (see Ffmpeg::pixelLimit()).
     *
     * @param  array{format: array<string, mixed>, streams: array<int, array<mixed>>}  $probe
     *
     * @throws InvalidArgumentException
     */
    private function assertFramePixels(array $probe): void
    {
        $max = Ffmpeg::maxPixels();

        if ($max === null) {
            return;
        }

        foreach ($probe['streams'] as $stream) {
            if (($stream['codec_type'] ?? null) !== 'video') {
                continue;
            }

            $width = $stream['width'] ?? null;
            $height = $stream['height'] ?? null;

            if (! is_int($width) || ! is_int($height) || $width < 1 || $height < 1) {
                throw new InvalidArgumentException(Messages::get('video_frame_size_unreadable'));
            }

            if ($width * $height > $max) {
                throw new InvalidArgumentException(Messages::get('video_frames_too_large', ['max' => $max]));
            }
        }
    }

    private function thumbnailWidth(?int $width): int
    {
        $default = Config::get('pharaonic.uploader.thumbnail.width');

        return $width ?? (is_numeric($default) && (int) $default > 0 ? (int) $default : 400);
    }

    /**
     * Copy the stored original to a local temporary file.
     */
    private function download(Upload $upload): string
    {
        $filesystem = Storage::disk($upload->disk);

        try {
            $stream = $filesystem->exists($upload->path) ? $filesystem->readStream($upload->path) : null;
        } catch (Throwable $e) {
            $stream = null;
        }

        if (! is_resource($stream)) {
            throw new RuntimeException(Messages::get('media_original_missing'));
        }

        $path = $this->temporary();
        $target = fopen($path, 'wb');

        if ($target === false) {
            fclose($stream);

            throw new RuntimeException(Messages::get('media_temporary_write'));
        }

        stream_copy_to_stream($stream, $target);
        fclose($stream);
        fclose($target);

        return $path;
    }

    /**
     * Store a processed file next to the original.
     *
     * @return array{path: string, extension: string, mime: string, size: int}
     */
    private function store(Upload $upload, string $path, string $extension): array
    {
        $directory = trim(str_replace('\\', '/', dirname($upload->path)), '/');
        $name = $upload->hash.'-'.Str::lower(Str::random(8)).'.'.$extension;

        $filesystem = Storage::disk($upload->disk);

        if (! $filesystem instanceof FilesystemAdapter) {
            throw new RuntimeException(Messages::get('media_disk', ['disk' => $upload->disk]));
        }

        $stored = $filesystem->putFileAs(
            $directory === '' || $directory === '.' ? '/' : $directory,
            new File($path),
            $name,
            array_filter(['visibility' => $upload->visibility])
        );

        if (! is_string($stored)) {
            throw new RuntimeException(Messages::get('media_store_failed'));
        }

        return [
            'path' => $stored,
            'extension' => $extension,
            'mime' => (string) (new UploadedFile($path, $name, null, null, true))->getMimeType(),
            'size' => (int) filesize($path),
        ];
    }

    private function assertWritten(string $path): void
    {
        if (! $this->written($path)) {
            throw new RuntimeException(Messages::get('media_no_output'));
        }
    }

    private function written(string $path): bool
    {
        clearstatcache(true, $path);

        return is_file($path) && (int) filesize($path) > 0;
    }

    /**
     * Delete what a failed or abandoned run stored.
     *
     * @param  array{paths: array<int, string>, thumbnail: Upload|null}  $created
     */
    private function discard(string $disk, array $created): void
    {
        try {
            foreach ($created['paths'] as $path) {
                Storage::disk($disk)->delete($path);
            }

            $created['thumbnail']?->delete();
        } catch (Throwable $e) {
            $this->report($e);
        }
    }

    private function message(Throwable $e): string
    {
        $message = str_replace(sys_get_temp_dir(), '<tmp>', $e->getMessage());

        return Str::limit($message, 500);
    }

    private function temporary(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'pharaonic-media-');

        if ($path === false) {
            throw new RuntimeException(Messages::get('media_temporary'));
        }

        return $path;
    }
}
