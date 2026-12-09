<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

it('trusts forwarded headers from the proxy for scheme and client ip', function () {
    Route::middleware('web')->get('/_proxy-probe', fn (Request $request) => [
        'secure' => $request->isSecure(),
        'ip' => $request->ip(),
        'url' => $request->url(),
    ]);

    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.5'])
        ->getJson('/_proxy-probe', ['X-Forwarded-Proto' => 'https', 'X-Forwarded-For' => '203.0.113.9', 'X-Forwarded-Host' => 'example.test'])
        ->assertOk()
        ->assertJson(['secure' => true, 'ip' => '203.0.113.9', 'url' => 'https://example.test/_proxy-probe']);
});

it('limits webhooks per real client ip behind the proxy', function () {
    config(['services.pixelforge.webhook_secret' => 'test-secret']);

    $post = fn (string $ip) => $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.5'])
        ->postJson('/webhooks/pixelforge', [], ['X-Forwarded-For' => $ip]);

    foreach (range(1, 600) as $_) {
        $post('203.0.113.1');
    }

    $post('203.0.113.1')->assertStatus(429);
    $post('203.0.113.2')->assertStatus(400);
});

it('configures the s3 disk as private and reads the cloud bucket variables', function () {
    expect(config('filesystems.disks.s3.visibility'))->toBe('private');

    $source = file_get_contents(config_path('filesystems.php'));

    expect($source)->toContain('AWS_ENDPOINT_URL')->toContain("env('AWS_REGION'");
});
