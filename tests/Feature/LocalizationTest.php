<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Uploader\Tests\Feature;

use Illuminate\Container\Container;
use InvalidArgumentException;
use Pharaonic\Laravel\Uploader\Facades\Uploader;
use Pharaonic\Laravel\Uploader\Processing\Video;
use Pharaonic\Laravel\Uploader\Support\Messages;
use Pharaonic\Laravel\Uploader\Tests\TestCase;

class LocalizationTest extends TestCase
{
    private function missingPathMessage(): string
    {
        try {
            Uploader::upload('/nonexistent/file.txt');
        } catch (InvalidArgumentException $e) {
            return $e->getMessage();
        }

        $this->fail('The upload should fail.');
    }

    public function test_messages_follow_the_current_locale(): void
    {
        $this->assertSame('The file path does not exist.', $this->missingPathMessage());

        $this->app->setLocale('ar');
        $this->assertSame('مسار الملف غير موجود.', $this->missingPathMessage());

        $this->app->setLocale('en');
        $this->assertSame('The file path does not exist.', $this->missingPathMessage());
    }

    public function test_replacements_are_applied_in_both_languages(): void
    {
        $this->app->setLocale('ar');

        try {
            Video::make()->codec('vp1');
            $this->fail('The codec should be refused.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('[vp1]', $e->getMessage());
            $this->assertStringContainsString('h264', $e->getMessage());
            $this->assertStringStartsWith('ترميز الفيديو', $e->getMessage());
        }
    }

    public function test_the_application_can_override_a_message(): void
    {
        $this->app['translator']->addLines(['messages.path_missing' => 'No such file.'], 'en', 'uploader');

        $this->assertSame('No such file.', $this->missingPathMessage());
    }

    public function test_an_unknown_locale_falls_back_to_english(): void
    {
        $this->app->setLocale('fr');

        $this->assertSame('The file path does not exist.', $this->missingPathMessage());
    }

    public function test_english_is_used_without_a_translator(): void
    {
        $container = Container::getInstance();
        Container::setInstance(new Container);

        try {
            $this->assertSame('The video bitrate must be at least 1 kbit/s.', Messages::get('video_bitrate'));
            $this->assertSame('The CRF must be between 0 and 63.', Messages::get('video_crf'));
            $this->assertSame('ffmpeg timed out after 5 seconds.', Messages::get('binary_timeout', ['binary' => 'ffmpeg', 'seconds' => 5]));
        } finally {
            Container::setInstance($container);
        }
    }

    public function test_every_english_message_has_an_arabic_translation(): void
    {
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
    }

    public function test_the_process_command_speaks_the_locale(): void
    {
        $this->app->setLocale('ar');

        $this->artisan('uploader:process')
            ->expectsOutput('لا توجد ملفات مرفوعة للمعالجة.')
            ->assertExitCode(0);
    }
}
