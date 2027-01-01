<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The rows of the instance_keys table: the key check, the keys the master key wraps, and the public half of the
 * recovery key. Nothing in it is readable without the master key or the recovery key (ADR 0030).
 *
 * A fresh install reads it before its first migration has run, and then it has nothing.
 */
final class InstanceKeys
{
    public const CHECK = 'key_check';

    public const PLATFORM = 'platform_key';

    public const BLIND_INDEX = 'blind_index_key';

    public const RECOVERY_PUBLIC = 'recovery_public_key';

    public const RECOVERY_SEALED = 'recovery_sealed_master_key';

    public const RECOVERY_REQUIRED = 'recovery_required';

    private bool $tableExists = false;

    public function get(string $name): ?string
    {
        if (! $this->available()) {
            return null;
        }

        $value = DB::table('instance_keys')->where('name', $name)->value('value');

        return is_string($value) ? $value : null;
    }

    public function put(string $name, string $value): void
    {
        DB::table('instance_keys')->upsert(
            [['name' => $name, 'value' => $value, 'created_at' => now(), 'updated_at' => now()]],
            ['name'],
            ['value', 'updated_at'],
        );
    }

    public function forget(string $name): void
    {
        if ($this->available()) {
            DB::table('instance_keys')->where('name', $name)->delete();
        }
    }

    /**
     * Whether the table exists. Once it does it is not asked again; before that it is, because a migration makes it.
     */
    public function available(): bool
    {
        return $this->tableExists = $this->tableExists || Schema::hasTable('instance_keys');
    }
}
