<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Uploader\Processing;

use Illuminate\Support\Facades\Config;
use Intervention\Image\Constraint;
use Intervention\Image\Exception\NotSupportedException;
use Intervention\Image\ImageManager;
use InvalidArgumentException;
use Pharaonic\Laravel\Uploader\Exceptions\ProcessingUnavailableException;
use RuntimeException;

/**
 * Reads, edits and encodes images with Intervention Image.
 *
 * This is the one class whose code differs between the lines: Intervention
 * Image 2 on 6.x–12.x, 4 on 13.x.
 *
 * @internal
 */
class ImageProcessor
{
    /**
     * Raster types the processor reads, with their format.
     */
    public const RASTER = [
        'image/jpeg' => 'jpg',
        'image/pjpeg' => 'jpg',
        'image/png' => 'png',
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
            throw ProcessingUnavailableException::unsupportedImage('the '.$format.' format');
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
            throw new InvalidArgumentException('The image size cannot be read, so it cannot be checked against max_pixels.');
        }

        if ($size[0] * $size[1] > (int) $max) {
            throw new InvalidArgumentException('The image has more than '.(int) $max.' pixels.');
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

        $manager = $this->manager();
        $image = $manager->make($path);

        if ($source === 'jpg' && function_exists('exif_read_data')) {
            $image->orientate();
        }

        if ($options['resize'] !== null) {
            $upscale = $options['resize']['upscale'];

            $image->resize(
                $options['resize']['max_width'],
                $options['resize']['max_height'],
                function (Constraint $constraint) use ($upscale) {
                    $constraint->aspectRatio();

                    if (! $upscale) {
                        $constraint->upsize();
                    }
                }
            );
        }

        if ($format === 'jpg' && $source !== 'jpg') {
            // JPEG has no alpha channel: flatten onto white instead of black.
            $image = $manager->canvas($image->width(), $image->height(), '#ffffff')->insert($image);
        }

        $this->stripMetadata($image);
        $temporary = $this->temporary();

        try {
            $image->save($temporary, $options['quality'] ?? 90, $format);
        } catch (NotSupportedException $e) {
            @unlink($temporary);

            throw ProcessingUnavailableException::unsupportedImage('the '.$format.' format');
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
        $image = $this->manager()->make($path);

        if (in_array(strtolower($extension), ['jpg', 'jpeg'], true) && function_exists('exif_read_data')) {
            $image->orientate();
        }

        if ($thumbnail['ratio']) {
            $image->resize(
                $thumbnail['width'],
                $thumbnail['width'] ? null : $thumbnail['height'],
                fn (Constraint $constraint) => $constraint->aspectRatio()
            );
        } else {
            $image->resize($thumbnail['width'], $thumbnail['height']);
        }

        $this->stripMetadata($image);
        $temporary = $this->temporary();

        try {
            $image->save($temporary, 100, $extension);
        } catch (\Throwable $e) {
            @unlink($temporary);

            throw $e;
        }

        return ['path' => $temporary, 'mime' => (string) $image->mime()];
    }

    /**
     * Create the image manager.
     *
     * Laravel 13 binds `image` to its own image manager, so the Intervention facade is not used.
     */
    protected function manager(): ImageManager
    {
        $config = Config::get('image');

        return new ImageManager(is_array($config) ? $config : []);
    }

    /**
     * Determine whether the configured driver reads or writes a format.
     */
    protected function supports(string $format, bool $read): bool
    {
        $config = Config::get('image');
        $driver = is_array($config) && is_string($config['driver'] ?? null) ? $config['driver'] : 'gd';

        if ($driver === 'imagick') {
            return class_exists(\Imagick::class)
                && \Imagick::queryFormats(strtoupper($format === 'jpg' ? 'jpeg' : $format)) !== [];
        }

        // Intervention Image 2's GD decoder cannot read AVIF, though GD may write it.
        if (! function_exists('gd_info') || ($read && $format === 'avif')) {
            return false;
        }

        // What the installed GD reads and writes, as gd_info() reports it.
        $keys = [
            'jpg' => ['JPEG Support', 'JPEG Support'],
            'png' => ['PNG Support', 'PNG Support'],
            'gif' => ['GIF Read Support', 'GIF Create Support'],
            'webp' => ['WebP Support', 'WebP Support'],
            'bmp' => ['BMP Support', 'BMP Support'],
            'avif' => ['AVIF Support', 'AVIF Support'],
        ];

        $key = $keys[$format][$read ? 0 : 1] ?? null;
        $info = gd_info();

        return $key !== null && ! empty($info[$key]);
    }

    /**
     * Remove metadata (EXIF, GPS, …) before an image is encoded. GD never writes it;
     * Imagick keeps it unless it is stripped.
     */
    private function stripMetadata(\Intervention\Image\Image $image): void
    {
        $core = $image->getCore();

        if (is_object($core) && method_exists($core, 'stripImage')) {
            $core->stripImage();
        }
    }

        private function temporary(): string
        {
            $temporary = tempnam(sys_get_temp_dir(), 'pharaonic-image-');

            if ($temporary === false) {
                throw new RuntimeException('Unable to create a temporary image file.');
            }

            return $temporary;
        }
}
