## Upgrade Guide

### From 13.3

13.4 needs no code changes or migrations. Behavior changes:

- **Configuration is read on every call.** `Uploader::options()`, the default disk, path, visibility and the other options follow `config('pharaonic.uploader')` when it changes during a request or a queue worker's lifetime. Before, the values read the first time were kept for the whole process.
- **One instance everywhere.** Injecting `Pharaonic\Laravel\Uploader\Classes\Uploader` gives the same instance as the `Uploader` facade and the helpers.
- **Records are written together.** An upload's thumbnail record and its own, and a processed image and its preserved original, are saved in one database transaction; deleting an upload deletes its thumbnail and original records in the same transaction. The files still follow the commit or rollback.
- **`UploadProcessingFailed` waits for the commit.** Like `UploadProcessed`, it is dispatched once the outermost transaction commits, and not at all when it rolls back.
- **Events can be turned off.** The new `events` option (default `true`) and `Uploader::withoutEvents()` suppress the package's events. See [Video & Audio](#video-and-audio).
- **Messages are translated.** Exception messages, the file route's 404 message and `uploader:process` output come from the `uploader::messages` translation file, in English and Arabic. The English text is unchanged. Publish the files to change them:

```bash title="Terminal" no-line-numbers
php artisan vendor:publish --tag=uploader-translations
```

### From 13.1

13.2 adds image, video and audio processing. Run the new migration, which adds the `original_id`, `status`, `processing` and `metadata` columns to `uploads`:

```bash title="Terminal" no-line-numbers
php artisan migrate
```

Two behaviors change:

- **Deleting an upload** deletes its file only after the row is deleted and the transaction commits. A deletion rolled back keeps the file, and an upload stored in a transaction that rolls back has its files deleted. Before, the file was deleted first, even when the row stayed.
- **Very large images** (more than `max_pixels`, 50 megapixels by default) are rejected with `InvalidArgumentException` when the `thumbnail` option would decode them, and so are images whose size PHP cannot read. Set `max_pixels` to `null` to keep the old behavior.

### From 13.0

13.1 generates thumbnails with Intervention Image 4 instead of 2. The package's own API, options and stored files do not change.

- If your application calls Intervention Image 2 itself (`Image::make()`, `Intervention\Image\Facades\Image`), it now has to require `intervention/image` 2 on its own, which Composer cannot install next to 13.1. Move that code to Intervention Image 4 or to Laravel's `Illuminate\Image` component, or stay on 13.0.
- The Imagick driver is chosen with `IMAGE_DRIVER=imagick` (`images.default`, Laravel 13.21+). A published `config/image.php` from Intervention Image 2 is no longer read, and can be deleted.
- An image the driver cannot read throws `Intervention\Image\Exceptions\ImageDecoderException` instead of `Intervention\Image\Exception\NotReadableException`.

### From 4.x

The `13.x` line runs on Laravel 13 with PHP 8.3, 8.4, 8.5 or 8.6. Most applications upgrade without code changes; check the points below.

#### Database

A new migration makes the `hash` column unique. Run it after updating:

```bash title="Terminal" no-line-numbers
php artisan migrate
```

#### Configuration

The configuration now lives under `pharaonic.uploader` and publishes to `config/pharaonic/uploader.php`. A file you published from 4.x to `config/Pharaonic/uploader.php` is still applied, and `config('Pharaonic.uploader')` still returns the options, but both are deprecated. Move your file to the new path:

```bash title="Terminal" no-line-numbers
php artisan vendor:publish --tag=uploader-config
```

When both files exist, `config/pharaonic/uploader.php` wins.

#### Model traits

`Pharaonic\Laravel\Uploader\Traits\Urls` and `Traits\Visibility` were removed. If one of your own models used them, switch to the new names:

```php title="app/Models/Attachment.php"
use Pharaonic\Laravel\Uploader\Concerns\HasUrls;
use Pharaonic\Laravel\Uploader\Concerns\HasVisibility;
```

#### The file route

The route keeps its name (`uploader.file`) and URI (`/file/{hash}`), so stored links keep working. It no longer runs the `web` middleware group: it starts no session and sets no cookies. SVG, HTML, XML, JavaScript and unknown types are sent with `Content-Disposition: attachment`, so a browser downloads them instead of rendering them; they still display in an `<img>` tag.

#### Other changes

- Uploading from a path stores the file name with its extension: `report.txt`, not `report`.
- The `thumbnail` option is ignored for SVG files.
- Exceptions are `InvalidArgumentException`, `LogicException` and `RuntimeException`. They extend `Exception`, so existing `catch (\Exception $e)` blocks still work.
- Stored paths always use `/`, also on Windows.
