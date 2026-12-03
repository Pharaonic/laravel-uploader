<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Uploader\Exceptions;

use Pharaonic\Laravel\Uploader\Support\Messages;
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
        return new self(Messages::get('missing_binary', ['name' => $name, 'binary' => $binary]));
    }

    public static function missingEncoder(string $encoder): self
    {
        return new self(Messages::get('missing_encoder', ['encoder' => $encoder]));
    }

    public static function unsupportedImage(string $what): self
    {
        return new self(Messages::get('unsupported_image', ['what' => $what]));
    }

    public static function unsupportedImageFormat(string $format): self
    {
        return new self(Messages::get('unsupported_image_format', ['format' => $format]));
    }

    public static function unsupportedImageType(string $mime): self
    {
        return new self(Messages::get('unsupported_image_type', ['mime' => $mime]));
    }
}
