<?php

namespace App\Services\ProductQuestions\Codex;

use App\Services\CustomerContacts\FirstContactStore;
use RuntimeException;

class Store extends FirstContactStore
{
    public function directory(): string
    {
        return rtrim((string) config('qa_codex.directory'), '/');
    }

    public function runDirectory(string $id): string
    {
        if (! preg_match('/\A[a-f0-9]{32}\z/', $id)) {
            throw new RuntimeException('Invalid QA run ID.');
        }
        $dir = $this->directory().'/'.$id;
        if (! is_dir($dir) && ! mkdir($dir, 0700, true)) {
            throw new RuntimeException('Cannot create QA evidence directory.');
        }
        chmod($dir, 0700);

        return $dir;
    }

    public function runStore(string $id): FirstContactStore
    {
        return new class($this->runDirectory($id)) extends FirstContactStore
        {
            public function __construct(private readonly string $dir) {}

            public function directory(): string
            {
                return $this->dir;
            }
        };
    }

    public static function hash(mixed $data): string
    {
        $sort = function (mixed $value) use (&$sort): mixed {
            if (! is_array($value)) {
                return $value;
            }
            if (! array_is_list($value)) {
                ksort($value);
            }

            return array_map($sort, $value);
        };

        return hash('sha256', json_encode($sort($data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
}
