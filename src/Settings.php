<?php

declare(strict_types=1);

namespace NolvikoExt\Newsletter;

use RuntimeException;
use Throwable;

/** Hourly limit and the key that signs unsubscribe links, in the extension's private storage. */
final class Settings
{
    public const DEFAULT_LIMIT = 100;

    public function __construct(private readonly string $directory)
    {
    }

    public function limit(): int
    {
        $limit = $this->read()['limit'] ?? null;

        return is_int($limit) ? max(10, min(10000, $limit)) : self::DEFAULT_LIMIT;
    }

    public function saveLimit(int $limit): void
    {
        $this->write(['limit' => max(10, min(10000, $limit))] + $this->read());
    }

    /** Created once; a new key would break the links of mail already sent. */
    public function key(): string
    {
        $key = $this->read()['key'] ?? null;
        if (is_string($key) && preg_match('/^[a-f0-9]{64}$/D', $key) === 1) {
            return $key;
        }
        $key = bin2hex(random_bytes(32));
        $this->write(['key' => $key] + $this->read());

        return $key;
    }

    /** @return array<string, mixed> */
    private function read(): array
    {
        try {
            $file = $this->directory . '/settings.json';
            $raw = is_file($file) && !is_link($file) ? json_decode((string) file_get_contents($file), true, 4) : null;
        } catch (Throwable) {
            $raw = null;
        }

        return is_array($raw) ? $raw : [];
    }

    /** @param array<string, mixed> $data */
    private function write(array $data): void
    {
        $file = $this->directory . '/settings.json';
        $temporary = $file . '.' . bin2hex(random_bytes(6));
        if (
            @file_put_contents($temporary, json_encode($data, JSON_THROW_ON_ERROR), LOCK_EX) === false
            || !@chmod($temporary, 0600) || !@rename($temporary, $file)
        ) {
            @unlink($temporary);
            throw new RuntimeException('settings_unwritable');
        }
    }
}
