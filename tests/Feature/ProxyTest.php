<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ProxyTest extends TestCase
{
    public function test_behind_nginx_links_are_https_and_the_visitor_keeps_their_own_address(): void
    {
        Route::get('/_proxy', fn (Request $request) => [url('/x'), $request->ip()]);

        $this->withHeaders([
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-For' => '203.0.113.7',
            // Not trusted: a visitor must not be able to choose where our links lead
            'X-Forwarded-Host' => 'evil.example',
        ])->getJson('http://nomeat.test/_proxy')->assertExactJson(['https://nomeat.test/x', '203.0.113.7']);
    }
}
