<?php

namespace App\Support;

use SensitiveParameter;

/**
 * Saves one setting in the .env file, for the places that generate a secret.
 */
final class EnvironmentFile
{
    public function __construct(private string $path)
    {
        //
    }

    public static function ofApp(): self
    {
        return new self(app()->environmentFilePath());
    }

    /**
     * Whether a setting can be saved: the file is there and can be written.
     */
    public function isWritable(): bool
    {
        return is_file($this->path) && is_writable($this->path);
    }

    /**
     * Save the value under the setting's name.
     *
     * Returns null when it was saved, otherwise the reason it was not: a missing file, a file that cannot be
     * written, or a value that is already set and may not be replaced.
     */
    public function save(string $setting, #[SensitiveParameter] string $value, bool $replace): ?string
    {
        $contents = is_file($this->path) ? file_get_contents($this->path) : false;

        if ($contents === false) {
            return 'missing';
        }

        if (! $replace && $this->isSet($setting, $contents)) {
            return 'set';
        }

        if (! is_writable($this->path)) {
            return 'unwritable';
        }

        $line = $setting.'='.$value;

        $contents = preg_match('/^'.$setting.'=.*$/m', $contents)
            ? preg_replace_callback('/^'.$setting.'=.*$/m', fn () => $line, $contents)
            : rtrim($contents, "\n")."\n{$line}\n";

        return file_put_contents($this->path, $contents) === false ? 'unwritable' : null;
    }

    /**
     * Whether the setting already has a value.
     */
    public function has(string $setting): bool
    {
        $contents = is_file($this->path) ? file_get_contents($this->path) : false;

        return $contents !== false && $this->isSet($setting, $contents);
    }

    private function isSet(string $setting, string $contents): bool
    {
        return preg_match('/^'.$setting.'=(.+)$/m', $contents, $matches) === 1 && trim($matches[1]) !== '';
    }
}
