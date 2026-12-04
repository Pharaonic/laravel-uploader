<?php

declare(strict_types=1);

use Pharaonic\Laravel\Uploader\Tests\LegacyConfigTestCase;
use Pharaonic\Laravel\Uploader\Tests\RefreshDatabaseTestCase;
use Pharaonic\Laravel\Uploader\Tests\TestCase;

uses(TestCase::class)->in('Feature', 'Unit');
uses(LegacyConfigTestCase::class)->in('Legacy');
uses(RefreshDatabaseTestCase::class)->in('RefreshDatabase');
