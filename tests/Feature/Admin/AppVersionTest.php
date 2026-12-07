<?php

use App\Models\Setting;
use App\Models\User;
use App\Space\InstallUtils;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;

beforeEach(function () {
    Artisan::call('db:seed', ['--class' => 'DatabaseSeeder', '--force' => true]);
    Artisan::call('db:seed', ['--class' => 'DemoSeeder', '--force' => true]);

    $user = User::find(1);
    $this->withHeaders([
        'company' => $user->companies()->first()->id,
    ]);
    Sanctum::actingAs(
        $user,
        ['*']
    );
});

it('returns the fork version from settings on the app version endpoint', function () {
    Setting::setSetting('version', InstallUtils::getFileVersion().'.1');

    getJson('/api/v1/app/version')
        ->assertOk()
        ->assertJson(['version' => InstallUtils::getFileVersion().'.1']);
});

it('falls back to version.md on the app version endpoint when the setting is stale', function () {
    Setting::setSetting('version', '2.4.7');

    getJson('/api/v1/app/version')
        ->assertOk()
        ->assertJson(['version' => InstallUtils::getFileVersion()]);
});

it('passes the full fork version through the update check', function () {
    Setting::setSetting('version', InstallUtils::getFileVersion().'.1');

    $history = [];
    $mock = new MockHandler([
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'success' => false,
            'release' => null,
        ])),
    ]);
    $stack = HandlerStack::create($mock);
    $stack->push(Middleware::history($history));
    config([
        'invoiceshelf.base_url' => 'http://update-check.test',
        'invoiceshelf.guzzle_handler' => $stack,
    ]);

    getJson('/api/v1/check/update')
        ->assertOk()
        ->assertJson(['success' => false]);

    expect($history)->toHaveCount(1);
    expect((string) $history[0]['request']->getUri())
        ->toContain('releases/update-check/'.InstallUtils::getFileVersion().'.1')
        ->toContain('channel=stable');
});
