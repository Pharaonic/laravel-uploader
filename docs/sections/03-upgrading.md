## Upgrading

### From 12.0

12.1 adds image, video and audio processing. Run the new migration, which adds the `original_id`, `status`, `processing` and `metadata` columns to `uploads`:

```bash title="Terminal" no-line-numbers
php artisan migrate
```

Two behaviors change:

- **Deleting an upload** deletes its file only after the row is deleted and the transaction commits. A deletion rolled back keeps the file, and an upload stored in a transaction that rolls back has its files deleted. Before, the file was deleted first, even when the row stayed.
- **Very large images** (more than `max_pixels`, 50 megapixels by default) are rejected with `InvalidArgumentException` when the `thumbnail` option would decode them, and so are images whose size PHP cannot read. Set `max_pixels` to `null` to keep the old behavior.

Thumbnails made with the `thumbnail` option now apply a JPEG's EXIF orientation when the `exif` extension is loaded.

### From 4.x

The `12.x` line runs on Laravel 12 with PHP 8.2, 8.3, 8.4 or 8.5. Most applications upgrade without code changes; check the points below.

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
