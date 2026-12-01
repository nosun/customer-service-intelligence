<?php

namespace App\Services\CustomerContacts\Investigation;

use App\Services\CustomerContacts\FirstContactStore;
use RuntimeException;

/** Private, atomic files; callers serialize each order with orderLock(). */
class InvestigationStore extends FirstContactStore
{
    public function directory(): string
    {
        return rtrim((string) config('contact_investigation.directory'), '/');
    }

    public function orderLock(string $order)
    {
        self::assertOrder($order);
        $root = parent::lock();
        try {
            $handle = fopen($this->directory().'/'.$order.'.lock', 'c');
            if (! $handle || ! chmod($this->directory().'/'.$order.'.lock', 0600) || ! flock($handle, LOCK_EX | LOCK_NB)) {
                if (is_resource($handle)) {
                    fclose($handle);
                }
                throw new RuntimeException('Another investigation owns this order.');
            }

            return $handle;
        } finally {
            flock($root, LOCK_UN);
            fclose($root);
        }
    }

    public function runDirectory(string $id): string
    {
        if (! preg_match('/\A[a-f0-9]{32}\z/', $id)) {
            throw new RuntimeException('Invalid investigation run ID.');
        }
        $path = $this->directory().'/'.$id;
        if (! is_dir($path) && ! mkdir($path, 0700, true)) {
            throw new RuntimeException('Cannot create investigation directory.');
        }
        chmod($path, 0700);

        return $path;
    }

    public function runStore(string $id): FirstContactStore
    {
        $dir = $this->runDirectory($id);

        return new class($dir) extends FirstContactStore
        {
            public function __construct(private string $dir) {}

            public function directory(): string
            {
                return $this->dir;
            }
        };
    }

    public static function assertOrder(string $number): void
    {
        if (! preg_match('/\A(?:dad|ebd)\d{8}-\d+\z/', $number)) {
            throw new RuntimeException('Only Seawave dad/ebd orders are supported.');
        }
    }
}
