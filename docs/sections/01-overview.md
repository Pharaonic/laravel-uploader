:::badges
- Laravel Package {color=blue}
- {release.label} {color=green}
- {package.license} License {color=purple}
- AI Ready {color=violet}
:::

# Laravel Uploader

Laravel Uploader stores uploaded files on any Laravel disk under a random hashed name and records each one in an `uploads` table. The `Upload` model gives you the right URL for the file, its readable size, an optional image thumbnail, and S3 visibility control, so a controller only needs one call to `upload()`. Images can be resized, compressed and converted while they upload, and videos and audio transcoded with FFmpeg on your queue.

:::success AI Ready
Laravel Uploader ships Laravel Boost resources: a guideline loaded in every session and an `uploader-development` skill loaded when your agent stores, serves or processes files. Run `php artisan boost:install` and Claude Code, Cursor, Codex, Copilot or Gemini CLI write correct uploads, URLs and processing. See [AI Ready](#ai-ready).
:::

:::features
### Any Disk {icon="folder"}
Store on local, public, S3 or any disk you configure, by default or per upload.

### Hashed Names {icon="lock"}
Each file gets a random 67-character hash that names it on the disk and in its URL.

### Thumbnails {icon="paper-clip"}
Resize images to a thumbnail by width, height, or both, with or without the aspect ratio.

### Visibility {icon="eye"}
Make an S3 file public or private and the stored object changes when you save the model.

### Smart URLs {icon="globe"}
Local files use the package route, private S3 files get temporary URLs, and the rest use the disk URL.

### Safe Serving {icon="shield-check"}
The file route sets no cookies, sends nosniff, and downloads types that could run script.

### Image Processing {icon="pencil"}
Resize, compress and convert images to WebP or JPEG while they upload, with an optional thumbnail.

### Video and Audio {icon="automation"}
Transcode, resize and mute videos or convert audio with FFmpeg, queued after the upload commits.

### Safe Deletes {icon="database"}
Files are deleted only once their deletion commits, and a rolled back upload leaves no file behind.

### AI Ready {icon="bot"}
Laravel Boost guideline and skill included, so php artisan boost:install teaches your coding agent the package.
:::

:::info Quick Tip
Store the upload's hash on your own models, then load the file anywhere with uploaded($hash).
:::
