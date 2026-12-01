<?php

namespace Tests\Feature;

use Tests\TestCase;

class CorsTest extends TestCase
{
    public function test_frontend_origin_is_allowed_on_preflight(): void
    {
        $this->call('OPTIONS', '/api/v1/public/salon-ama', [], [], [], [
            'HTTP_ORIGIN' => 'http://localhost:3000',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
        ])->assertNoContent()->assertHeader('Access-Control-Allow-Origin', 'http://localhost:3000');
    }

    public function test_other_origins_are_not_allowed(): void
    {
        $response = $this->call('OPTIONS', '/api/v1/public/salon-ama', [], [], [], [
            'HTTP_ORIGIN' => 'https://evil.example',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
        ]);

        // Le navigateur compare cet en-tête à l'origine de la page : il ne doit être ni « * » ni l'origine étrangère.
        $this->assertNotContains($response->headers->get('Access-Control-Allow-Origin'), ['*', 'https://evil.example']);
    }

    public function test_authorization_header_is_allowed(): void
    {
        $this->call('OPTIONS', '/api/v1/me', [], [], [], [
            'HTTP_ORIGIN' => 'http://localhost:3000',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'authorization',
        ])->assertHeader('Access-Control-Allow-Headers', 'Content-Type, Authorization, Accept, X-Requested-With');
    }
}
