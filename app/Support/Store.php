<?php

namespace App\Support;

use Illuminate\Support\Facades\Hash;

class Store
{
    public static function run(callable $fn)
    {
        $file = storage_path('app/pansgol.json');
        $dir = dirname($file);

        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException("Unable to create storage directory: {$dir}");
        }

        $lock = fopen("{$file}.lock", 'c');
        if ($lock === false) {
            throw new \RuntimeException("Unable to open storage lock file: {$file}.lock");
        }

        flock($lock, LOCK_EX);
        try {
            if (is_file($file)) {
                $raw = file_get_contents($file);
                if ($raw === false) {
                    throw new \RuntimeException("Unable to read data store: {$file}");
                }
                $d = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            } else {
                $d = [
                    'v' => 1,
                    'pws' => [Hash::make('12345678'), Hash::make('12345678')],
                    'data' => ['students' => [], 'sms' => []],
                ];
            }

            $result = $fn($d);

            $encoded = json_encode($d, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $tmp = "{$file}.tmp";
            if (file_put_contents($tmp, $encoded) === false) {
                throw new \RuntimeException("Unable to write temporary data store: {$tmp}");
            }
            if (!rename($tmp, $file)) {
                @unlink($tmp);
                throw new \RuntimeException("Unable to replace data store: {$file}");
            }

            return $result;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public static function phones(array $s): array
    {
        return array_values(array_filter([$s['phone'] ?? '', ...($s['more'] ?? [])]));
    }
}
