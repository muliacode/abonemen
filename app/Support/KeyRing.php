<?php

namespace App\Support;

use App\Exceptions\ProtectionException;
use App\Models\Household;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use SensitiveParameter;

/**
 * Holds the keys that protect personal data.
 *
 * One master key lives in the environment. Each Household gets its own random
 * data key, stored in the database wrapped by the master key. Platform-wide
 * data such as sign-in emails is protected with a platform key and a blind
 * index key, which are stored wrapped by the master key too, so that changing
 * the master key only wraps them again and re-encrypts no data (ADR 0030). An
 * install made before that holds them as values derived from the master key,
 * and reads them the same way until it stores them.
 */
final class KeyRing
{
    private const CIPHER = 'aes-256-gcm';

    /** What the key check seals: it proves that the master key in the environment is the one the install was made with. */
    private const CHECK_MARKER = 'abonemen master key check';

    /** @var array<string, string> Unwrapped household keys, by master key fingerprint and wrapped key. */
    private array $unwrapped = [];

    /** @var array<int, string> */
    private array $wrappedByHousehold = [];

    /** @var array<string, string> Platform and blind index keys, by master key fingerprint and name. */
    private array $platformKeys = [];

    /** @var array<string, true> Master keys, by fingerprint, that passed the key check. */
    private array $checked = [];

    public function __construct(private InstanceKeys $instanceKeys)
    {
        //
    }

    /**
     * Make a new Household data key, returning it and the wrapped form to store in the database.
     *
     * @return array{0: string, 1: string}
     */
    public function newHouseholdKey(): array
    {
        $key = random_bytes(32);

        return [$key, $this->encrypt($key, $this->masterKey())];
    }

    /**
     * Get a Household's data key from the wrapped form stored in the database.
     */
    public function householdKey(string $wrapped): string
    {
        return $this->unwrap($wrapped);
    }

    /**
     * Get the key that protects the data of the Household with the given id.
     */
    public function householdKeyById(int $householdId): string
    {
        if (! isset($this->wrappedByHousehold[$householdId])) {
            $wrapped = Household::query()->whereKey($householdId)->value('data_key');

            if (! is_string($wrapped)) {
                throw ProtectionException::unknownHousehold($householdId);
            }

            $this->wrappedByHousehold[$householdId] = $wrapped;
        }

        return $this->unwrap($this->wrappedByHousehold[$householdId]);
    }

    /**
     * Get the key that protects platform-wide data, such as sign-in emails.
     */
    public function platformKey(): string
    {
        return $this->platformKeyUnder($this->masterKey());
    }

    /**
     * Get the key used to build blind indexes.
     */
    public function blindIndexKey(): string
    {
        return $this->blindIndexKeyUnder($this->masterKey());
    }

