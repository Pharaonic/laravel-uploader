<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Uploader\Processing;

use InvalidArgumentException;

/**
 * Audio processing options, run by FFmpeg after the original is stored.
 *
 * Every method returns a new instance. Nothing is processed unless a method asks
 * for it. Processing runs on the queue unless synchronous() is called or the
 * `processing.sync` option of the uploader config is true.
 */
final class Audio
{
    /**
     * Formats audio can be converted to; wav and flac are lossless and take no bitrate.
     */
    public const FORMATS = ['mp3', 'aac', 'm4a', 'ogg', 'opus', 'wav', 'flac'];

    /**
     * Sample rates audio can be resampled to, in hertz.
     */
    public const SAMPLE_RATES = [8000, 11025, 12000, 16000, 22050, 24000, 32000, 44100, 48000, 88200, 96000];

    private ?string $format = null;

    private ?int $bitrate = null;

    private ?int $sampleRate = null;

    private ?int $channels = null;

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
        $audio = new self;

        $format = $options['format'] ?? null;
        $audio = is_string($format) ? $audio->convert($format) : $audio;

        if (is_numeric($options['bitrate'] ?? null)) {
            $audio = $audio->bitrate((int) $options['bitrate']);
        }

        if (is_numeric($options['sample_rate'] ?? null)) {
            $audio = $audio->sampleRate((int) $options['sample_rate']);
        }

        if (is_numeric($options['channels'] ?? null)) {
            $audio = $audio->channels((int) $options['channels']);
        }

        $synchronous = $options['synchronous'] ?? null;

        return $audio
            ->preserveOriginal((bool) ($options['preserve_original'] ?? false))
            ->synchronous(is_bool($synchronous) ? $synchronous : null);
    }

    /**
     * Convert to another format: mp3, aac, m4a, ogg (Vorbis), opus, wav or flac.
     *
     * @throws InvalidArgumentException for an unknown format.
     */
    public function convert(string $format): self
    {
        $format = strtolower($format);

        if (! in_array($format, self::FORMATS, true)) {
            throw new InvalidArgumentException('Unsupported audio format ['.$format.']; use one of: '.implode(', ', self::FORMATS).'.');
        }

        $clone = clone $this;
        $clone->format = $format;

        return $clone;
    }

    /**
     * Encode with the given bitrate, in kilobits per second (8–512).
     *
     * @throws InvalidArgumentException if the bitrate is outside 8–512.
     */
    public function bitrate(int $kilobits): self
    {
        if ($kilobits < 8 || $kilobits > 512) {
            throw new InvalidArgumentException('The audio bitrate must be between 8 and 512 kbit/s.');
        }

        $clone = clone $this;
        $clone->bitrate = $kilobits;

        return $clone;
    }

    /**
     * Resample to the given rate, in hertz.
     *
     * @throws InvalidArgumentException for a rate not in SAMPLE_RATES.
     */
    public function sampleRate(int $hertz): self
    {
        if (! in_array($hertz, self::SAMPLE_RATES, true)) {
            throw new InvalidArgumentException('Unsupported sample rate ['.$hertz.']; use one of: '.implode(', ', self::SAMPLE_RATES).'.');
        }

        $clone = clone $this;
        $clone->sampleRate = $hertz;

        return $clone;
    }

    /**
     * Mix down or up to the given number of channels (1–8; mp3 takes at most 2).
     *
     * @throws InvalidArgumentException if the count is outside 1–8.
     */
    public function channels(int $channels): self
    {
        if ($channels < 1 || $channels > 8) {
            throw new InvalidArgumentException('The channel count must be between 1 and 8.');
        }

        $clone = clone $this;
        $clone->channels = $channels;

        return $clone;
    }

    /**
     * Keep the original file as its own upload (the processed upload's `original`).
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
     * Determine whether anything is processed at all.
     */
    public function processes(): bool
    {
        return $this->format !== null || $this->bitrate !== null || $this->sampleRate !== null || $this->channels !== null;
    }

    /**
     * Check the options that depend on each other.
     *
     * @throws InvalidArgumentException if they conflict.
     */
    public function validate(): self
    {
        if ($this->bitrate !== null && in_array($this->format, ['wav', 'flac'], true)) {
            throw new InvalidArgumentException('The '.$this->format.' format is lossless and takes no bitrate.');
        }

        if ($this->format === 'mp3' && $this->channels !== null && $this->channels > 2) {
            throw new InvalidArgumentException('The mp3 format takes at most 2 channels.');
        }

        if ($this->format === 'opus' && $this->sampleRate !== null && ! in_array($this->sampleRate, [8000, 12000, 16000, 24000, 48000], true)) {
            throw new InvalidArgumentException('The opus format takes a sample rate of 8000, 12000, 16000, 24000 or 48000 Hz.');
        }

        return $this;
    }

    /**
     * Get the options as an array.
     *
     * @return array{format: string|null, bitrate: int|null, sample_rate: int|null, channels: int|null, preserve_original: bool, synchronous: bool|null}
     */
    public function toArray(): array
    {
        return [
            'format' => $this->format,
            'bitrate' => $this->bitrate,
            'sample_rate' => $this->sampleRate,
            'channels' => $this->channels,
            'preserve_original' => $this->preserveOriginal,
            'synchronous' => $this->synchronous,
        ];
    }
}
