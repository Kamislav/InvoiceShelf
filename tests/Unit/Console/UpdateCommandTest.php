<?php

use App\Console\Commands\UpdateCommand;
use App\Models\Setting;
use App\Space\InstallUtils;

it('reads installed version from version file', function () {
    $command = app(UpdateCommand::class);
    $expectedVersion = preg_replace('~[\r\n]+~', '', file_get_contents(base_path('version.md')));

    expect($command->getInstalledVersion())->toBe($expectedVersion);
});

it('reads the fork build number from settings as the installed version', function () {
    Setting::setSetting('version', InstallUtils::getFileVersion().'.1');

    expect(app(UpdateCommand::class)->getInstalledVersion())->toBe(InstallUtils::getFileVersion().'.1');
});

it('falls back to version.md when the installed setting is stale', function () {
    Setting::setSetting('version', '2.4.7');

    expect(app(UpdateCommand::class)->getInstalledVersion())->toBe(InstallUtils::getFileVersion());
});
