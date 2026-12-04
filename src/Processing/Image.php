<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Uploader\Processing;

use InvalidArgumentException;
use Pharaonic\Laravel\Uploader\Support\Messages;

/**
 * Image processing options, applied synchronously while the image is uploaded.
 *
 * Every method returns a new instance. Nothing is processed unless a method asks
 * for it: thumbnail() with no size uses the `thumbnail` option of the uploader config.
 */
final class Image
{
    /**
     * Formats an image can be converted to.
     */
    public const FORMATS = ['jpg', 'png', 'gif', 'webp', 'avif'];

    private ?int $maxWidth = null;

    private ?int $maxHeight = null;

    private bool $upscale = false;

    private ?int $quality = null;

    private ?string $format = null;

    private bool $preserveOriginal = false;

    /**
     * False for none (the default), null for the configured size.
     *
     * @var array{width: int|null, height: int|null, ratio: bool}|false|null
     */
    private $thumbnail = false;

    /**
     * Create empty options: nothing is processed.
     */
    public static function make(): self
    {
        return new self;
    }

    /**
     * Fit the image inside the given bounds, keeping its aspect ratio.
     *
     * A smaller image is not enlarged unless $upscale is true.
     *
     * @throws InvalidArgumentException if no bound is given or a bound is below 1.
     */
    public function resize(?int $maxWidth = null, ?int $maxHeight = null, bool $upscale = false): self
    {
        if ($maxWidth === null && $maxHeight === null) {
            throw new InvalidArgumentException(Messages::get('image_resize'));
        }

        self::assertPositive('maximum width', $maxWidth);
        self::assertPositive('maximum height', $maxHeight);

        $clone = clone $this;
        $clone->maxWidth = $maxWidth;
        $clone->maxHeight = $maxHeight;
        $clone->upscale = $upscale;

        return $clone;
    }

    /**
     * Re-encode with the given quality (1–100).
     *
     * Lossy formats (JPEG, WebP, AVIF) trade quality for size; PNG maps it to its
     * compression level and GIF ignores it. The output size is never guaranteed.
     *
     * @throws InvalidArgumentException if the quality is outside 1–100.
     */
    public function compress(int $quality): self
    {
        if ($quality < 1 || $quality > 100) {
            throw new InvalidArgumentException(Messages::get('image_quality'));
        }

        $clone = clone $this;
        $clone->quality = $quality;

        return $clone;
    }

    /**
     * Convert to another format: jpg (or jpeg), png, gif, webp or avif.
     *
     * Converting an image with transparency to JPEG fills it with white.
     *
     * @throws InvalidArgumentException for an unknown format.
     */
    public function convert(string $format): self
    {
        $format = strtolower($format) === 'jpeg' ? 'jpg' : strtolower($format);

        if (! in_array($format, self::FORMATS, true)) {
            throw new InvalidArgumentException(Messages::get('image_format', ['format' => $format, 'formats' => implode(', ', self::FORMATS)]));
        }

        $clone = clone $this;
        $clone->format = $format;

        return $clone;
    }

    /**
     * Generate a thumbnail, with the given size or else the configured one.
     *
     * With $ratio, the thumbnail keeps the aspect ratio (width wins when both are given).
     *
     * @throws InvalidArgumentException if a size is below 1.
     */
    public function thumbnail(?int $width = null, ?int $height = null, bool $ratio = true): self
    {
        self::assertPositive('thumbnail width', $width);
        self::assertPositive('thumbnail height', $height);

        $clone = clone $this;
        $clone->thumbnail = $width === null && $height === null
            ? null
            : ['width' => $width, 'height' => $height, 'ratio' => $ratio];

        return $clone;
    }

    /**
     * Do not generate a thumbnail.
     */
    public function withoutThumbnail(): self
    {
        $clone = clone $this;
        $clone->thumbnail = false;

        return $clone;
    }

    /**
     * Keep the original file as its own upload (the processed upload's `original`).
     *
     * It applies only when the image is actually re-encoded.
     */
    public function preserveOriginal(bool $preserve = true): self
    {
        $clone = clone $this;
        $clone->preserveOriginal = $preserve;

        return $clone;
    }

    /**
     * Determine whether the image is re-encoded (resized, compressed or converted).
     */
    public function edits(): bool
    {
        return $this->maxWidth !== null || $this->maxHeight !== null || $this->quality !== null || $this->format !== null;
    }

    /**
     * Get the options as an array.
     *
     * @return array{resize: array{max_width: int|null, max_height: int|null, upscale: bool}|null, quality: int|null, format: string|null, thumbnail: array{width: int|null, height: int|null, ratio: bool}|false|null, preserve_original: bool}
     */
    public function toArray(): array
    {
        return [
            'resize' => $this->maxWidth === null && $this->maxHeight === null ? null : [
                'max_width' => $this->maxWidth,
                'max_height' => $this->maxHeight,
                'upscale' => $this->upscale,
            ],
            'quality' => $this->quality,
            'format' => $this->format,
            'thumbnail' => $this->thumbnail,
            'preserve_original' => $this->preserveOriginal,
        ];
    }

    private static function assertPositive(string $name, ?int $value): void
    {
        if ($value !== null && $value < 1) {
            throw new InvalidArgumentException(Messages::get('image_minimum', ['name' => $name]));
        }
    }
}
