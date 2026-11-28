## Troubleshooting

### Thumbnails are not created

The `thumbnail` option only applies to images other than SVG. Check that the file's MIME type starts with `image/`, and that GD or Imagick is installed: `php -m | grep -Ei 'gd|imagick'`.

### "Unsupported image type"

The image driver cannot read the format, such as TIFF or HEIC with GD. Set `IMAGE_DRIVER=imagick` to use Imagick, or upload without the `thumbnail` option.

### "You have to set width or height thumbnail's option."

The `thumbnail` option needs a `width`, a `height`, or both. Nothing was stored.

### "Media processing needs FFmpeg, which was not found"

FFmpeg or FFprobe is not on `PATH`. Install it (`sudo apt install ffmpeg`) or set `FFMPEG_BINARY` and `FFPROBE_BINARY` to their absolute paths. Nothing was stored. Uploads without `Video` or `Audio` processing do not need FFmpeg.

### "The installed FFmpeg has no [...] encoder."

Your FFmpeg build lacks the encoder for the codec or format you asked for, such as `libx265` or `libsvtav1`. Install a full build or choose another codec.

### Videos stay "pending"

Processing runs on the queue. Start a worker for the configured connection and queue (`php artisan queue:work --queue=media --timeout=3600`), or set `processing.sync` to `true`. A worker's `--timeout` should not be lower than `processing.timeout`.

### An upload is "failed"

Read `$upload->processing['error']`. The stored file is still the original. After fixing the cause, run `php artisan uploader:process --status=failed --apply`.

### "The image has more than 50000000 pixels."

The image is larger than `max_pixels`. Raise the limit, or set it to `null`, if your server has the memory to decode such images.

### "The video frames have more than 50000000 pixels."

One of the video's streams, cover art included, is above `max_pixels`. Raise the limit if your server can decode such videos. Nothing was stored, or, when a queued job found it, the upload is `failed`.

### "The video frame size cannot be read."

FFprobe reports a video stream without a usable width and height, so the frames cannot be checked against `max_pixels`. The file is broken or crafted. Nothing was stored. Setting `max_pixels` to `null` turns the check off.

### "The image size cannot be read, so it cannot be checked against max_pixels."

PHP's `getimagesize()` cannot read the image's width and height, so the file is broken or in a format PHP does not measure (such as AVIF or HEIC on PHP 8.0). Nothing was stored. Set `max_pixels` to `null` to let the image driver decode such files without the limit.

### "The image driver cannot process ..."

The driver cannot read or write that format, such as AVIF with GD on PHP 8.0, or an SVG with `resize()`. Pick another format or switch Intervention Image to Imagick.

### "Visibility is only available for S3."

`visibility()`, `public()` and `private()` only work on disks that do not use the local driver. Files on local disks have a `null` visibility.

### "The driver local does not support temporary URLs."

`temporaryUrl()` needs a disk that can sign URLs, such as S3, or a local disk that Laravel serves (`'serve' => true` in its disk config). For local files, `url()` points to the package file route instead.

### The file route returns 404

- The hash does not exist in the `uploads` table, or the file was deleted from the disk.
- You changed `uri` or `controller` after `php artisan route:cache`. Run `php artisan route:clear`.

### A file downloads instead of opening in the browser

The route serves SVG, HTML, XML, JavaScript and unknown types as attachments so they cannot run script on your domain. Images, audio, video, PDF and plain text open inline. An SVG still renders in an `<img>` tag.

### The stored extension differs from the original name

The extension and MIME type are detected from the file contents, not the client name, so `photo.JPG` may be stored as `jpeg`. The original name is kept in `name`.

### My published config is ignored

From `6.x`, the configuration file is `config/pharaonic/uploader.php`. A 4.x file in `config/Pharaonic/uploader.php` still applies, but the new file wins when both exist. Run `php artisan config:clear` after moving it.
