## Image Processing

Pass an `Image` object as the `processing` option to resize, compress or convert an image while it is uploaded, and to get a thumbnail without sizing it yourself.

```php
use Pharaonic\Laravel\Uploader\Processing\Image;

$upload = upload($request->file('photo'), [
    'processing' => Image::make()->resize(maxWidth: 1920)->convert('webp')->compress(80),
]);

$upload->mime;           // "image/webp"
$upload->name;           // "photo.webp" for photo.jpg
$upload->metadata;       // ['width' => 1920, 'height' => 1280]
$upload->thumbnail->url; // 400 px wide, from the config
```

Image processing runs during the upload, before anything is stored. Every method returns a new `Image`, so one object can be shared and extended safely.

### Options

| Method | Description |
| --- | --- |
| `Image::make()` | Empty options: nothing is processed and no thumbnail is made. |
| `resize(?int $maxWidth = null, ?int $maxHeight = null, bool $upscale = false)` | Fit the image inside the bounds, keeping its aspect ratio. A smaller image is not enlarged unless `$upscale` is `true`. |
| `compress(int $quality)` | Re-encode with a quality from 1 to 100. |
| `convert(string $format)` | Re-encode as `jpg` (or `jpeg`), `png`, `gif`, `webp` or `avif`. |
| `thumbnail(?int $width = null, ?int $height = null, bool $ratio = true)` | Make a thumbnail with the given size. With no size, the config size is used. |
| `withoutThumbnail()` | No thumbnail (the default). |
| `preserveOriginal(bool $preserve = true)` | Keep the original file as its own upload, reachable through `$upload->original`. |

```php
// 2000 × 1000 photo
Image::make()->resize(maxWidth: 1000);                   // 1000 × 500
Image::make()->resize(maxWidth: 800, maxHeight: 300);    // 600 × 300
Image::make()->resize(maxWidth: 4000);                   // stays 2000 × 1000
Image::make()->resize(maxWidth: 4000, upscale: true);    // 4000 × 2000
```

### What happens to the file

- **Nothing to re-encode** (`Image::make()`, or only `thumbnail()`): the original is stored as it is, with its thumbnail when asked. `status` stays `null`.
- **Resized, compressed or converted**: the processed image is stored instead of the original, and `status` is `completed`. Re-encoding drops the image's metadata (EXIF, GPS included), with GD and with Imagick, and so does every thumbnail. The original is stored too only with `preserveOriginal()`.
- **Animated** GIF, WebP or PNG (read from the file's own blocks and chunks, so a static image is never taken for one): re-encoding would keep only the first frame, so the animation is stored unchanged, with a first-frame thumbnail, and `status` is `skipped` (`processing['reason']` is `animated`).

The quality is only a hint to the encoder. JPEG, WebP and AVIF trade quality for size, PNG turns it into a compression level, and GIF ignores it. The output size is never guaranteed. Without `compress()`, a re-encoded image uses quality 90.

A JPEG photo's EXIF orientation is applied before it is resized and when its thumbnail is made, when the `exif` extension is loaded. Converting an image with transparency to JPEG fills the transparent pixels with white.

### Which images can be processed

Processing reads the raster formats the image driver can decode: JPEG, PNG, GIF, WebP and BMP with GD. Writing WebP or AVIF also depends on the driver (GD on PHP 8.0 cannot write AVIF).

- A format the driver cannot write throws `ProcessingUnavailableException` before anything is stored.
- An SVG, or any type the driver cannot read, is stored as it is with `Image::make()`. Asking such a file for `resize()`, `compress()`, `convert()` or `thumbnail()` throws `ProcessingUnavailableException`.
- An image with more pixels than `max_pixels` (default 50 megapixels) throws `InvalidArgumentException` before it is decoded, and so does an image whose size PHP cannot read. The limit also applies to the `thumbnail` option.

`Image` processing applies only to `image/*` files: passing it with any other file throws `InvalidArgumentException`. It cannot be combined with the `thumbnail` option of the same upload.

:::info Default thumbnail size
`thumbnail()` with no size uses the `thumbnail` config option, 400 px wide with the aspect ratio by default. Set it once in `config/pharaonic/uploader.php` and every `Image` upload that asks for a thumbnail follows it.
:::
