<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Tests\TestCase;

class OfflinePasswordRulesTest extends TestCase
{
    public function test_production_password_strength_checks_do_not_make_network_calls(): void
    {
        $environment = app()->environment();
        app()->detectEnvironment(fn () => 'production');
        Http::preventStrayRequests();
        try {
            self::assertFalse(Validator::make(['password' => 'Strong-Example123!'], ['password' => Password::defaults()])->fails());
            self::assertTrue(Validator::make(['password' => 'onlylowercase'], ['password' => Password::defaults()])->fails());
            Http::assertNothingSent();
        } finally {
            app()->detectEnvironment(fn () => $environment);
        }
    }
}
