## Thumbnails

Add a `thumbnail` option to store a resized copy of an image next to it, or use `thumbnail()` in [Image processing](#image-processing), which uses the configured size when given none. The thumbnail is an `Upload` of its own, linked through the `thumbnail` relation.

```php
$upload = upload($request->file('photo'), [
    'thumbnail' => ['width' => 300, 'ratio' => true],
]);

$upload->thumbnail->url;  // URL of the 300 px wide copy
$upload->thumbnail->name; // "photo-thumbnail.jpg" for photo.jpg
```

### Sizing

| Option | Description |
| --- | --- |
| `width` | Width in pixels. |
| `height` | Height in pixels. |
| `ratio` | `true` keeps the aspect ratio. Default `false`. |

- With `ratio`, the thumbnail is scaled to `width` when you give one, otherwise to `height`.
- Without `ratio`, the image is resized to exactly `width` × `height`. A dimension you leave out keeps its original size, so give both.

```php
// 400 × 200 photo
['width' => 100, 'ratio' => true];   // 100 × 50
['height' => 100, 'ratio' => true];  // 200 × 100
['width' => 50, 'height' => 50];     // 50 × 50
```

A `thumbnail` option without `width` or `height` throws `InvalidArgumentException` before anything is stored, and so does an image with more pixels than `max_pixels`. A JPEG's EXIF orientation is applied to the thumbnail when the `exif` extension is loaded.

### Which files get one

Thumbnails are made for files with an `image/*` MIME type other than SVG. For any other file, including SVG, the option is ignored and the file is stored without a thumbnail. The image driver must be able to read the format: GD reads JPEG, PNG, GIF, WebP and BMP, and Imagick reads more.

The thumbnail keeps the original's format. Its name is the original name with `-thumbnail` before its own `extension` (`photo.png` gives `photo-thumbnail.png`), and it uses the same `disk`, `path` and `visibility` options as the original. Deleting the original deletes it too, once the deletion commits.

:::info Image driver
Thumbnails are generated with Intervention Image 4, using GD by default. The package follows Laravel's image driver setting, `images.default`, which Laravel 13.21+ provides without a file in your `config/` folder (`php artisan config:show images`). Set `IMAGE_DRIVER=imagick` in `.env` to use Imagick; any other value uses GD. On Laravel 13.0–13.20, create `config/images.php` returning `['default' => 'imagick']` instead.
:::
