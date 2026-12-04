## Installation

Install the package with Composer. Laravel discovers the service provider automatically, and the migration runs with your own.

### Requirements

- PHP 8.0, 8.1 or 8.2
- Laravel 9.33 or newer within 9.x
- `pharaonic/laravel-readable` 9.x and `intervention/image` 2.7+ (installed automatically)
- The GD or Imagick extension, only for thumbnails and image processing
- The `exif` extension, only to apply the EXIF orientation of photos
- FFmpeg and FFprobe, only for video and audio processing, with a queue worker unless processing is synchronous
- `league/flysystem-aws-s3-v3`, only to store files on S3

### Composer Installation

```bash title="Terminal" no-line-numbers
composer require pharaonic/laravel-uploader
```

### Run Migrations

The package loads its migrations automatically, so `migrate` creates the `uploads` table.

```bash title="Terminal" no-line-numbers
php artisan migrate
```

To copy the migrations into `database/migrations` instead, publish them:

```bash title="Terminal" no-line-numbers
php artisan vendor:publish --tag=uploader-migrations
```

### Publish Configuration

Publish the configuration file to `config/pharaonic/uploader.php` when you need to change a default:

```bash title="Terminal" no-line-numbers
php artisan vendor:publish --tag=uploader-config
```

To change the messages (English and Arabic are included), publish the translations to the application's `lang/vendor/uploader` directory (`resources/lang/vendor/uploader` when the application keeps its translations there):

```bash title="Terminal" no-line-numbers
php artisan vendor:publish --tag=uploader-translations
```

The `pharaonic` and `laravel-uploader` tags publish the configuration, the migrations and the translations.

:::success Installation Complete
You're all set! Try `upload($request->file('document'))->url` in a controller.
:::
