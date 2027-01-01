<?php

namespace App\Support;

use App\Exceptions\ProtectionException;
use SensitiveParameter;

/**
 * The recovery key: a secret that lets the Instance Admin get the master key back if it is lost.
 *
 * It is the secret half of a key pair. The database keeps only the public half and the master key sealed to it, so
 * the database can make a new sealed copy whenever the master key changes without ever holding the secret, and
 * nothing in the database, the logs or the session afterwards can read it (ADR 0030).
 *
 * Written out, it is thirteen groups of four letters and digits that are easy to tell apart (no 0, O, 1 or I),
 * followed by a fourteenth group that checks the others, so that a typing mistake is caught before anything is tried.
 */
final class RecoveryKey
{
    /** Crockford-like: 32 symbols, none that look alike. */
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public const KEY_GROUPS = 13;

    private function __construct(#[SensitiveParameter] private readonly string $secret)
    {
        //
    }

    public static function make(): self
    {
        return new self(sodium_crypto_box_secretkey(sodium_crypto_box_keypair()));
    }

    /**
     * Read a recovery key as somebody typed or pasted it, in any case and with or without the dashes and spaces.
     *
     * @throws ProtectionException when it is not a recovery key, or has a typing mistake
     */
    public static function parse(#[SensitiveParameter] string $text): self
    {
        $symbols = preg_replace('/[\s-]+/', '', strtoupper($text)) ?? '';

        if (strlen($symbols) !== (self::KEY_GROUPS + 1) * 4 || strspn($symbols, self::ALPHABET) !== strlen($symbols)) {
            throw ProtectionException::recoveryKeyInvalid();
        }

        $secret = self::decode(substr($symbols, 0, self::KEY_GROUPS * 4));

        if ($secret === null || ! hash_equals(self::checkGroup($secret), substr($symbols, self::KEY_GROUPS * 4))) {
            throw ProtectionException::recoveryKeyInvalid();
        }

        return new self($secret);
    }

    /**
     * Seal the master key so that only the holder of the recovery key can open it.
     */
    public static function seal(#[SensitiveParameter] string $masterKey, string $publicKey): string
    {
        return sodium_crypto_box_seal($masterKey, $publicKey);
    }

    /**
     * The public half, which is all the database keeps.
     */
    public function publicKey(): string
    {
        return sodium_crypto_box_publickey_from_secretkey($this->secret);
    }

    /**
     * Open what was sealed to this key, or null when it was sealed to another.
     */
    public function open(string $sealed): ?string
    {
        $opened = sodium_crypto_box_seal_open($sealed, sodium_crypto_box_keypair_from_secretkey_and_publickey($this->secret, $this->publicKey()));

        return $opened === false ? null : $opened;
    }

    /**
     * The fourteen groups, in order.
     *
     * @return list<string>
     */
    public function groups(): array
    {
        $symbols = self::encode($this->secret).self::checkGroup($this->secret);

        return str_split($symbols, 4);
    }

    /**
     * The key as it is shown and saved.
     */
    public function toString(): string
    {
        return implode('-', $this->groups());
    }

    /**
     * Whether the text is the given group of this key, however it was typed.
     */
    public function hasGroup(int $position, #[SensitiveParameter] string $typed): bool
    {
        $groups = $this->groups();
        $typed = preg_replace('/[\s-]+/', '', strtoupper($typed)) ?? '';

        return isset($groups[$position - 1]) && hash_equals($groups[$position - 1], $typed);
    }

    /**
     * Never written out by accident: a log line, a dump or an exception that holds this object shows nothing.
     *
     * @return array<string, never>
     */
    public function __debugInfo(): array
    {
        return [];
    }

    public function __serialize(): array
    {
        throw new \LogicException('A recovery key is never serialized.');
    }

    public function __toString(): string
    {
        return '[recovery key]';
    }

    private static function checkGroup(string $secret): string
    {
        return substr(self::encode(hash('sha256', 'abonemen/recovery-key-check'.$secret, true)), 0, 4);
    }

    private static function encode(string $bytes): string
    {
        $bits = '';

        foreach (str_split($bytes) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }

        $symbols = '';

        foreach (str_split(str_pad($bits, (int) (ceil(strlen($bits) / 5) * 5), '0'), 5) as $chunk) {
            $symbols .= self::ALPHABET[intval($chunk, 2)];
        }

        return $symbols;
    }

    /**
     * The 32 bytes behind 52 symbols, or null when the leftover bits are not empty (so it is not a key we wrote).
     */
    private static function decode(string $symbols): ?string
    {
        $bits = '';

        foreach (str_split($symbols) as $symbol) {
            $bits .= str_pad(decbin((int) strpos(self::ALPHABET, $symbol)), 5, '0', STR_PAD_LEFT);
        }

        if (strlen($bits) !== 260 || substr($bits, 256) !== '0000') {
            return null;
        }

        $bytes = '';

        foreach (str_split(substr($bits, 0, 256), 8) as $byte) {
            $bytes .= chr(intval($byte, 2));
        }

        return $bytes;
    }
}