    /**
     * The platform key as the given master key holds it: stored, or derived when the install has not stored it yet.
     */
    public function platformKeyUnder(#[SensitiveParameter] string $master): string
    {
        return $this->storedKeyUnder($master, InstanceKeys::PLATFORM, 'abonemen/protected-platform-data');
    }

    /**
     * The blind index key as the given master key holds it: stored, or derived when the install has not stored it yet.
     */
    public function blindIndexKeyUnder(#[SensitiveParameter] string $master): string
    {
        return $this->storedKeyUnder($master, InstanceKeys::BLIND_INDEX, 'abonemen/blind-index');
    }

    /**
     * Protect a value with the given key.
     */
    public function seal(string $plaintext, #[SensitiveParameter] string $key): string
    {
        return $this->encrypt($plaintext, $key);
    }

    /**
     * Read a protected value with the given key.
     */
    public function open(string $ciphertext, #[SensitiveParameter] string $key): string
    {
        try {
            return (new Encrypter($key, self::CIPHER))->decryptString($ciphertext);
        } catch (DecryptException) {
            throw ProtectionException::unreadableValue();
        }
    }

    /**
     * Wrap a key with the given master key, so that it can be kept in the database.
     */
    public function wrap(#[SensitiveParameter] string $key, #[SensitiveParameter] string $master): string
    {
        return $this->encrypt($key, $master);
    }

    /**
     * Unwrap a key with the given master key.
     *
     * @throws ProtectionException when the master key is not the one that wrapped it
     */
    public function unwrapWith(#[SensitiveParameter] string $master, string $wrapped): string
    {
        try {
            return (new Encrypter($master, self::CIPHER))->decryptString($wrapped);
        } catch (DecryptException) {
            throw ProtectionException::wrongMasterKey();
        }
    }

    /**
     * The value that proves which master key an install was made with, to store with it.
     */
    public function makeKeyCheck(#[SensitiveParameter] string $master): string
    {
        return $this->encrypt(self::CHECK_MARKER, $master);
    }

    /**
     * Whether the given master key is the one the install was made with. An install without a key check cannot say,
     * and that counts as a match: the check is there to catch a wrong key, not to demand a stored one.
     */
    public function matchesInstall(#[SensitiveParameter] string $master): bool
    {
        $fingerprint = hash('sha256', $master);

        if (isset($this->checked[$fingerprint])) {
            return true;
        }

        $check = $this->instanceKeys->get(InstanceKeys::CHECK);

        if ($check === null) {
            return true;
        }

        try {
            $matches = hash_equals(self::CHECK_MARKER, (new Encrypter($master, self::CIPHER))->decryptString($check));
        } catch (DecryptException) {
            $matches = false;
        }

        if ($matches) {
            $this->checked[$fingerprint] = true;
        }

        return $matches;
    }

    /**
     * Stop with the same clear message as reading protected data does, when the configured master key is not the one
     * the install was made with. Signing in and registering ask first, because a wrong key would otherwise look like a
     * wrong password, or make accounts that cannot be read afterwards.
     *
     * @throws ProtectionException
     */
    public function assertMatchesInstall(): void
    {
        if (! $this->matchesInstall($this->masterKey())) {
            throw ProtectionException::wrongMasterKey();
        }
    }

    /**
     * Forget what was read, after the keys in the database or the master key changed.
     */
    public function flush(): void
    {
        $this->unwrapped = [];
        $this->wrappedByHousehold = [];
        $this->platformKeys = [];
        $this->checked = [];
    }

    /**
     * The master key from the environment, as 32 bytes. It goes nowhere but into the functions that wrap and unwrap.
     *
     * @throws ProtectionException when it is missing or not valid
     */
    public function masterKey(): string
    {
        return self::parseMasterKey(config('protection.master_key'));
    }

    /**
     * Read a master key as it is written in the environment: "base64:" and 32 random bytes.
     *
     * @throws ProtectionException when it is missing or not valid
     */
    public static function parseMasterKey(#[SensitiveParameter] mixed $configured): string
    {
        if (! is_string($configured) || $configured === '') {
            throw ProtectionException::masterKeyMissing();
        }

        $key = str_starts_with($configured, 'base64:') ? base64_decode(substr($configured, 7), true) : false;

        if ($key === false || strlen($key) !== 32) {
            throw ProtectionException::masterKeyInvalid();
        }

        return $key;
    }

    /**
     * Write a master key as it is kept in the environment.
     */
    public static function formatMasterKey(#[SensitiveParameter] string $master): string
    {
        return 'base64:'.base64_encode($master);
    }

    private function encrypt(string $plaintext, #[SensitiveParameter] string $key): string
    {
        return (new Encrypter($key, self::CIPHER))->encryptString($plaintext);
    }

    private function unwrap(string $wrapped): string
    {
        $master = $this->masterKey();

        return $this->unwrapped[hash('sha256', $master).'|'.$wrapped] ??= $this->unwrapWith($master, $wrapped);
    }

    private function storedKeyUnder(#[SensitiveParameter] string $master, string $name, string $purpose): string
    {
        $slot = hash('sha256', $master).'|'.$name;

        if (isset($this->platformKeys[$slot])) {
            return $this->platformKeys[$slot];
        }

        $wrapped = $this->instanceKeys->get($name);

        return $this->platformKeys[$slot] = $wrapped === null
            ? hash_hkdf('sha256', $master, 32, $purpose)
            : $this->unwrapWith($master, $wrapped);
    }
}
