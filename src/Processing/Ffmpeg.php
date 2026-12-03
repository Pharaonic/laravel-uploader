<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Uploader\Processing;

use Illuminate\Support\Facades\Config;
use InvalidArgumentException;
use Pharaonic\Laravel\Uploader\Exceptions\ProcessingUnavailableException;
use Pharaonic\Laravel\Uploader\Support\Messages;
use RuntimeException;

/**
 * Runs the FFmpeg and FFprobe binaries.
 *
 * Commands are argument arrays passed to proc_open() without a shell. Inputs are
 * read through the `file` protocol only and with an allowlist of demuxers, so a
 * crafted file cannot make FFmpeg open playlists, network URLs or other files.
 *
 * @internal
 */
class Ffmpeg
{
    /**
     * Demuxers FFmpeg may use to read an upload.
     */
    public const DEMUXERS = 'mov,matroska,webm,avi,mpegts,flv,ogg,mp3,wav,flac,aac,asf';

    /**
     * Encoders found per FFmpeg binary.
     *
     * @var array<string, array<int, string>>
     */
    private static array $encoders = [];

    /**
     * Determine whether both binaries can be run.
     */
    public function available(): bool
    {
        return $this->resolve($this->binary('binary')) !== null && $this->resolve($this->binary('ffprobe')) !== null;
    }

    /**
     * @throws ProcessingUnavailableException if FFmpeg or FFprobe is missing.
     */
    public function assertAvailable(): void
    {
        foreach (['binary' => 'FFmpeg', 'ffprobe' => 'FFprobe'] as $key => $name) {
            if ($this->resolve($this->binary($key)) === null) {
                throw ProcessingUnavailableException::missingBinary($name, $this->binary($key));
            }
        }
    }

    /**
     * @throws ProcessingUnavailableException if the encoder is not built in.
     */
    public function assertEncoder(string $encoder): void
    {
        if (! in_array($encoder, $this->encoders(), true)) {
            throw ProcessingUnavailableException::missingEncoder($encoder);
        }
    }

    /**
     * Probe a local file.
     *
     * @return array{format: array<string, mixed>, streams: array<int, array<mixed>>}
     *
     * @throws RuntimeException if FFprobe cannot read the file.
     */
    public function probe(string $path): array
    {
        $output = $this->execute($this->binary('ffprobe'), [
            '-v', 'error',
            '-protocol_whitelist', 'file',
            '-format_whitelist', self::DEMUXERS,
            '-print_format', 'json',
            '-show_format',
            '-show_streams',
            ...self::pixelLimit(),
            'file:'.$path,
        ]);

        $data = json_decode($output, true);

        if (! is_array($data) || ! is_array($data['format'] ?? null)) {
            throw new RuntimeException(Messages::get('ffprobe_unreadable'));
        }

        $streams = [];

        foreach (is_array($data['streams'] ?? null) ? $data['streams'] : [] as $stream) {
            if (is_array($stream)) {
                $streams[] = $stream;
            }
        }

        /** @var array<string, mixed> $format */
        $format = $data['format'];

        return ['format' => $format, 'streams' => $streams];
    }

    /**
     * Run FFmpeg on a local input with the given output arguments.
     *
     * @param  array<int, string>  $input  Arguments placed before -i (such as -ss).
     * @param  array<int, string>  $output  Arguments placed after the input, ending with the output path.
     *
     * @throws RuntimeException if FFmpeg fails or times out.
     */
    public function run(string $path, array $input, array $output): void
    {
        $threads = Config::get('pharaonic.uploader.ffmpeg.threads');

        $this->execute($this->binary('binary'), array_merge(
            ['-nostdin', '-hide_banner', '-loglevel', 'error', '-y'],
            $input,
            self::pixelLimit(),
            ['-protocol_whitelist', 'file', '-format_whitelist', self::DEMUXERS, '-i', 'file:'.$path],
            is_numeric($threads) && (int) $threads > 0 ? ['-threads', (string) (int) $threads] : [],
            $output
        ));
    }

    /**
     * The `max_pixels` option of the uploader config, or null when it is off.
     */
    public static function maxPixels(): ?int
    {
        $max = Config::get('pharaonic.uploader.max_pixels');

        return is_numeric($max) && (int) $max > 0 ? (int) $max : null;
    }

    /**
     * Make the decoders themselves refuse frames over `max_pixels`.
     *
     * @return array<int, string>
     */
    private static function pixelLimit(): array
    {
        $max = self::maxPixels();

        return $max === null ? [] : ['-max_pixels', (string) $max];
    }

    /**
     * Get the encoders the FFmpeg binary has.
     *
     * @return array<int, string>
     */
    public function encoders(): array
    {
        $binary = $this->binary('binary');

        if (! isset(self::$encoders[$binary])) {
            $encoders = [];

            foreach (explode("\n", $this->execute($binary, ['-hide_banner', '-encoders'])) as $line) {
                if (preg_match('/^\s*[VAS][A-Z.]{5}\s+(\S+)/', $line, $match) === 1) {
                    $encoders[] = $match[1];
                }
            }

            self::$encoders[$binary] = $encoders;
        }

        return self::$encoders[$binary];
    }

