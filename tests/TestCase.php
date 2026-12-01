<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Every Laravel HTTP request must be explicitly faked. Local .env files
        // may contain production endpoints; tests must never contact them.
        Http::preventStrayRequests();
    }
}
