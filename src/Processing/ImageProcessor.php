<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Uploader\Processing;

use Illuminate\Support\Facades\Config;
use Intervention\Image\Config as ImageConfig;
use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use Intervention\Image\Drivers\Imagick\Driver as ImagickDriver;
use Intervention\Image\Encoders\AutoEncoder;
use Intervention\Image\Encoders\AvifEncoder;
use Intervention\Image\Encoders\BmpEncoder;
use Intervention\Image\Encoders\GifEncoder;
use Intervention\Image\Encoders\JpegEncoder;
use Intervention\Image\Encoders\PngEncoder;
use Intervention\Image\Encoders\WebpEncoder;
use Intervention\Image\Exceptions\EncoderException;
use Intervention\Image\Exceptions\NotSupportedException;
use Intervention\Image\Format;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\DriverInterface;
use Intervention\Image\Interfaces\EncoderInterface;
use InvalidArgumentException;
use Pharaonic\Laravel\Uploader\Exceptions\ProcessingUnavailableException;
use Pharaonic\Laravel\Uploader\Support\Messages;
use RuntimeException;

/**
 * Reads, edits and encodes images with Intervention Image.
 *
 * This is the one class whose code differs between the lines: Intervention
 * Image 2 on 6.x–12.x, 4 on 13.x. Intervention Image 4 applies the EXIF
 * orientation while decoding, fills transparency with its configured
 * background (white) when encoding JPEG, and strips metadata when encoding.
 *
 * @internal
 */
class ImageProcessor
{
    /**
     * Raster types the processor reads, with their format.
     *
     * PHP 8.6's fileinfo reports an animated PNG as image/apng; earlier releases
     * report image/png. Both are PNG files.
     */
    public const RASTER = [
        'image/jpeg' => 'jpg',
        'image/pjpeg' => 'jpg',
        'image/png' => 'png',
        'image/apng' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        'image/bmp' => 'bmp',
        'image/x-ms-bmp' => 'bmp',
        'image/avif' => 'avif',
    ];

    /**
     * Determine whether the driver can read the type.
     */
    public function readable(string $mime): bool
    {
        $format = self::RASTER[$mime] ?? null;

        return $format !== null && $this->supports($format, true);
    }

    /**
     * @throws ProcessingUnavailableException if the driver cannot write the format.
     */
    public function assertWritable(string $format): void
    {
        if (! $this->supports($format, false)) {
            throw ProcessingUnavailableException::unsupportedImageFormat($format);
        }
    }

    /**
     * Check the image size before it is decoded. With a limit set, an image whose
     * size cannot be read is rejected too: the driver may still decode it.
     *
     * @throws InvalidArgumentException if the image has more pixels than `max_pixels` allows, or its size cannot be read.
     */
    public function assertPixels(string $path): void
    {
        $max = Config::get('pharaonic.uploader.max_pixels');

        if (! is_numeric($max) || (int) $max < 1) {
            return;
        }

        $size = @getimagesize($path);

        if ($size === false || $size[0] < 1 || $size[1] < 1) {
            throw new InvalidArgumentException(Messages::get('image_size_unreadable'));
        }

        if ((int) $max < $size[0] * $size[1]) {
            throw new InvalidArgumentException(Messages::get('image_too_large', ['max' => (int) $max]));
        }
    }

    /**
     * Determine whether the image has more than one frame (GIF, WebP or APNG).
     *
     * The file structure is walked (GIF blocks, PNG and WebP chunks), so bytes that
     * only look like a frame marker, inside a comment or text chunk, do not count.
     * A malformed file is treated as a single frame and processed as usual.
     */
    public function animated(string $path, string $mime): bool
    {
        $content = @file_get_contents($path);

        if ($content === false) {
            return false;
        }

        switch (self::RASTER[$mime] ?? null) {
            case 'gif':
                return $this->gifFrames($content) > 1;

            case 'webp':
                return $this->webpAnimated($content);

            case 'png':
                return $this->pngAnimated($content);
        }

        return false;
    }

    /**
     * Count the image descriptors of a GIF, walking its blocks.
     */
    private function gifFrames(string $content): int
    {
        $length = strlen($content);

        if ($length < 13 || ! in_array(substr($content, 0, 6), ['GIF87a', 'GIF89a'], true)) {
            return 0;
        }

        $offset = 13;
        $flags = ord($content[10]);

        if (($flags & 0x80) !== 0) {
            $offset += 3 * (2 << ($flags & 0x07));
        }

        $frames = 0;

        while ($offset < $length) {
            $block = ord($content[$offset]);

            if ($block === 0x3B) {
                break;
            }

            if ($block === 0x21) {
                // Extension: label, then data sub-blocks.
                $offset = $this->skipSubBlocks($content, $offset + 2);
            } elseif ($block === 0x2C) {
                // Image descriptor, its local color table, the LZW code size, then data sub-blocks.
                if ($offset + 10 > $length) {
                    break;
                }

                $frames++;
                $local = ord($content[$offset + 9]);
                $offset += 10;

                if (($local & 0x80) !== 0) {
                    $offset += 3 * (2 << ($local & 0x07));
                }

                $offset = $this->skipSubBlocks($content, $offset + 1);
            } else {
                break;
            }

            if ($offset < 0) {
                break;
            }
        }

        return $frames;
    }

    /**
     * Skip GIF data sub-blocks; -1 when the file ends inside them.
     */
    private function skipSubBlocks(string $content, int $offset): int
    {
        $length = strlen($content);

        while ($offset < $length) {
            $size = ord($content[$offset]);
            $offset++;

            if ($size === 0) {
                return $offset;
            }

            $offset += $size;
        }

        return -1;
    }

