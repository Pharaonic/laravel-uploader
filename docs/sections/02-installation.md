## Installation

Install the package with Composer. Laravel discovers the service provider automatically, and the migration runs with your own.

### Requirements

- PHP 8.3, 8.4, 8.5 or 8.6
- Laravel 13.0 or newer within 13.x
- `pharaonic/laravel-readable` 13.x and `intervention/image` 4.x (installed automatically)
- The GD or Imagick extension, only for thumbnails and image processing (GD by default)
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
