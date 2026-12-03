<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Uploader\Exceptions;

use RuntimeException;

/**
 * Thrown when requested processing cannot run here: FFmpeg or FFprobe is missing,
 * an encoder is not built in, or the image driver cannot write the format.
 *
 * Nothing is stored when it is thrown during an upload.
 */
final class ProcessingUnavailableException extends RuntimeException
{
    public static function missingBinary(string $name, string $binary): self
    {
        return new self('Media processing needs '.$name.', which was not found at ['.$binary.']. Install it or set pharaonic.uploader.ffmpeg.');
    }

    public static function missingEncoder(string $encoder): self
    {
        return new self('The installed FFmpeg has no ['.$encoder.'] encoder.');
    }

    public static function unsupportedImage(string $what): self
    {
        return new self('The image driver cannot process '.$what.'.');
    }
}
