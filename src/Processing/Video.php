<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Uploader\Processing;

use InvalidArgumentException;
use Pharaonic\Laravel\Uploader\Support\Messages;

/**
 * Video processing options, run by FFmpeg after the original is stored.
 *
 * Every method returns a new instance. Nothing is processed unless a method asks
 * for it. Processing runs on the queue unless synchronous() is called or the
 * `processing.sync` option of the uploader config is true.
 */
final class Video
{
    /**
     * Containers a video can be converted to, with the codecs each accepts.
     */
    public const CONTAINERS = [
        'mp4' => ['h264', 'h265', 'av1'],
        'mov' => ['h264', 'h265'],
        'mkv' => ['h264', 'h265', 'vp9', 'av1'],
        'webm' => ['vp9', 'av1'],
    ];

    /**
     * The highest CRF each codec accepts.
     */
    public const MAX_CRF = ['h264' => 51, 'h265' => 51, 'vp9' => 63, 'av1' => 63];

    private ?float $thumbnailAt = null;

    private ?int $thumbnailWidth = null;

    private bool $thumbnail = false;

    private ?int $maxWidth = null;

    private ?int $maxHeight = null;

    private ?int $crf = null;

    private ?string $codec = null;

    private ?string $format = null;

    private ?int $bitrate = null;

    private ?float $frameRate = null;

    private bool $mute = false;

    private bool $preserveOriginal = false;

    private ?bool $synchronous = null;

    /**
     * Create empty options: nothing is processed.
     */
    public static function make(): self
    {
        return new self;
    }

    /**
     * Restore options from toArray().
     *
     * @param  array<mixed>  $options
     *
     * @throws InvalidArgumentException if an option is invalid.
     */
    public static function fromArray(array $options): self
    {
        $video = new self;
        $thumbnail = $options['thumbnail'] ?? null;

        if (is_array($thumbnail)) {
            $video = $video->thumbnail(self::float($thumbnail['at'] ?? null), self::int($thumbnail['width'] ?? null));
        }

        $resize = $options['resize'] ?? null;

        if (is_array($resize)) {
            $video = $video->resize(self::int($resize['max_width'] ?? null), self::int($resize['max_height'] ?? null));
        }

        $crf = self::int($options['crf'] ?? null);
        $codec = $options['codec'] ?? null;
        $format = $options['format'] ?? null;
        $bitrate = self::int($options['bitrate'] ?? null);
        $frameRate = self::float($options['frame_rate'] ?? null);

        $video = $crf !== null ? $video->compress($crf) : $video;
        $video = is_string($codec) ? $video->codec($codec) : $video;
        $video = is_string($format) ? $video->convert($format) : $video;
        $video = $bitrate !== null ? $video->bitrate($bitrate) : $video;
        $video = $frameRate !== null ? $video->frameRate($frameRate) : $video;

        $synchronous = $options['synchronous'] ?? null;

        return $video
            ->mute((bool) ($options['mute'] ?? false))
            ->preserveOriginal((bool) ($options['preserve_original'] ?? false))
            ->synchronous(is_bool($synchronous) ? $synchronous : null);
    }

    /**
     * Extract a JPEG thumbnail at the given second (default: 1 second, or the middle
     * of a shorter video), with the given width (default: the configured thumbnail width).
     *
     * A time past the end of the video is moved to its last frame.
     *
     * @throws InvalidArgumentException if the time is negative or the width is below 1.
     */
    public function thumbnail(?float $at = null, ?int $width = null): self
    {
        if ($at !== null && $at < 0) {
            throw new InvalidArgumentException(Messages::get('video_thumbnail_time'));
        }

        if ($width !== null && $width < 1) {
            throw new InvalidArgumentException(Messages::get('video_thumbnail_width'));
        }

        $clone = clone $this;
        $clone->thumbnail = true;
        $clone->thumbnailAt = $at;
        $clone->thumbnailWidth = $width;

        return $clone;
    }

    /**
     * Do not extract a thumbnail.
     */
    public function withoutThumbnail(): self
    {
        $clone = clone $this;
        $clone->thumbnail = false;
        $clone->thumbnailAt = null;
        $clone->thumbnailWidth = null;

        return $clone;
    }

    /**
     * Fit the video inside the given bounds, keeping its aspect ratio, without enlarging it.
     *
     * @throws InvalidArgumentException if no bound is given or a bound is below 2.
     */
    public function resize(?int $maxWidth = null, ?int $maxHeight = null): self
    {
        if ($maxWidth === null && $maxHeight === null) {
            throw new InvalidArgumentException(Messages::get('video_resize'));
        }

        foreach (['maximum width' => $maxWidth, 'maximum height' => $maxHeight] as $name => $value) {
            if ($value !== null && $value < 2) {
                throw new InvalidArgumentException(Messages::get('video_minimum', ['name' => $name]));
            }
        }

        $clone = clone $this;
        $clone->maxWidth = $maxWidth;
        $clone->maxHeight = $maxHeight;

        return $clone;
    }

    /**
     * Encode with a constant rate factor: lower is better quality and larger files.
     *
     * H.264 and H.265 accept 0–51, VP9 and AV1 0–63. It cannot be combined with bitrate().
     *
     * @throws InvalidArgumentException if the CRF is outside 0–63.
     */
    public function compress(int $crf): self
    {
        if ($crf < 0 || $crf > 63) {
            throw new InvalidArgumentException(Messages::get('video_crf'));
        }

        $clone = clone $this;
        $clone->crf = $crf;

        return $clone;
    }

