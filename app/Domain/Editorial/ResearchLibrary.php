<?php

namespace App\Domain\Editorial;

class ResearchLibrary
{
    private function path(string $legacyPath): string
    {
        static $manifest;
        $manifest ??= json_decode(file_get_contents(database_path('schema/source-library.json')), true, 512, JSON_THROW_ON_ERROR);
        if (! isset($manifest[$legacyPath])) {
            throw new \InvalidArgumentException('Unknown preserved research artifact');
        }
        $root = realpath(database_path('schema/research/legacy'));
        $path = realpath(database_path('schema/research/legacy/'.$legacyPath));
        if (! $root || ! $path || ! str_starts_with($path, $root.'/') || ! is_file($path) || filesize($path) !== $manifest[$legacyPath]['bytes'] || ! hash_equals($manifest[$legacyPath]['sha256'], hash_file('sha256', $path))) {
            throw new \RuntimeException('Preserved research artifact integrity failure');
        }

        return $path;
    }

    public function read(string $legacyPath): mixed
    {
        return json_decode(file_get_contents($this->path($legacyPath)), false, 512, JSON_THROW_ON_ERROR);
    }

    public function hash(string $legacyPath): string
    {
        return hash_file('sha256', $this->path($legacyPath));
    }
}
