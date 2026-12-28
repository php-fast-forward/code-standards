<?php

declare(strict_types=1);

namespace FastForward\CodeStandards\Tests\Distribution;

use PharData;

/** Compares the same exported bytes for synthetic snapshots and compiled packages. */
final class ArchiveContents
{
    /** @return array<string, string> Sorted archive-relative file names mapped to SHA-256 bytes. */
    public static function hashes(string $path): array
    {
        $archive = new PharData($path);
        $prefix = 'phar://' . $archive->getPath() . '/';
        $contents = [];
        foreach (new \RecursiveIteratorIterator($archive) as $file) {
            if ($file->isDir()) {
                continue;
            }
            $relative = substr($file->getPathname(), strlen($prefix));
            $contents[$relative] = hash_file('sha256', $file->getPathname());
        }
        ksort($contents);

        return $contents;
    }
}
