<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Uploader\Tests\Feature;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Pharaonic\Laravel\Uploader\Facades\Uploader;
use Pharaonic\Laravel\Uploader\Tests\Fixtures\ProtectedFileController;
use Pharaonic\Laravel\Uploader\Tests\Fixtures\StampMiddleware;
use Pharaonic\Laravel\Uploader\Tests\TestCase;

class CustomControllerTest extends TestCase
{
    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('pharaonic.uploader.controller', ProtectedFileController::class);
        $app['config']->set('pharaonic.uploader.uri', '/private-files');
    }

    public function test_the_file_route_uses_the_configured_controller_and_its_middleware(): void
    {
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
    }
}
