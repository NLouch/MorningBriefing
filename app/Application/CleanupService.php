<?php

declare(strict_types=1);

namespace MorningBrief\Application;

use MorningBrief\Infrastructure\FileStore;

final class CleanupService
{
    public function __construct(private readonly FileStore $store)
    {
    }

    /** @return array{removed:int,bytes:int} */
    public function run(): array
    {
        $removed = 0;
        $bytes = 0;
        $work = $this->store->root() . '/work';
        $cutoff = time() - (14 * 86400);
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($work, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getMTime() < $cutoff && !str_starts_with($file->getFilename(), '.')) {
                $bytes += $file->getSize();
                unlink($file->getPathname());
                $removed++;
            }
        }
        return ['removed' => $removed, 'bytes' => $bytes];
    }
}
