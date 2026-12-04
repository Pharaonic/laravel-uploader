<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Pharaonic\Laravel\Uploader\Facades\Uploader;
use Pharaonic\Laravel\Uploader\Processing\Video;
use Pharaonic\Laravel\Uploader\Support\Messages;

function localizationMissingPathMessage(): string
{
    try {
        Uploader::upload('/nonexistent/file.txt');
    } catch (InvalidArgumentException $e) {
        return $e->getMessage();
    }

    throw new RuntimeException('The upload should fail.');
}

test('messages follow the current locale', function () {
    $this->assertSame('The file path does not exist.', localizationMissingPathMessage());

    $this->app->setLocale('ar');
    $this->assertSame('مسار الملف غير موجود.', localizationMissingPathMessage());

    $this->app->setLocale('en');
    $this->assertSame('The file path does not exist.', localizationMissingPathMessage());
});

test('replacements are applied in both languages', function () {
    $this->app->setLocale('ar');

    try {
        Video::make()->codec('vp1');
        $this->fail('The codec should be refused.');
    } catch (InvalidArgumentException $e) {
        $this->assertStringContainsString('[vp1]', $e->getMessage());
        $this->assertStringContainsString('h264', $e->getMessage());
        $this->assertStringStartsWith('ترميز الفيديو', $e->getMessage());
    }
});

test('the application can override a message', function () {
    $this->app['translator']->addLines(['messages.path_missing' => 'No such file.'], 'en', 'uploader');

    $this->assertSame('No such file.', localizationMissingPathMessage());
});

test('an unknown locale falls back to english', function () {
    $this->app->setLocale('fr');

    $this->assertSame('The file path does not exist.', localizationMissingPathMessage());
});

test('english is used without a translator', function () {
    $container = Container::getInstance();
    Container::setInstance(new Container);

    try {
        $this->assertSame('The video bitrate must be at least 1 kbit/s.', Messages::get('video_bitrate'));
        $this->assertSame('The CRF must be between 0 and 63.', Messages::get('video_crf'));
        $this->assertSame('ffmpeg timed out after 5 seconds.', Messages::get('binary_timeout', ['binary' => 'ffmpeg', 'seconds' => 5]));
    } finally {
        Container::setInstance($container);
    }
});

test('every english message has an arabic translation', function () {
    $english = require __DIR__.'/../../resources/lang/en/messages.php';
    $arabic = require __DIR__.'/../../resources/lang/ar/messages.php';

    $this->assertSame(array_keys($english), array_keys($arabic));

    foreach ($english as $key => $line) {
        preg_match_all('/:[a-z]+/', $line, $expected);
        preg_match_all('/:[a-z]+/', $arabic[$key], $actual);
        sort($expected[0]);
        sort($actual[0]);
        $this->assertSame($expected[0], $actual[0], 'Placeholders of '.$key);
    }
});

test('the process command speaks the locale', function () {
    $this->app->setLocale('ar');

    $this->artisan('uploader:process')
        ->expectsOutput('لا توجد ملفات مرفوعة للمعالجة.')
        ->assertExitCode(0);
});