    /**
     * Forget the encoders found so far.
     */
    public static function flush(): void
    {
        self::$encoders = [];
    }

    /**
     * Execute a binary and return its standard output.
     *
     * @param  array<int, string>  $arguments
     *
     * @throws ProcessingUnavailableException if the binary is missing.
     * @throws RuntimeException if it fails or times out.
     */
    protected function execute(string $binary, array $arguments): string
    {
        $resolved = $this->resolve($binary);

        if ($resolved === null) {
            throw ProcessingUnavailableException::missingBinary(basename($binary), $binary);
        }

        $process = proc_open(
            array_merge([$resolved], $arguments),
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            null,
            ['bypass_shell' => true]
        );

        $stdin = self::pipe($pipes, 0);
        $out = self::pipe($pipes, 1);
        $err = self::pipe($pipes, 2);

        if (! is_resource($process) || ! is_resource($stdin) || ! is_resource($out) || ! is_resource($err)) {
            throw new RuntimeException(Messages::get('binary_start', ['binary' => basename($resolved)]));
        }

        fclose($stdin);
        stream_set_blocking($out, false);
        stream_set_blocking($err, false);

        $timeout = Config::get('pharaonic.uploader.ffmpeg.timeout');
        $timeout = is_numeric($timeout) && (float) $timeout > 0 ? (float) $timeout : 3600.0;
        $started = microtime(true);
        $stdout = '';
        $stderr = '';
        $exitCode = -1;

        while (true) {
            $status = proc_get_status($process);

            $stdout .= (string) stream_get_contents($out);
            $stderr = substr($stderr.(string) stream_get_contents($err), -8192);

            if (! $status['running']) {
                $stdout .= (string) stream_get_contents($out);
                $stderr = substr($stderr.(string) stream_get_contents($err), -8192);
                $exitCode = $status['exitcode'];

                break;
            }

            if (microtime(true) - $started > $timeout) {
                proc_terminate($process, 9);
                fclose($out);
                fclose($err);
                proc_close($process);

                throw new RuntimeException(Messages::get('binary_timeout', ['binary' => basename($resolved), 'seconds' => $timeout]));
            }

            $read = [$out, $err];
            $write = null;
            $except = null;
            @stream_select($read, $write, $except, 0, 100000);
        }

        fclose($out);
        fclose($err);
        proc_close($process);

        if ($exitCode !== 0 && str_contains($stderr, 'exceeds specified max pixel count')) {
            throw new InvalidArgumentException(Messages::get('video_frames_too_large', ['max' => (string) self::maxPixels()]));
        }

        if ($exitCode !== 0) {
            throw new RuntimeException(Messages::get('binary_failed', ['binary' => basename($resolved), 'error' => $this->clean($stderr)]));
        }

        return $stdout;
    }

    /**
     * Get one pipe opened by proc_open().
     *
     * @return resource|null
     */
    private static function pipe(mixed $pipes, int $index)
    {
        $pipe = is_array($pipes) ? ($pipes[$index] ?? null) : null;

        return is_resource($pipe) ? $pipe : null;
    }

    /**
     * Find the binary: a path is used as given, a bare name is searched on PATH.
     */
    protected function resolve(string $binary): ?string
    {
        if ($binary === '') {
            return null;
        }

        if (str_contains($binary, '/') || str_contains($binary, '\\')) {
            return is_file($binary) && is_executable($binary) ? $binary : null;
        }

        $extensions = DIRECTORY_SEPARATOR === '\\'
            ? array_merge([''], explode(';', strtolower((string) (getenv('PATHEXT') ?: '.exe;.bat;.cmd'))))
            : [''];

        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $directory) {
            foreach ($extensions as $extension) {
                $candidate = rtrim($directory, '/\\').DIRECTORY_SEPARATOR.$binary.$extension;

                if ($directory !== '' && is_file($candidate) && is_executable($candidate)) {
                    return $candidate;
                }
            }
        }

        return null;
    }

    /**
     * Get a binary from the config: `binary` (FFmpeg) or `ffprobe`.
     */
    protected function binary(string $key): string
    {
        $value = Config::get('pharaonic.uploader.ffmpeg.'.$key);

        return is_string($value) ? $value : ($key === 'binary' ? 'ffmpeg' : 'ffprobe');
    }

    /**
     * Keep the last lines of the error output, without local paths.
     */
    private function clean(string $stderr): string
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $stderr)), fn (string $line) => $line !== ''));
        $message = $lines === [] ? Messages::get('binary_unknown_error') : implode(' ', array_slice($lines, -3));
        $message = (string) preg_replace('#file:\S+#', 'file:<input>', $message);

        return substr(str_replace(sys_get_temp_dir(), '<tmp>', $message), 0, 500);
    }
}
