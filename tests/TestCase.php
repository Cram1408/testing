<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // BUG-027: keep the suite runnable on a fresh checkout with no
        // .env / APP_KEY. An ephemeral key is enough for sessions and
        // for the JWT secret fallback in config/jwt.php.
        if (! config('app.key')) {
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        }
    }
}
