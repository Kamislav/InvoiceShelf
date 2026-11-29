<?php

namespace App\Space;

use App\Models\Setting;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\File;

class InstallUtils
{
    /**
     * Check if database is created
     *
     * @return bool
     */
    public static function isDbCreated()
    {
        return self::tableExists('users');
    }

    /**
     * Check if database is created
     *
     * @return bool|int|string
     */
    public static function tableExists($table)
    {
        static $cache = [];

        if (isset($cache[$table])) {
            return $cache[$table];
        }

        try {
            $flag = \Schema::hasTable($table);
        } catch (QueryException|\Exception $e) {
            $flag = false;
        }

        $cache[$table] = $flag;

        return $cache[$table];
    }

    /**
     * Set the app version
     *
     * @return void
     */
    public static function setCurrentVersion()
    {
        $version = static::getFileVersion();
        if (! $version) {
            return;
        }
        Setting::setSetting('version', $version);
    }

    /**
     * Version shown in the admin and sent to the update check.
     *
     * Uses settings.version when it matches version.md or is a build of
     * it (for example 2.4.8.1). Otherwise falls back to version.md.
     */
    public static function getCurrentVersion(): string
    {
        $fileVersion = static::getFileVersion();
        $setting = Setting::getSetting('version');
        $setting = is_string($setting) ? trim($setting) : $setting;

        if (
            $fileVersion !== ''
            && is_string($setting)
            && $setting !== ''
            && ($setting === $fileVersion || str_starts_with($setting, $fileVersion.'.'))
        ) {
            return $setting;
        }

        return $fileVersion;
    }

    public static function getFileVersion(): string
    {
        return (string) preg_replace('~[\r\n]+~', '', File::get(base_path('version.md')));
    }
}