    /**
     * Determine whether a PNG has an animation control chunk before its image data.
     */
    private function pngAnimated(string $content): bool
    {
        $length = strlen($content);

        if (substr($content, 0, 8) !== "\x89PNG\r\n\x1a\n") {
            return false;
        }

        $offset = 8;

        while ($offset + 8 <= $length) {
            $header = unpack('Nsize', substr($content, $offset, 4));
            $size = is_array($header) && is_int($header['size']) ? $header['size'] : -1;
            $type = substr($content, $offset + 4, 4);

            if ($size < 0 || $type === 'IDAT' || $type === 'IEND') {
                return false;
            }

            if ($type === 'acTL') {
                $control = unpack('Nframes', substr($content, $offset + 8, 4));

                return is_array($control) && is_int($control['frames']) && $control['frames'] > 1;
            }

            $offset += 12 + $size;
        }

        return false;
    }

    /**
     * Determine whether a WebP has an animation chunk, walking its RIFF chunks.
     */
    private function webpAnimated(string $content): bool
    {
        $length = strlen($content);

        if (substr($content, 0, 4) !== 'RIFF' || substr($content, 8, 4) !== 'WEBP') {
            return false;
        }

        $offset = 12;

        while ($offset + 8 <= $length) {
            $type = substr($content, $offset, 4);
            $header = unpack('Vsize', substr($content, $offset + 4, 4));
            $size = is_array($header) && is_int($header['size']) ? $header['size'] : -1;

            if ($size < 0) {
                return false;
            }

            if ($type === 'ANIM' || $type === 'ANMF') {
                return true;
            }

            $offset += 8 + $size + ($size % 2);
        }

        return false;
    }

    /**
     * Edit an image and write it to a temporary file.
     *
     * @param  array{resize: array{max_width: int|null, max_height: int|null, upscale: bool}|null, quality: int|null, format: string|null}  $options
     * @return array{path: string, extension: string}
     *
     * @throws ProcessingUnavailableException if the driver cannot write the format.
     */
    public function edit(string $path, string $mime, array $options): array
    {
        $source = self::RASTER[$mime] ?? 'jpg';
        $format = $options['format'] ?? $source;

        $this->assertWritable($format);

        $image = $this->manager()->decodePath($path);

        if ($options['resize'] !== null) {
            $width = $options['resize']['max_width'];
            $height = $options['resize']['max_height'];

            $options['resize']['upscale'] ? $image->scale($width, $height) : $image->scaleDown($width, $height);
        }

        $temporary = $this->temporary();

        try {
            $image->encode($this->encoder($format, $options['quality'] ?? 90))->save($temporary);
        } catch (NotSupportedException|EncoderException $e) {
            @unlink($temporary);

            throw ProcessingUnavailableException::unsupportedImageFormat($format);
        }

        return ['path' => $temporary, 'extension' => $format];
    }

    /**
     * Write a thumbnail of an image to a temporary file, in the image's own format.
     *
     * @param  array{ratio: bool, width: int|null, height: int|null}  $thumbnail
     * @return array{path: string, mime: string}
     */
    public function thumbnail(string $path, string $extension, array $thumbnail): array
    {
        $image = $this->manager()->decodePath($path);

        if ($thumbnail['ratio']) {
            $image->scale($thumbnail['width'], $thumbnail['width'] ? null : $thumbnail['height']);
        } else {
            $image->resize($thumbnail['width'], $thumbnail['height']);
        }

        // The thumbnail keeps the format the original decoded as.
        $encoded = $image->encode(new AutoEncoder(quality: 100));
        $temporary = $this->temporary();

        try {
            $encoded->save($temporary);
        } catch (\Throwable $e) {
            @unlink($temporary);

            throw $e;
        }

        return ['path' => $temporary, 'mime' => (string) $encoded->mediaType()];
    }

    /**
     * Create the image manager for the driver Laravel's `images.default` names: imagick, otherwise GD.
     *
     * Laravel merges `images.default` from its own config from 13.21; before that the key is unset and GD is used.
     */
    protected function manager(): ImageManager
    {
        return new ImageManager($this->driver());
    }

    /**
     * The driver, set to strip metadata (EXIF, GPS, …) from every image it encodes.
     */
    protected function driver(): DriverInterface
    {
        $config = new ImageConfig(strip: true);

        return Config::get('images.default') === 'imagick' ? new ImagickDriver($config) : new GdDriver($config);
    }

    /**
     * Determine whether the configured driver reads and writes a format.
     */
    protected function supports(string $format, bool $read): bool
    {
        $formats = [
            'jpg' => Format::JPEG,
            'png' => Format::PNG,
            'gif' => Format::GIF,
            'webp' => Format::WEBP,
            'bmp' => Format::BMP,
            'avif' => Format::AVIF,
        ];

        return isset($formats[$format]) && $this->driver()->supports($formats[$format]);
    }

    /**
     * The encoder of a format. Only JPEG, WebP and AVIF take a quality.
     */
    private function encoder(string $format, int $quality): EncoderInterface
    {
        switch ($format) {
            case 'png':
                return new PngEncoder;
            case 'gif':
                return new GifEncoder;
            case 'bmp':
                return new BmpEncoder;
            case 'webp':
                return new WebpEncoder(quality: $quality);
            case 'avif':
                return new AvifEncoder(quality: $quality);
            default:
                return new JpegEncoder(quality: $quality);
        }
    }

    private function temporary(): string
    {
        $temporary = tempnam(sys_get_temp_dir(), 'pharaonic-image-');

        if ($temporary === false) {
            throw new RuntimeException(Messages::get('image_temporary'));
        }

        return $temporary;
    }
}
