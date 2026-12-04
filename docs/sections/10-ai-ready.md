## AI Ready

Laravel Uploader is AI ready. It ships [Laravel Boost](https://laravel.com/docs/boost) resources, so the coding agent in your application (Claude Code, Cursor, Codex, Copilot, Gemini CLI, Junie…) knows how to use the package.

### Install

With Laravel Boost in your application, run:

```bash title="Terminal" no-line-numbers
php artisan boost:install
```

Boost finds the package's guideline in `vendor/` and lists Laravel Uploader among the third-party guidelines to add; choose it and the agents you use. After updating the package, refresh it with:

```bash title="Terminal" no-line-numbers
php artisan boost:update
```

Requirements: Laravel 10.49 or later with Boost 1 (1.8), which installs the guideline. The skill ships too and is a Boost 2 addition: Boost 2 needs Laravel 11.45.3 or later, so on Laravel 10 your agent gets the guideline only.

### What the Agent Learns

| Resource | Loaded | Covers |
| --- | --- | --- |
| Guideline (`resources/boost/guidelines/core.blade.php`) | In every session | Validating before `upload()`, keeping the hash, `uploaded()`, URLs, deleting through the model, and image and video processing |
| Skill `uploader-development` (Boost 2, Laravel 11.45.3+) | When the agent stores, serves or processes files | Every helper, model method and option, the configuration, thumbnails, visibility, `Image`, `Video` and `Audio` processing, statuses, events, `uploader:process`, pitfalls and testing |

:::tip Keep Them Current
Add `@php artisan boost:update --ansi` to your Composer `post-update-cmd` scripts so the agent always matches the installed release.
:::
