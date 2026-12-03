<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Uploader\Actions;

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Pharaonic\Laravel\Uploader\Exceptions\ProcessingUnavailableException;
use Pharaonic\Laravel\Uploader\Facades\Uploader;
use Pharaonic\Laravel\Uploader\Jobs\ProcessUpload;
use Pharaonic\Laravel\Uploader\Models\Upload;
use Pharaonic\Laravel\Uploader\Processing\Audio;
use Pharaonic\Laravel\Uploader\Processing\Image;
use Pharaonic\Laravel\Uploader\Processing\ImageProcessor;
use Pharaonic\Laravel\Uploader\Processing\MediaProcessor;
use Pharaonic\Laravel\Uploader\Processing\Video;
use Pharaonic\Laravel\Uploader\Support\Events;
use Pharaonic\Laravel\Uploader\Support\Messages;
use Pharaonic\Laravel\Uploader\Support\Resolve;
use Pharaonic\Laravel\Uploader\Support\Transactions;
use ReflectionClass;
use Throwable;

/**
 * Stores an upload: its file, record, thumbnail and processing.
 *
 * @internal
 */
class CreateFile
{
    /**
     * Handle the action.
     *
     * @param  array<mixed>  $options
     *
     * @throws InvalidArgumentException if an option is invalid or does not fit the file.
     * @throws ProcessingUnavailableException if requested processing cannot run here.
     */
    public function handle(UploadedFile $file, array $options = []): Upload
    {
        $mime = (string) $file->getMimeType();
        $processing = $this->processingOptions($options, $mime);
        unset($options['processing']);

        if ($processing instanceof Image) {
            return $this->handleImage($file, $mime, $processing, $options);
        }

        if ($processing !== null && $processing->processes()) {
            return $this->handleMedia($file, $mime, $processing, $options);
        }

        return $this->store($file, $mime, $options);
    }

    /**
     * Generate a hash no upload has yet.
     */
    public static function newHash(): string
    {
        do {
            $hash = Str::random(67);
        } while (Upload::query()->where('hash', $hash)->exists());

        return $hash;
    }

    /**
     * Store the file and its record, with its thumbnail when the `thumbnail` option asks for one.
     *
     * The stored files are deleted again if the record cannot be saved, or if the
     * transaction the upload ran in rolls back.
     *
     * @param  array<mixed>  $options
     * @param  array<string, mixed>  $attributes  Extra attributes of the record.
     */
    protected function store(UploadedFile $file, string $mime, array $options, array $attributes = []): Upload
    {
        $thumbnail = $this->wantsThumbnail($mime, $options) ? $this->thumbnailOptions($options) : null;

        if ($thumbnail !== null) {
            (new ImageProcessor)->assertPixels((string) $file->getRealPath());
        }

        $disk = $this->disk($options);
        $visibility = $this->visibility($disk, $options);
        $path = $this->path($options);

        // The thumbnail's record and this one are written together or not at all;
        // the stored files are deleted if the transaction rolls back.
        /** @var Upload $upload */
        $upload = (new Upload)->getConnection()->transaction(function () use ($file, $mime, $options, $attributes, $thumbnail, $disk, $visibility, $path) {
            return $this->storeRecord($file, $mime, $options, $attributes, $thumbnail, $disk, $visibility, $path);
        });

        return $upload;
    }

    /**
     * Store the file, its thumbnail and its record, inside store()'s transaction.
     *
     * @param  array<mixed>  $options
     * @param  array<string, mixed>  $attributes
     * @param  array{ratio: bool, width: int|null, height: int|null}|null  $thumbnailOptions
     */
    private function storeRecord(UploadedFile $file, string $mime, array $options, array $attributes, ?array $thumbnailOptions, string $disk, ?string $visibility, string $path): Upload
    {
        $hash = $this->generateHash($file);
        $name = $hash.'.'.$file->extension();

        $file->storeAs($path, $name, array_filter([
            'disk' => $disk,
            'visibility' => $visibility,
        ]));

        $this->transactions()->afterRollback(
            (new Upload)->getConnection(),
            fn () => Storage::disk($disk)->delete($path.$name)
        );

        $thumbnail = null;

        if ($thumbnailOptions !== null) {
            unset($options['thumbnail']);

            try {
                $thumbnail = $this->uploadThumbnail($file, $thumbnailOptions, $options);
            } catch (Throwable $e) {
                Storage::disk($disk)->delete($path.$name);

                throw $e;
            }
        }

        $upload = new Upload([
            'thumbnail_id' => $thumbnail?->id,
            'hash' => $hash,
            'disk' => $disk,
            'visibility' => $visibility,
            'path' => $path.$name,
            'extension' => $file->extension(),
            'name' => $file->getClientOriginalName(),
            'mime' => $mime,
            'size' => $file->getSize(),
        ]);
        $upload->forceFill($attributes);

        try {
            $upload->save();
        } catch (Throwable $e) {
            // The thumbnail's record and file go with the transaction's rollback.
            Storage::disk($disk)->delete($path.$name);

            throw $e;
        }

        return $upload;
    }