    /**
     * Encode with the given codec: h264, h265, vp9 or av1.
     *
     * @throws InvalidArgumentException for an unknown codec.
     */
    public function codec(string $codec): self
    {
        $codec = strtolower($codec);

        if (! isset(self::MAX_CRF[$codec])) {
            throw new InvalidArgumentException(Messages::get('video_codec', ['codec' => $codec, 'codecs' => implode(', ', array_keys(self::MAX_CRF))]));
        }

        $clone = clone $this;
        $clone->codec = $codec;

        return $clone;
    }

    /**
     * Convert to another container: mp4, mov, mkv or webm.
     *
     * @throws InvalidArgumentException for an unknown container.
     */
    public function convert(string $format): self
    {
        $format = strtolower($format);

        if (! isset(self::CONTAINERS[$format])) {
            throw new InvalidArgumentException(Messages::get('video_format', ['format' => $format, 'formats' => implode(', ', array_keys(self::CONTAINERS))]));
        }

        $clone = clone $this;
        $clone->format = $format;

        return $clone;
    }

    /**
     * Encode with a target video bitrate, in kilobits per second. It cannot be combined with compress().
     *
     * @throws InvalidArgumentException if the bitrate is below 1.
     */
    public function bitrate(int $kilobits): self
    {
        if ($kilobits < 1) {
            throw new InvalidArgumentException(Messages::get('video_bitrate'));
        }

        $clone = clone $this;
        $clone->bitrate = $kilobits;

        return $clone;
    }

    /**
     * Encode with the given frame rate (frames per second, 1–240).
     *
     * @throws InvalidArgumentException if the frame rate is outside 1–240.
     */
    public function frameRate(float $fps): self
    {
        if ($fps < 1 || $fps > 240) {
            throw new InvalidArgumentException(Messages::get('video_frame_rate'));
        }

        $clone = clone $this;
        $clone->frameRate = $fps;

        return $clone;
    }

    /**
     * Remove the audio track.
     */
    public function mute(bool $mute = true): self
    {
        $clone = clone $this;
        $clone->mute = $mute;

        return $clone;
    }

    /**
     * Keep the original file as its own upload (the processed upload's `original`).
     *
     * It applies only when the video is actually re-encoded.
     */
    public function preserveOriginal(bool $preserve = true): self
    {
        $clone = clone $this;
        $clone->preserveOriginal = $preserve;

        return $clone;
    }

    /**
     * Process during the upload instead of on the queue. Null follows the uploader config.
     */
    public function synchronous(?bool $synchronous = true): self
    {
        $clone = clone $this;
        $clone->synchronous = $synchronous;

        return $clone;
    }

    /**
     * Determine whether the video is re-encoded.
     */
    public function edits(): bool
    {
        return $this->maxWidth !== null
            || $this->maxHeight !== null
            || $this->crf !== null
            || $this->codec !== null
            || $this->format !== null
            || $this->bitrate !== null
            || $this->frameRate !== null
            || $this->mute;
    }

    /**
     * Determine whether anything is processed at all.
     */
    public function processes(): bool
    {
        return $this->edits() || $this->thumbnail;
    }

    /**
     * Check the options that depend on each other.
     *
     * @throws InvalidArgumentException if they conflict.
     */
    public function validate(): self
    {
        if ($this->crf !== null && $this->bitrate !== null) {
            throw new InvalidArgumentException(Messages::get('video_crf_or_bitrate'));
        }

        if ($this->codec !== null && $this->format !== null && ! in_array($this->codec, self::CONTAINERS[$this->format], true)) {
            throw new InvalidArgumentException(Messages::get('video_format_codec', ['format' => (string) $this->format, 'codec' => $this->codec]));
        }

        if ($this->codec !== null && $this->crf !== null && $this->crf > self::MAX_CRF[$this->codec]) {
            throw new InvalidArgumentException(Messages::get('video_codec_crf', ['codec' => $this->codec, 'max' => self::MAX_CRF[$this->codec]]));
        }

        return $this;
    }

    /**
     * Get the options as an array.
     *
     * @return array{thumbnail: array{at: float|null, width: int|null}|null, resize: array{max_width: int|null, max_height: int|null}|null, crf: int|null, codec: string|null, format: string|null, bitrate: int|null, frame_rate: float|null, mute: bool, preserve_original: bool, synchronous: bool|null}
     */
    public function toArray(): array
    {
        return [
            'thumbnail' => $this->thumbnail ? ['at' => $this->thumbnailAt, 'width' => $this->thumbnailWidth] : null,
            'resize' => $this->maxWidth === null && $this->maxHeight === null ? null : [
                'max_width' => $this->maxWidth,
                'max_height' => $this->maxHeight,
            ],
            'crf' => $this->crf,
            'codec' => $this->codec,
            'format' => $this->format,
            'bitrate' => $this->bitrate,
            'frame_rate' => $this->frameRate,
            'mute' => $this->mute,
            'preserve_original' => $this->preserveOriginal,
            'synchronous' => $this->synchronous,
        ];
    }

    private static function int(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    private static function float(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }
}
