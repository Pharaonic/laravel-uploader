---
view: components.packages.features
variant: compact
badge: Key Features
title: Everything you need to handle uploads
subtitle: Pass a file to `upload()` and get back a model that knows its URL, size and thumbnail.
items:
  - icon: folder
    title: Any Disk
    text: Store on `local`, `public`, `s3` or any disk from `config/filesystems.php`, per upload or by default.
  - icon: lock
    title: Hashed File Names
    text: Every file gets a random 67-character hash, so its name and URL cannot be guessed.
  - icon: pencil
    title: Image Processing
    text: Resize, compress and convert images while they upload, with an optional thumbnail.
  - icon: paper-clip
    title: Thumbnails
    text: A resized copy of each image, by width, height or both, linked as `$upload->thumbnail`.
  - icon: automation
    title: Video and Audio
    text: Transcode videos and audio with FFmpeg on your queue, with a status on every upload.
  - icon: globe
    title: The Right URL
    text: "`$upload->url` returns a route for local files, a temporary URL for private S3 files, and the disk URL otherwise."
  - icon: shield-check
    title: Safe File Route
    text: Local files stream without sessions or cookies, with `nosniff`, and risky types are sent as downloads.
  - icon: database
    title: Safe Deletes
    text: Files are deleted only once their deletion commits, and an upload that rolls back leaves no file behind.
  - icon: bot
    title: AI Ready
    text: "Ships a Laravel Boost guideline, installed by `php artisan boost:install`, so Claude Code, Cursor, Codex or Copilot know the package; the `uploader-development` skill is a Boost 2 addition."
---