    /**
     * Upload an image with Image processing: re-encode it and make its thumbnail when asked.
     *
     * @param  array<mixed>  $options
     */
    protected function handleImage(UploadedFile $file, string $mime, Image $image, array $options): Upload
    {
        $data = $image->toArray();
        $processor = new ImageProcessor;

        if (! $processor->readable($mime)) {
            if ($image->edits() || $data['thumbnail'] !== false) {
                throw ProcessingUnavailableException::unsupportedImageType($mime);
            }

            return $this->store($file, $mime, $options);
        }

        $path = (string) $file->getRealPath();
        $processor->assertPixels($path);

        $thumbnail = $data['thumbnail'] === false ? null : ($data['thumbnail'] ?? $this->defaultThumbnail());
        $withThumbnail = $thumbnail === null ? $options : ['thumbnail' => $thumbnail] + $options;
        $processing = ['type' => 'image', 'options' => $data, 'error' => null];

        if (! $image->edits()) {
            return $this->store($file, $mime, $withThumbnail, ['metadata' => $this->imageMetadata($path, false)]);
        }

        if ($processor->animated($path, $mime)) {
            // Re-encoding would keep only the first frame: store the animation as it is.
            return $this->store($file, $mime, $withThumbnail, [
                'status' => Upload::STATUS_SKIPPED,
                'processing' => $processing + ['reason' => 'animated'],
                'metadata' => $this->imageMetadata($path, true),
            ]);
        }

        $edited = $processor->edit($path, $mime, $data);

        try {
            $name = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME).'.'.$edited['extension'];
            $editedFile = new UploadedFile($edited['path'], $name, null, null, true);

            // The original and the processed image are stored together or not at all.
            /** @var Upload $upload */
            $upload = (new Upload)->getConnection()->transaction(function () use ($data, $file, $mime, $options, $editedFile, $withThumbnail, $processing, $edited) {
                $original = $data['preserve_original'] ? $this->store($file, $mime, $options) : null;

                return $this->store($editedFile, (string) $editedFile->getMimeType(), $withThumbnail, [
                    'original_id' => $original?->id,
                    'status' => Upload::STATUS_COMPLETED,
                    'processing' => $processing,
                    'metadata' => $this->imageMetadata($edited['path'], false),
                ]);
            });

            return $upload;
        } finally {
            @unlink($edited['path']);
        }
    }

    /**
     * Upload a video or audio file for FFmpeg processing: probe it, store the
     * original as `pending`, then process it on the queue once the transaction
     * commits, or right away when synchronous.
     *
     * @param  array<mixed>  $options
     */
    protected function handleMedia(UploadedFile $file, string $mime, Video|Audio $media, array $options): Upload
    {
        $processor = Resolve::make(MediaProcessor::class);
        $metadata = $processor->prepare($file, $media);

        $processing = [
            'type' => $media instanceof Video ? 'video' : 'audio',
            'options' => $media->toArray(),
            'error' => null,
        ];

        if (is_string($options['path'] ?? null) && $options['path'] !== '') {
            // The thumbnail made on the queue goes under the same `path` option.
            $processing['path'] = $options['path'];
        }

        if (! Resolve::make(Events::class)->enabled()) {
            // Uploaded with events off: its processing, even on the queue, dispatches none.
            $processing['events'] = false;
        }

        $upload = $this->store($file, $mime, $options, [
            'status' => Upload::STATUS_PENDING,
            'processing' => $processing,
            'metadata' => $metadata,
        ]);

        if ($processor->synchronous($media)) {
            try {
                $processor->process($upload->id);
            } catch (Throwable $e) {
                // The caller never receives this upload: do not leave it behind.
                $upload->delete();

                throw $e;
            }

            return $upload->refresh();
        }

        $id = $upload->id;

        $this->transactions()->afterCommit($upload->getConnection(), function () use ($id, $processor) {
            try {
                Resolve::make(Dispatcher::class)->dispatch(new ProcessUpload($id));
            } catch (Throwable $e) {
                $processor->fail($id, $e);
                $processor->report($e);
            }
        });

        return $upload;
    }

    /**
     * Get the processing options, checked against the file type.
     *
     * @param  array<mixed>  $options
     *
     * @throws InvalidArgumentException
     */
    protected function processingOptions(array $options, string $mime): Image|Video|Audio|null
    {
        $processing = $options['processing'] ?? null;

        if ($processing === null) {
            return null;
        }

        if (! $processing instanceof Image && ! $processing instanceof Video && ! $processing instanceof Audio) {
            throw new InvalidArgumentException(Messages::get('processing_type'));
        }

        if (isset($options['thumbnail'])) {
            throw new InvalidArgumentException(Messages::get('processing_and_thumbnail'));
        }

        $type = strtok($mime, '/');
        $fits = $processing instanceof Image
            ? $type === 'image'
            : ($processing instanceof Video ? $type === 'video' : in_array($type, ['audio', 'video'], true));

        if (! $fits) {
            throw new InvalidArgumentException(
                Messages::get('processing_mismatch', ['type' => (new ReflectionClass($processing))->getShortName(), 'mime' => $mime])
            );
        }

        return $processing;
    }

    /**
     * Generate a new Hash.
     */
    protected function generateHash(UploadedFile $file): string
    {
        $hash = Str::random(27).pathinfo($file->hashName(), PATHINFO_FILENAME);

        if (Upload::query()->where('hash', $hash)->exists()) {
            return $this->generateHash($file);
        }

        return $hash;
    }

    /**
     * Get the disk name.
     *
     * @param  array<mixed>  $options
     */
    protected function disk(array $options): string
    {
        $disk = $options['disk'] ?? Uploader::options()['disk'] ?? null;

        return is_string($disk) ? $disk : 'local';
    }

    /**
     * Get the visibility, which only applies to non-local drivers.
     *
     * @param  array<mixed>  $options
     */
    protected function visibility(string $disk, array $options): ?string
    {
        if (Config::get('filesystems.disks.'.$disk.'.driver') === 'local') {
            return null;
        }

        $visibility = $options['visibility'] ?? Uploader::options()['visibility'] ?? null;

        return is_string($visibility) ? $visibility : null;
    }

    /**
     * Get the directory of the file on the disk, ending with a slash.
     *
     * @param  array<mixed>  $options
     */
    protected function path(array $options): string
    {
        $base = Uploader::options()['path'] ?? '';
        $path = trim(is_string($base) ? $base : '', '/').'/';

        $filePath = trim(is_string($options['path'] ?? null) ? $options['path'] : '', '/');

        if ($filePath !== '') {
            $path .= $filePath.'/';
        }

        return $path.date('Y-m-d').'/';
    }

    /**
     * Determine whether a thumbnail should be generated.
     *
     * @param  array<mixed>  $options
     */
    protected function wantsThumbnail(string $mime, array $options): bool
    {
        return isset($options['thumbnail'])
            && str_starts_with($mime, 'image/')
            && $mime !== 'image/svg+xml';
    }

    /**
     * Validate the thumbnail options.
     *
     * @param  array<mixed>  $options
     * @return array{ratio: bool, width: int|null, height: int|null}
     *
     * @throws InvalidArgumentException
     */
    protected function thumbnailOptions(array $options): array
    {
        $thumbnail = is_array($options['thumbnail'] ?? null) ? $options['thumbnail'] : [];

        $width = isset($thumbnail['width']) && is_numeric($thumbnail['width']) ? (int) $thumbnail['width'] : null;
        $height = isset($thumbnail['height']) && is_numeric($thumbnail['height']) ? (int) $thumbnail['height'] : null;

        if (! $width && ! $height) {
            throw new InvalidArgumentException(Messages::get('thumbnail_size'));
        }

        return [
            'ratio' => (bool) ($thumbnail['ratio'] ?? false),
            'width' => $width ?: null,
            'height' => $height ?: null,
        ];
    }

    /**
     * Upload Thumbnail.
     *
     * @param  array{ratio: bool, width: int|null, height: int|null}  $thumbnail
     * @param  array<mixed>  $options
     */
    protected function uploadThumbnail(UploadedFile $file, array $thumbnail, array $options = []): Upload
    {
        $image = (new ImageProcessor)->thumbnail((string) $file->getRealPath(), (string) $file->extension(), $thumbnail);

        try {
            $name = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME).'-thumbnail.'.$file->extension();

            return $this->handle(new UploadedFile($image['path'], $name, $image['mime']), $options);
        } finally {
            @unlink($image['path']);
        }
    }

    /**
     * The thumbnail size from the `thumbnail` config option.
     *
     * @return array{width: int|null, height: int|null, ratio: bool}
     */
    protected function defaultThumbnail(): array
    {
        $config = Config::get('pharaonic.uploader.thumbnail');
        $config = is_array($config) ? $config : [];

        $width = is_numeric($config['width'] ?? null) ? (int) $config['width'] : null;
        $height = is_numeric($config['height'] ?? null) ? (int) $config['height'] : null;

        return [
            'width' => $width === null && $height === null ? 400 : $width,
            'height' => $height,
            'ratio' => (bool) ($config['ratio'] ?? true),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function imageMetadata(string $path, bool $animated): array
    {
        $size = @getimagesize($path);

        return array_filter([
            'width' => $size !== false ? $size[0] : null,
            'height' => $size !== false ? $size[1] : null,
            'animated' => $animated ?: null,
        ], fn ($value) => $value !== null);
    }

    private function transactions(): Transactions
    {
        return Resolve::make(Transactions::class);
    }
}
