<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Uploader\Tests\Feature;

use Illuminate\Support\Facades\Storage;
use Pharaonic\Laravel\Uploader\Classes\Uploader as UploaderService;
use Pharaonic\Laravel\Uploader\Facades\Uploader;
use Pharaonic\Laravel\Uploader\Tests\TestCase;

class ServiceAccessTest extends TestCase
{
    public function test_dependency_injection_the_facade_and_the_helpers_share_one_instance(): void
    {
        $injected = $this->app->make(UploaderService::class);

        $this->assertSame($injected, $this->app->make('pharaonic.uploader'));
        $this->assertSame($injected, Uploader::getFacadeRoot());

        Storage::fake('local');
        $upload = upload($this->realFile('notes.txt', 'Hello'));

        $this->assertTrue($upload->is(uploaded($upload->hash)));
    }

    public function test_options_follow_the_configuration_between_consecutive_operations(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        // The instance is already resolved (the route used it at boot) and is never rebuilt here.
        $first = Uploader::upload($this->realFile('a.txt', 'A'));

        config(['pharaonic.uploader.disk' => 'public', 'pharaonic.uploader.path' => 'tenant-2']);
        $second = Uploader::upload($this->realFile('b.txt', 'B'));

        config(['pharaonic.uploader.disk' => 'local', 'pharaonic.uploader.path' => '/']);
        $third = Uploader::upload($this->realFile('c.txt', 'C'));

        $this->assertSame('local', $first->disk);
        $this->assertSame('public', $second->disk);
        $this->assertStringStartsWith('tenant-2/', $second->path);
        $this->assertSame('local', $third->disk);
        $this->assertSame('local', Uploader::options()['disk']);
    }

    public function test_the_router_reads_the_current_options(): void
    {
        config(['pharaonic.uploader.uri' => '/media']);

        $this->assertSame('/media/{hash}', Uploader::route()->uri());
    }
}
