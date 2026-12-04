<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Uploader\Tests\Unit;

use InvalidArgumentException;
use Pharaonic\Laravel\Uploader\Processing\Audio;
use Pharaonic\Laravel\Uploader\Processing\Image;
use Pharaonic\Laravel\Uploader\Processing\Video;
use PHPUnit\Framework\TestCase;

class ProcessingOptionsTest extends TestCase
{
    public function test_image_defaults_to_no_thumbnail_and_no_edits(): void
    {
        $image = Image::make();

        $this->assertFalse($image->edits());
        $this->assertSame([
            'resize' => null,
            'quality' => null,
            'format' => null,
            'thumbnail' => false,
            'preserve_original' => false,
        ], $image->toArray());
    }

    public function test_image_methods_return_new_instances_and_keep_earlier_options(): void
    {
        $base = Image::make();
        $image = $base->resize(maxWidth: 1920)->convert('JPEG')->compress(80)->thumbnail(width: 300)->preserveOriginal();

        $this->assertNotSame($base, $image);
        $this->assertFalse($base->edits());
        $this->assertTrue($image->edits());
        $this->assertSame([
            'resize' => ['max_width' => 1920, 'max_height' => null, 'upscale' => false],
            'quality' => 80,
            'format' => 'jpg',
            'thumbnail' => ['width' => 300, 'height' => null, 'ratio' => true],
            'preserve_original' => true,
        ], $image->toArray());
        $this->assertFalse($image->withoutThumbnail()->toArray()['thumbnail']);
        $this->assertNull($image->thumbnail()->toArray()['thumbnail']);
    }

    /**
     * @return array<string, array{callable(): mixed, string}>
     */
    public static function invalidImageOptions(): array
    {
        return [
            'resize without bounds' => [fn () => Image::make()->resize(), 'maximum width or height'],
            'zero width' => [fn () => Image::make()->resize(0), 'at least 1'],
            'quality too low' => [fn () => Image::make()->compress(0), 'between 1 and 100'],
            'quality too high' => [fn () => Image::make()->compress(101), 'between 1 and 100'],
            'unknown format' => [fn () => Image::make()->convert('tiff'), 'Unsupported image format'],
            'zero thumbnail' => [fn () => Image::make()->thumbnail(0), 'at least 1'],
        ];
    }

    /**
     * @dataProvider invalidImageOptions
     */
    public function test_image_rejects_invalid_options(callable $build, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $build();
    }

    public function test_video_does_nothing_by_default(): void
    {
        $video = Video::make();

        $this->assertFalse($video->processes());
        $this->assertFalse($video->edits());
        $this->assertTrue($video->thumbnail()->processes());
        $this->assertFalse($video->thumbnail()->edits());
        $this->assertFalse($video->thumbnail(3)->withoutThumbnail()->processes());
    }

    public function test_video_round_trips_through_an_array(): void
    {
        $video = Video::make()
            ->thumbnail(at: 3, width: 320)
            ->resize(maxWidth: 1280)
            ->compress(crf: 28)
            ->codec('h265')
            ->convert('mp4')
            ->frameRate(30)
            ->mute()
            ->preserveOriginal()
            ->synchronous();

        $this->assertSame($video->toArray(), Video::fromArray($video->toArray())->toArray());
        $this->assertSame(['at' => 3.0, 'width' => 320], $video->toArray()['thumbnail']);
        $this->assertTrue($video->toArray()['synchronous']);
    }

    /**
     * @return array<string, array{callable(): mixed, string}>
     */
    public static function invalidVideoOptions(): array
    {
        return [
            'negative thumbnail time' => [fn () => Video::make()->thumbnail(-1), 'cannot be negative'],
            'resize without bounds' => [fn () => Video::make()->resize(), 'maximum width or height'],
            'tiny resize' => [fn () => Video::make()->resize(1), 'at least 2'],
            'crf out of range' => [fn () => Video::make()->compress(64), 'between 0 and 63'],
            'unknown codec' => [fn () => Video::make()->codec('mpeg2'), 'Unsupported video codec'],
            'unknown container' => [fn () => Video::make()->convert('avi'), 'Unsupported video format'],
            'zero bitrate' => [fn () => Video::make()->bitrate(0), 'at least 1'],
            'frame rate' => [fn () => Video::make()->frameRate(500), 'between 1 and 240'],
            'crf and bitrate' => [fn () => Video::make()->compress(23)->bitrate(1000)->validate(), 'not both'],
            'codec and container' => [fn () => Video::make()->codec('vp9')->convert('mp4')->validate(), 'does not support the vp9 codec'],
            'crf above the codec range' => [fn () => Video::make()->codec('h264')->compress(60)->validate(), 'between 0 and 51'],
        ];
    }

    /**
     * @dataProvider invalidVideoOptions
     */
    public function test_video_rejects_invalid_options(callable $build, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $build();
    }

    public function test_video_validation_does_not_depend_on_call_order(): void
    {
        $this->assertSame(
            Video::make()->convert('webm')->codec('vp9')->compress(40)->validate()->toArray(),
            Video::make()->compress(40)->codec('vp9')->convert('webm')->validate()->toArray()
        );
    }

    public function test_audio_round_trips_through_an_array(): void
    {
        $audio = Audio::make()->convert('MP3')->bitrate(192)->sampleRate(44100)->channels(2)->preserveOriginal();

        $this->assertTrue($audio->processes());
        $this->assertFalse(Audio::make()->processes());
        $this->assertSame('mp3', $audio->toArray()['format']);
        $this->assertSame($audio->toArray(), Audio::fromArray($audio->toArray())->toArray());
    }

    /**
     * @return array<string, array{callable(): mixed, string}>
     */
    public static function invalidAudioOptions(): array
    {
        return [
            'unknown format' => [fn () => Audio::make()->convert('wma'), 'Unsupported audio format'],
            'bitrate range' => [fn () => Audio::make()->bitrate(4), 'between 8 and 512'],
            'sample rate' => [fn () => Audio::make()->sampleRate(12345), 'Unsupported sample rate'],
            'channels' => [fn () => Audio::make()->channels(9), 'between 1 and 8'],
            'lossless bitrate' => [fn () => Audio::make()->convert('flac')->bitrate(128)->validate(), 'lossless'],
            'mp3 channels' => [fn () => Audio::make()->convert('mp3')->channels(6)->validate(), 'at most 2'],
            'opus sample rate' => [fn () => Audio::make()->convert('opus')->sampleRate(44100)->validate(), 'opus format'],
        ];
    }

    /**
     * @dataProvider invalidAudioOptions
     */
    public function test_audio_rejects_invalid_options(callable $build, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $build();
    }
}
