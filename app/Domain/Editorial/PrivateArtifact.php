<?php

namespace App\Domain\Editorial;

class PrivateArtifact
{
    public function prepare(?string $output, string $extension = 'json'): ?string
    {
        if ($output === null) {
            return null;
        }if (! str_starts_with($output, '/') || ! str_ends_with($output, '.'.$extension)) {
            throw new \InvalidArgumentException('Explicit private artifact path required');
        }$parent = realpath(dirname($output));
        if (! $parent || ! is_dir($parent)) {
            throw new \InvalidArgumentException('Private output directory must exist');
        }
        foreach ([public_path(), dirname(base_path()).'/public'] as $public) {
            $public = realpath($public);
            if ($public && ($parent === $public || str_starts_with($parent, $public.'/'))) {
                throw new \InvalidArgumentException('Public output is prohibited');
            }
        }
        $path = $parent.'/'.basename($output);
        if (file_exists($path) || is_link($path)) {
            throw new \InvalidArgumentException('Output exists');
        }

        return $path;
    }

    public function write(string $path, string $raw): void
    {
        $handle = @fopen($path, 'x');
        if (! $handle) {
            throw new \InvalidArgumentException('Output exists or cannot be created');
        }chmod($path, 0600);
        try {
            $offset = 0;
            while ($offset < strlen($raw)) {
                $written = fwrite($handle, substr($raw, $offset));
                if ($written === false || $written === 0) {
                    throw new \RuntimeException('Private artifact write failed');
                }$offset += $written;
            }fflush($handle);
        } finally {
            fclose($handle);
        }
    }

    public function json(string $path, mixed $value): void
    {
        $this->write($path, json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
