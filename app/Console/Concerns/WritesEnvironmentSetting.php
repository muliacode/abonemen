<?php

namespace App\Console\Concerns;

use App\Support\EnvironmentFile;
use SensitiveParameter;

/**
 * Saves one setting in the .env file, for commands that generate a secret.
 */
trait WritesEnvironmentSetting
{
    /**
     * Save the value under the setting's name.
     *
     * Returns null when it was saved, otherwise the reason it was not: a missing file, a file that cannot be
     * written, or a value that is already set and may not be replaced.
     */
    private function saveSetting(string $setting, #[SensitiveParameter] string $value, bool $replace): ?string
    {
        return (new EnvironmentFile($this->laravel->environmentFilePath()))->save($setting, $value, $replace);
    }
}
