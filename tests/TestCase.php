<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Uploader\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Intervention\Image\ImageServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;
use Pharaonic\Laravel\Readable\ReadableServiceProvider;
use Pharaonic\Laravel\Uploader\UploaderServiceProvider;

abstract class TestCase extends Orchestra
{
    use RefreshDatabase;

    /**
     * Temporary files created by the test.
     *
     * @var array<int, string>
     */
    private array $temporaryFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    protected function getPackageProviders($app)
    {
        return [
            ImageServiceProvider::class,
            ReadableServiceProvider::class,
            UploaderServiceProvider::class,
        ];
    }

    protected function getEnvironmentSetUp($app)
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', self::connection());
    }

    /**
     * UPLOADER_DB selects the engine: sqlite (default), mysql, mariadb or pgsql.
     * The server ones read UPLOADER_DB_HOST, _PORT, _DATABASE, _USERNAME and _PASSWORD.
     *
     * @return array<string, mixed>
     */
    public static function connection(): array
    {
        $engine = getenv('UPLOADER_DB') ?: 'sqlite';

        if ($engine === 'sqlite') {
            return ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true];
        }

        $env = fn (string $key, string $default): string => getenv('UPLOADER_DB_'.$key) ?: $default;

        return [
            'driver' => $engine === 'mariadb' ? 'mysql' : $engine,
            'host' => $env('HOST', '127.0.0.1'),
            'port' => $env('PORT', $engine === 'pgsql' ? '5432' : '3306'),
            'database' => $env('DATABASE', 'uploader'),
            'username' => $env('USERNAME', $engine === 'pgsql' ? 'postgres' : 'root'),
            'password' => $env('PASSWORD', ''),
            'charset' => $engine === 'pgsql' ? 'utf8' : 'utf8mb4',
            'collation' => $engine === 'pgsql' ? null : 'utf8mb4_unicode_ci',
            'prefix' => '',
            'schema' => 'public',
        ];
    }

    /**
     * Migrate a server database afresh instead of wrapping each test in a
     * transaction: after-commit callbacks only run when the outermost
     * transaction really commits.
     */
    public function refreshDatabase()
    {
        if ($this->usingInMemoryDatabase()) {
            $this->refreshInMemoryDatabase();

            return;
        }

        $this->artisan('migrate:fresh');
    }

    /**
     * Create a real file on disk and return an UploadedFile for it.
     */
    protected function realFile(string $name, string $content): UploadedFile
    {
        return new UploadedFile($this->temporaryFile($name, $content), $name, null, null, true);
    }

    /**
     * Create a temporary file with the given name and content.
     */
    protected function temporaryFile(string $name, string $content): string
    {
        $directory = sys_get_temp_dir().'/pharaonic-uploader-tests/'.bin2hex(random_bytes(6));
        @mkdir($directory, 0777, true);

        $path = $directory.'/'.$name;
        file_put_contents($path, $content);

        return $this->temporaryFiles[] = $path;
    }

    protected function requiresGd(): void
    {
        if (! extension_loaded('gd')) {
            $this->markTestSkipped('The gd extension is not loaded.');
        }
    }

    protected function requiresFfmpeg(): void
    {
        if (! (new \Pharaonic\Laravel\Uploader\Processing\Ffmpeg)->available()) {
            $this->markTestSkipped('FFmpeg and FFprobe are not installed.');
        }
    }

    /**
     * Create an image with GD and return an UploadedFile for it.
     */
    protected function image(string $name, int $width = 800, int $height = 600, bool $transparent = false): UploadedFile
    {
        $this->requiresGd();

        $image = imagecreatetruecolor($width, $height);

        if ($transparent) {
            imagealphablending($image, false);
            imagesavealpha($image, true);
            imagefill($image, 0, 0, (int) imagecolorallocatealpha($image, 0, 0, 0, 127));
        } else {
            imagefill($image, 0, 0, (int) imagecolorallocate($image, 30, 120, 200));
        }

        $path = $this->temporaryFile($name, '');

        switch (strtolower(pathinfo($name, PATHINFO_EXTENSION))) {
            case 'png':
                imagepng($image, $path);

                break;
            case 'gif':
                imagegif($image, $path);

                break;
            case 'webp':
                imagewebp($image, $path);

                break;
            default:
                imagejpeg($image, $path, 90);
        }

        imagedestroy($image);

        return new UploadedFile($path, $name, null, null, true);
    }

    /**
     * Create a media file with FFmpeg's test sources and return an UploadedFile for it.
     *
     * @param  array<int, string>  $arguments  Arguments between the sources and the output.
     */
    protected function media(string $name, array $arguments, bool $video = true, bool $audio = true, float $duration = 2.0): UploadedFile
    {
        $this->requiresFfmpeg();

        $path = $this->temporaryFile($name, '');
        $command = ['ffmpeg', '-hide_banner', '-loglevel', 'error', '-y'];

        if ($video) {
            array_push($command, '-f', 'lavfi', '-i', 'testsrc=duration='.$duration.':size=320x240:rate=10');
        }

        if ($audio) {
            array_push($command, '-f', 'lavfi', '-i', 'sine=frequency=440:duration='.$duration);
        }

        $process = proc_open(array_merge($command, $arguments, [$path]), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        $this->assertSame(0, proc_close($process), (string) $error);

        return new UploadedFile($path, $name, null, null, true);
    }
}
