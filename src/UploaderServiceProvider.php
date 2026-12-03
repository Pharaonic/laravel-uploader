<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Uploader;

use Composer\InstalledVersions;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Foundation\Console\AboutCommand;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Pharaonic\Laravel\Uploader\Models\Upload;
use Pharaonic\Laravel\Uploader\Observers\UploadObserver;

class UploaderServiceProvider extends ServiceProvider
{
    /**
     * Register services.
     *
     * @return void
     */
    public function register()
    {
        $this->mergeLegacyConfig();

        $this->mergeConfigFrom(__DIR__.'/../config/uploader.php', 'pharaonic.uploader');

        // Deprecated 4.x key, kept in sync for code that still reads it.
        Config::set('Pharaonic.uploader', Config::get('pharaonic.uploader'));

        // The facade, the helpers and dependency injection share one instance.
        $this->app->singleton('pharaonic.uploader', fn () => new Classes\Uploader);
        $this->app->alias('pharaonic.uploader', Classes\Uploader::class);
        $this->app->singleton(Support\Events::class);
        $this->app->singleton(Support\Transactions::class);
        $this->app->singleton(Processing\Ffmpeg::class);
    }

    /**
     * Bootstrap services.
     *
     * @return void
     */
    public function boot()
    {
        if (class_exists(AboutCommand::class)) {
            AboutCommand::add('Pharaonic', fn () => [
                'Uploader' => InstalledVersions::getPrettyVersion('pharaonic/laravel-uploader') ?? 'unknown',
            ]);
        }

        Upload::observe(UploadObserver::class);

        Event::listen(TransactionBeginning::class, fn (TransactionBeginning $event) => Support\Resolve::make(Support\Transactions::class)->began($event));
        Event::listen(TransactionCommitted::class, fn (TransactionCommitted $event) => Support\Resolve::make(Support\Transactions::class)->committed($event));
        Event::listen(TransactionRolledBack::class, fn (TransactionRolledBack $event) => Support\Resolve::make(Support\Transactions::class)->rolledBack($event));

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadTranslationsFrom(__DIR__.'/../resources/lang', 'uploader');
        $this->loadRoutesFrom(__DIR__.'/../routes/uploader.php');

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/uploader.php' => $this->app->configPath('pharaonic/uploader.php'),
            ], ['pharaonic', 'laravel-uploader', 'pharaonic-config', 'uploader-config']);

            $this->publishes([
                __DIR__.'/../database/migrations' => $this->app->databasePath('migrations'),
            ], ['pharaonic', 'laravel-uploader', 'pharaonic-migrations', 'uploader-migrations']);

            $this->publishes([
                __DIR__.'/../resources/lang' => $this->app->resourcePath('lang/vendor/uploader'),
            ], ['pharaonic', 'laravel-uploader', 'pharaonic-translations', 'uploader-translations']);

            $this->commands([Console\ProcessUploadsCommand::class]);
        }
    }

    /**
     * Apply a config file published by 4.x (config/Pharaonic/uploader.php) under the
     * canonical key. A file published to config/pharaonic/uploader.php takes precedence.
     */
    private function mergeLegacyConfig(): void
    {
        $legacy = Config::get('Pharaonic.uploader');

        if (! is_array($legacy)) {
            return;
        }

        $current = Config::get('pharaonic.uploader');

        Config::set('pharaonic.uploader', array_merge($legacy, is_array($current) ? $current : []));
    }
}
