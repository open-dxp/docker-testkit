<?php

declare(strict_types=1);

namespace Testkit;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final readonly class LocalArtifactStore implements ArtifactStore
{
    public function __construct(private string $directory)
    {
    }

    public function keep(string $checkout, string $run, string $directory): void
    {
        $target = $this->provideRuns($checkout) . '/' . $run;

        if (!is_dir($target)) {
            mkdir($target, recursive: true);
        }

        ProcessRunner::mustRun('Keeping the artifacts', ['rsync', '-a', $directory . '/', $target . '/'], '/');
    }

    public function listRuns(string $checkout): array
    {
        $runs = array_map(
            static fn (string $file): string => basename(dirname($file)),
            glob($this->provideRuns($checkout) . '/*/run.json') ?: [],
        );
        sort($runs);

        return $runs;
    }

    public function remove(string $checkout, string $run): void
    {
        ProcessRunner::mustRun('Removing the artifacts of ' . $run, ['rm', '-rf', $this->provideRuns($checkout) . '/' . basename($run)], '/');
    }

    public function provideRuns(string $checkout): string
    {
        return $this->directory . '/' . $checkout;
    }

    public function measure(): array
    {
        $bytes = 0;

        if (is_dir($this->directory)) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->directory, FilesystemIterator::SKIP_DOTS));
            $bytes = array_sum(array_map(static fn (SplFileInfo $file): int => $file->getSize(), iterator_to_array($files, false)));
        }

        return ['runs' => count(glob($this->directory . '/*/*/run.json') ?: []), 'bytes' => $bytes];
    }
}
