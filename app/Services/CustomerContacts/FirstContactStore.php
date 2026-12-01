<?php

namespace App\Services\CustomerContacts;

use RuntimeException;

/** Private single-host durable ledger. All mutations run under the same flock. */
class FirstContactStore
{
    public function directory(): string
    {
        return rtrim((string) config('first_contact.directory'), '/');
    }

    public function lock()
    {
        $dir = $this->directory();
        if (! is_dir($dir) && ! mkdir($dir, 0700, true)) {
            throw new RuntimeException('Cannot create private first-contact directory.');
        }
        chmod($dir, 0700);
        $handle = fopen($dir.'/runner.lock', 'c');
        chmod($dir.'/runner.lock', 0600);
        if (! $handle || ! flock($handle, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Another first-contact run owns the lock.');
        }

        return $handle;
    }

    public function read(string $key): ?array
    {
        $path = $this->path($key);

        return is_file($path) ? json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR) : null;
    }

    public function write(string $key, array $value): void
    {
        $path = $this->path($key);
        $tmp = $path.'.'.bin2hex(random_bytes(6)).'.tmp';
        $handle = fopen($tmp, 'x');
        if (! $handle) {
            throw new RuntimeException('Cannot persist first-contact intent.');
        }
        chmod($tmp, 0600);
        $json = json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        try {
            if (fwrite($handle, $json) !== strlen($json) || ! fflush($handle) || ! fsync($handle)) {
                throw new RuntimeException('Cannot flush first-contact intent.');
            }
        } finally {
            fclose($handle);
        }
        if (! rename($tmp, $path)) {
            throw new RuntimeException('Cannot commit first-contact intent.');
        }
    }

    public function orders(): array
    {
        return array_map(fn ($path) => json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR),
            glob($this->directory().'/order-*.json') ?: []);
    }

    private function path(string $key): string
    {
        if (! preg_match('/\A[a-zA-Z0-9_-]+\z/', $key)) {
            throw new RuntimeException('Invalid ledger key.');
        }

        return $this->directory().'/'.$key.'.json';
    }
}
