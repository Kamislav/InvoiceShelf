<?php

use App\Models\Setting;
use App\Space\InstallUtils;

it('uses the fork build number from settings when it starts with version.md', function () {
    Setting::setSetting('version', InstallUtils::getFileVersion().'.1');

    expect(InstallUtils::getCurrentVersion())->toBe(InstallUtils::getFileVersion().'.1');
});

it('uses settings.version when it matches version.md exactly', function () {
    $fileVersion = InstallUtils::getFileVersion();
    Setting::setSetting('version', $fileVersion);

    expect(InstallUtils::getCurrentVersion())->toBe($fileVersion);
});

it('falls back to version.md when the setting is missing', function () {
    Setting::whereOption('version')->delete();

    expect(InstallUtils::getCurrentVersion())->toBe(InstallUtils::getFileVersion());
});

it('falls back to version.md when the setting is stale or unrelated', function () {
    $fileVersion = InstallUtils::getFileVersion();

    Setting::setSetting('version', '2.4.7');
    expect(InstallUtils::getCurrentVersion())->toBe($fileVersion);

    Setting::setSetting('version', '3.0.0');
    expect(InstallUtils::getCurrentVersion())->toBe($fileVersion);

    Setting::setSetting('version', InstallUtils::getFileVersion().'0');
    expect(InstallUtils::getCurrentVersion())->toBe($fileVersion);
});
