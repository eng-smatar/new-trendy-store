<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;
use Monolog\Handler\NullHandler;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        // Tests must not write into the real Mart log.
        config(['logging.channels.mart' => ['driver' => 'monolog', 'handler' => NullHandler::class]]);

        // No test may reach the real Mart.
        Http::preventStrayRequests();
    }
}
