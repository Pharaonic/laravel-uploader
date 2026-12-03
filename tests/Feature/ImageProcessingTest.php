<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Uploader\Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Pharaonic\Laravel\Uploader\Exceptions\ProcessingUnavailableException;
use Pharaonic\Laravel\Uploader\Facades\Uploader;
use Pharaonic\Laravel\Uploader\Models\Upload;
use Pharaonic\Laravel\Uploader\Processing\Audio;
use Pharaonic\Laravel\Uploader\Processing\Image;
use Pharaonic\Laravel\Uploader\Processing\Video;
use Pharaonic\Laravel\Uploader\Tests\TestCase;

class ImageProcessingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function dimensions(Upload $upload): array
    {
        $size = getimagesizefromstring((string) Storage::disk('local')->get($upload->path));
        $this->assertIsArray($size);

        return [$size[0], $size[1]];
    }

    public function test_it_stores_the_image_unchanged_without_a_thumbnail_by_default(): void
    {
        $upload = Uploader::upload($this->image('photo.jpg', 800, 600), ['processing' => Image::make()]);

        $this->assertNull($upload->status);
        $this->assertNull($upload->original_id);
        $this->assertNull($upload->thumbnail_id);
        $this->assertSame(['width' => 800, 'height' => 600], $upload->metadata);
        $this->assertSame([800, 600], $this->dimensions($upload));
    }

    public function test_it_makes_the_configured_thumbnail_when_asked(): void
    {
        $upload = Uploader::upload($this->image('photo.jpg', 800, 600), ['processing' => Image::make()->thumbnail()]);

        $this->assertNull($upload->status);
        $this->assertInstanceOf(Upload::class, $upload->thumbnail);
        $this->assertSame([400, 300], $this->dimensions($upload->thumbnail));
        $this->assertSame([800, 600], $this->dimensions($upload));
    }

    public function test_the_configured_thumbnail_follows_the_config(): void
    {
        config(['pharaonic.uploader.thumbnail' => ['width' => null, 'height' => 150, 'ratio' => true]]);

        $upload = Uploader::upload($this->image('photo.jpg', 800, 600), ['processing' => Image::make()->thumbnail()]);

        $this->assertInstanceOf(Upload::class, $upload->thumbnail);
        $this->assertSame([200, 150], $this->dimensions($upload->thumbnail));
    }

    public function test_it_can_skip_or_size_the_thumbnail(): void
    {
        $none = Uploader::upload($this->image('a.jpg'), ['processing' => Image::make()->thumbnail()->withoutThumbnail()]);
        $sized = Uploader::upload($this->image('b.jpg', 800, 600), ['processing' => Image::make()->thumbnail(width: 80)]);

        $this->assertNull($none->thumbnail_id);
        $this->assertInstanceOf(Upload::class, $sized->thumbnail);
        $this->assertSame([80, 60], $this->dimensions($sized->thumbnail));
    }

    public function test_resize_keeps_the_ratio_and_does_not_enlarge_by_default(): void
    {
        $large = Uploader::upload($this->image('large.jpg', 2000, 1000), ['processing' => Image::make()->resize(maxWidth: 1000)->withoutThumbnail()]);
        $small = Uploader::upload($this->image('small.jpg', 400, 200), ['processing' => Image::make()->resize(maxWidth: 1000)->withoutThumbnail()]);
        $bounded = Uploader::upload($this->image('tall.jpg', 1000, 2000), ['processing' => Image::make()->resize(maxWidth: 800, maxHeight: 500)->withoutThumbnail()]);
        $upscaled = Uploader::upload($this->image('tiny.jpg', 100, 50), ['processing' => Image::make()->resize(maxWidth: 400, upscale: true)->withoutThumbnail()]);

        $this->assertSame([1000, 500], $this->dimensions($large));
        $this->assertSame([400, 200], $this->dimensions($small));
        $this->assertSame([250, 500], $this->dimensions($bounded));
        $this->assertSame([400, 200], $this->dimensions($upscaled));
        $this->assertSame(Upload::STATUS_COMPLETED, $large->status);
        $this->assertSame(['width' => 1000, 'height' => 500], $large->metadata);
        $this->assertSame('image', $large->processing['type'] ?? null);
    }

    public function test_it_converts_and_compresses(): void
    {
        $upload = Uploader::upload($this->image('photo.png', 300, 200), ['processing' => Image::make()->convert('webp')->compress(70)->thumbnail()]);

        $this->assertSame('image/webp', $upload->mime);
        $this->assertSame('webp', $upload->extension);
        $this->assertSame('photo.webp', $upload->name);
        $this->assertStringEndsWith('.webp', $upload->path);
        $this->assertInstanceOf(Upload::class, $upload->thumbnail);
        $this->assertSame('image/webp', $upload->thumbnail->mime);
        $this->assertSame(Storage::disk('local')->size($upload->path), $upload->size);
    }

    public function test_converting_transparency_to_jpeg_fills_it_with_white(): void
    {
        $upload = Uploader::upload($this->image('logo.png', 40, 40, true), ['processing' => Image::make()->convert('jpg')->withoutThumbnail()]);

        $image = imagecreatefromstring((string) Storage::disk('local')->get($upload->path));
        $this->assertNotFalse($image);
        $rgb = imagecolorsforindex($image, (int) imagecolorat($image, 20, 20));

        $this->assertSame('image/jpeg', $upload->mime);
        $this->assertGreaterThan(240, $rgb['red']);
        $this->assertGreaterThan(240, $rgb['green']);
        $this->assertGreaterThan(240, $rgb['blue']);
    }

    public function test_it_preserves_the_original_when_asked(): void
    {
        $upload = Uploader::upload($this->image('photo.png', 1000, 500), ['processing' => Image::make()->resize(maxWidth: 500)->convert('jpg')->preserveOriginal()]);

        $original = $upload->original;
        $this->assertInstanceOf(Upload::class, $original);
        $this->assertSame('image/png', $original->mime);
        $this->assertSame('photo.png', $original->name);
        $this->assertNull($original->thumbnail_id);
        $this->assertSame([1000, 500], $this->dimensions($original));
        $this->assertSame([500, 250], $this->dimensions($upload));

        $upload->delete();

        Storage::disk('local')->assertMissing($original->path);
        $this->assertSame(0, Upload::query()->count());
    }

    public function test_preserve_original_without_edits_keeps_a_single_upload(): void
    {
        Uploader::upload($this->image('photo.jpg'), ['processing' => Image::make()->preserveOriginal()->withoutThumbnail()]);

        $this->assertSame(1, Upload::query()->count());
    }

    public function test_an_animated_gif_is_stored_unchanged_with_a_first_frame_thumbnail(): void
    {
        $this->requiresGd();
        $file = $this->realFile('animation.gif', $this->animatedGif());

        $upload = Uploader::upload($file, ['processing' => Image::make()->resize(maxWidth: 1)->thumbnail()]);

        $this->assertSame(Upload::STATUS_SKIPPED, $upload->status);
        $this->assertSame('animated', $upload->processing['reason'] ?? null);
        $this->assertTrue($upload->metadata['animated'] ?? false);
        $this->assertSame($this->animatedGif(), Storage::disk('local')->get($upload->path));
        $this->assertInstanceOf(Upload::class, $upload->thumbnail);
    }

    public function test_svg_is_stored_unchanged_and_rejects_processing(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10"/></svg>';

        $upload = Uploader::upload($this->realFile('icon.svg', $svg), ['processing' => Image::make()]);
        $this->assertNull($upload->thumbnail_id);

        $this->expectException(ProcessingUnavailableException::class);
        $this->expectExceptionMessage('image/svg+xml');

        Uploader::upload($this->realFile('icon.svg', $svg), ['processing' => Image::make()->resize(5)]);
    }

    public function test_svg_rejects_a_configured_thumbnail(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10"/></svg>';

        $this->expectException(ProcessingUnavailableException::class);
        $this->expectExceptionMessage('image/svg+xml');

        Uploader::upload($this->realFile('icon.svg', $svg), ['processing' => Image::make()->thumbnail()]);
    }

    public function test_it_rejects_images_with_too_many_pixels_before_storing(): void
    {
        $this->requiresGd();

        config(['pharaonic.uploader.max_pixels' => 10000]);

        try {
            Uploader::upload($this->image('big.jpg', 200, 100), ['processing' => Image::make()]);
            $this->fail('The image should have been rejected.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('10000 pixels', $e->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);

        try {
            Uploader::upload($this->image('big.jpg', 200, 100), ['thumbnail' => ['width' => 10]]);
        } finally {
            $this->assertSame([], Storage::disk('local')->allFiles());
            $this->assertSame(0, Upload::query()->count());
        }
    }

    public function test_processing_must_fit_the_file_type(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Video processing does not apply to a [image/jpeg] file.');

        Uploader::upload($this->image('photo.jpg'), ['processing' => Video::make()->compress(23)]);
    }

    public function test_audio_processing_does_not_apply_to_images(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Uploader::upload($this->image('photo.jpg'), ['processing' => Audio::make()->convert('mp3')]);
    }

    public function test_processing_and_the_thumbnail_option_cannot_be_combined(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('not both');

        Uploader::upload($this->image('photo.jpg'), ['processing' => Image::make(), 'thumbnail' => ['width' => 10]]);
    }

    public function test_the_processing_option_must_be_an_options_object(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Uploader::upload($this->image('photo.jpg'), ['processing' => ['resize' => 100]]);
    }

    public function test_a_format_the_driver_cannot_write_raises_before_storing(): void
    {
        $this->requiresGd();

        if (! empty(gd_info()['AVIF Support'])) {
            $this->markTestSkipped('This GD build writes AVIF.');
        }

        try {
            Uploader::upload($this->image('photo.jpg'), ['processing' => Image::make()->convert('avif')]);
            $this->fail('AVIF should be unavailable.');
        } catch (ProcessingUnavailableException $e) {
            $this->assertStringContainsString('avif', $e->getMessage());
        }

        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_an_image_whose_size_cannot_be_read_is_rejected_before_storing(): void
    {
        $this->requiresGd();

        $broken = fn () => new UploadedFile($this->temporaryFile('broken.png', "\x89PNG\r\n\x1a\n\0\0\0\rIHDR\0\0"), 'broken.png', null, null, true);

        foreach ([['thumbnail' => ['width' => 10]], ['processing' => Image::make()->thumbnail()]] as $options) {
            try {
                Uploader::upload($broken(), $options);
                $this->fail('The image should have been rejected.');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('cannot be read', $e->getMessage());
            }
        }

        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame(0, Upload::query()->count());
    }

    public function test_an_unreadable_image_raises_and_stores_nothing(): void
    {
        $this->expectException(\Throwable::class);

        try {
            Uploader::upload(new UploadedFile($this->temporaryFile('broken.png', "\x89PNG\r\n\x1a\nbroken"), 'broken.png', null, null, true), ['processing' => Image::make()->resize(10)]);
        } finally {
            $this->assertSame([], Storage::disk('local')->allFiles());
        }
    }

    public function test_processing_applies_the_exif_orientation(): void
    {
        if (! function_exists('exif_read_data')) {
            $this->markTestSkipped('The exif extension is not loaded.');
        }

        // An 80×40 photo whose EXIF says "rotate 90° clockwise" (orientation 6).
        $jpeg = (string) file_get_contents((string) $this->image('photo.jpg', 80, 40)->getRealPath());
        $tiff = 'II*'."\0".pack('V', 8).pack('v', 1).pack('vvVvv', 0x0112, 3, 1, 6, 0).pack('V', 0);
        $exif = 'Exif'."\0\0".$tiff;
        $rotated = substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2);

        $upload = Uploader::upload($this->realFile('rotated.jpg', $rotated), ['processing' => Image::make()->compress(90)->thumbnail(width: 20)]);

        $this->assertSame([40, 80], $this->dimensions($upload));
        $this->assertInstanceOf(Upload::class, $upload->thumbnail);
        $this->assertSame([20, 40], $this->dimensions($upload->thumbnail));
    }

    public function test_frame_markers_inside_metadata_do_not_make_an_image_animated(): void
    {
        $this->requiresGd();

        // A static PNG whose text chunk, placed before the image data, contains "acTL".
        $png = (string) file_get_contents((string) $this->image('photo.png', 200, 100)->getRealPath());
        $png = substr($png, 0, 33).$this->pngChunk('tEXt', "Comment\0acTL acTL").substr($png, 33);

        // A static GIF whose comment contains two graphic control extension markers.
        $gif = (string) file_get_contents((string) $this->image('photo.gif', 200, 100)->getRealPath());
        $comment = "\x21\xFE\x0C"."\x21\xF9\x04\x00\x21\xF9\x04\x00\x00\x00\x00\x00"."\x00";
        $gif = substr($gif, 0, -1).$comment."\x3B";

        foreach (['fake.png' => $png, 'fake.gif' => $gif] as $name => $content) {
            $upload = Uploader::upload($this->realFile($name, $content), ['processing' => Image::make()->resize(maxWidth: 100)]);

            $this->assertSame(Upload::STATUS_COMPLETED, $upload->status, $name);
            $this->assertSame([100, 50], $this->dimensions($upload), $name);
        }
    }

    public function test_a_real_apng_is_stored_unchanged(): void
    {
        $this->requiresGd();

        // An animation control chunk (2 frames) right after the header chunk.
        $png = (string) file_get_contents((string) $this->image('photo.png', 200, 100)->getRealPath());
        $apng = substr($png, 0, 33).$this->pngChunk('acTL', pack('NN', 2, 0)).substr($png, 33);

        $upload = Uploader::upload($this->realFile('animation.png', $apng), ['processing' => Image::make()->resize(maxWidth: 100)]);

        $this->assertSame(Upload::STATUS_SKIPPED, $upload->status);
        $this->assertSame($apng, Storage::disk('local')->get($upload->path));
    }

    public function test_webp_animation_is_read_from_its_chunks(): void
    {
        $processor = new \Pharaonic\Laravel\Uploader\Processing\ImageProcessor;
        $chunk = fn (string $type, string $data) => $type.pack('V', strlen($data)).$data.(strlen($data) % 2 ? "\0" : '');
        $riff = fn (string $chunks) => 'RIFF'.pack('V', strlen($chunks) + 4).'WEBP'.$chunks;

        $animated = $this->temporaryFile('animated.webp', $riff($chunk('VP8X', str_repeat("\0", 10)).$chunk('ANIM', str_repeat("\0", 6)).$chunk('ANMF', str_repeat("\0", 16))));
        $static = $this->temporaryFile('static.webp', $riff($chunk('VP8X', str_repeat("\0", 10)).$chunk('EXIF', 'ANIM ANMF').$chunk('VP8 ', str_repeat("\0", 10))));

        $this->assertTrue($processor->animated($animated, 'image/webp'));
        $this->assertFalse($processor->animated($static, 'image/webp'));
    }

    private function pngChunk(string $type, string $data): string
    {
        return pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
    }

    public function test_re_encoding_removes_the_photo_metadata(): void
    {
        if (! function_exists('exif_read_data')) {
            $this->markTestSkipped('The exif extension is not loaded.');
        }

        $this->requiresGd();

        // A JPEG carrying an EXIF block with an orientation tag.
        $jpeg = (string) file_get_contents((string) $this->image('photo.jpg', 80, 40)->getRealPath());
        $tiff = 'II*'."\0".pack('V', 8).pack('v', 1).pack('vvVvv', 0x0112, 3, 1, 1, 0).pack('V', 0);
        $exif = 'Exif'."\0\0".$tiff;
        $tagged = substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2);

        $upload = Uploader::upload($this->realFile('tagged.jpg', $tagged), ['processing' => Image::make()->compress(80)]);
        $stored = $this->temporaryFile('stored.jpg', (string) Storage::disk('local')->get($upload->path));

        $this->assertNull(@exif_read_data($stored)['Orientation'] ?? null);
    }

    private function animatedGif(): string
    {
        // Two 1×1 frames, each with a graphic control extension.
        return base64_decode('R0lGODlhAQABAIAAAP///wAAACH/C05FVFNDQVBFMi4wAwEAAAAh+QQACgAAACwAAAAAAQABAAACAkQBACH5BAAKAAAALAAAAAABAAEAAAICRAEAOw==');
    }
}
