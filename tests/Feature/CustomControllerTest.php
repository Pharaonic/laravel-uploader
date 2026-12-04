<?php

declare(strict_types=1);

use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Pharaonic\Laravel\Uploader\Facades\Uploader;
use Pharaonic\Laravel\Uploader\Tests\Fixtures\ProtectedFileController;
use Pharaonic\Laravel\Uploader\Tests\Fixtures\StampMiddleware;

test('the file route uses the configured controller and its middleware', function () {
    // The route is registered at boot from the configuration: register it again, alone, with the custom one.
    config([
        'pharaonic.uploader.controller' => ProtectedFileController::class,
        'pharaonic.uploader.uri' => '/private-files',
    ]);
    Route::setRoutes(new RouteCollection);
    require __DIR__.'/../../routes/uploader.php';
    Route::getRoutes()->refreshNameLookups();

    $route = Route::getRoutes()->getByName('uploader.file');
    $this->assertNotNull($route);
    $this->assertSame('private-files/{hash}', $route->uri());
    $this->assertSame(ProtectedFileController::class, $route->getActionName());
    $this->assertContains(StampMiddleware::class, $route->gatherMiddleware());

    Storage::fake('local');
    $upload = Uploader::upload($this->realFile('notes.txt', 'Hello'));

    $response = $this->get($upload->url);

    $response->assertOk();
    $response->assertHeader('X-Protected', 'yes');
    $response->assertHeader('X-Content-Type-Options', 'nosniff');
    $this->assertSame('Hello', $response->streamedContent());
});
