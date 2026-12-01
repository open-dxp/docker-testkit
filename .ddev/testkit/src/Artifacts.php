<?php

declare(strict_types=1);

namespace Testkit;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SimpleXMLElement;
use SplFileInfo;

final readonly class Artifacts
{
    public const string VARIABLE = 'TESTKIT_ARTIFACTS';

    public function __construct(
        private string $directory,
        private int $kept,
    ) {
    }

    public static function prepareRunDirectory(SlotApplication $application): string
    {
        @unlink($application->applicationDirectory() . '/var/report/pest.junit.xml');
        $directory = $application->applicationDirectory() . '/var/artifacts';
        ProcessRunner::mustRun('Emptying the artifacts of the last run', ['rm', '-rf', $directory], '/');
        mkdir($directory, 0755, true);

        return $directory;
    }

    /**
     * @param array<string, mixed> $facts
     */
    public function keep(string $key, SlotApplication $application, array $facts, int $exitCode, int $startedAt): string
    {
        $name = sprintf('%s-php%s-%s', date('Ymd-His', $startedAt), $facts['php'] ?? '', $facts['database'] ?? '');
        $run = $this->directory . '/' . $key . '/' . $name;
        mkdir($run, 0755, true);

        $junit = $application->applicationDirectory() . '/var/report/pest.junit.xml';

        if (is_file($junit)) {
            copy($junit, $run . '/pest.junit.xml');
        }

        ProcessRunner::mustRun(
            'Keeping the artifacts',
            ['rsync', '-a', $application->applicationDirectory() . '/var/artifacts/', $run . '/files/'],
            '/',
        );

        file_put_contents($run . '/run.json', json_encode([
            'startedAt' => date(DATE_ATOM, $startedAt),
            'finishedAt' => date(DATE_ATOM),
            'exitCode' => $exitCode,
            ...$facts,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");

        $this->removeOldRuns($key);

        return $key . '/' . $name;
    }

    public function listRuns(string $key): string
    {
        $lines = [];

        foreach (array_reverse($this->findRuns($key)) as $run) {
            $lines[] = sprintf('%s  %s', basename($run), $this->summarise($run));
        }

        return $lines === [] ? 'No artifacts are kept for this checkout.' : implode("\n", $lines);
    }

    public function showRun(string $key, string $name): string
    {
        $run = $this->directory . '/' . $key . '/' . basename($name);

        if (!is_file($run . '/run.json')) {
            throw new RuntimeException(sprintf('There is no run %s. testkit artifacts lists the runs.', $name));
        }

        $lines = [sprintf('%s  %s', basename($run), $this->summarise($run)), '', trim((string) file_get_contents($run . '/run.json'))];
        $failures = $this->listFailures($run);

        if ($failures !== []) {
            $lines = [...$lines, '', 'Failed:', ...array_map(static fn (string $test): string => '  ' . $test, $failures)];
        }

        $files = $this->listFiles($run);

        return implode("\n", [...$lines, '', 'Files:', ...array_map(static fn (string $file): string => '  ' . $file, $files)]);
    }

    /**
     * @return array{runs: int, bytes: int}
     */
    public function measure(): array
    {
        $bytes = array_sum(array_map(static fn (SplFileInfo $file): int => $file->getSize(), self::findFiles($this->directory)));

        return ['runs' => count(glob($this->directory . '/*/*/run.json') ?: []), 'bytes' => $bytes];
    }

    /**
     * @return list<string>
     */
    private function findRuns(string $key): array
    {
        $runs = array_map('dirname', glob($this->directory . '/' . $key . '/*/run.json') ?: []);
        sort($runs);

        return $runs;
    }

    private function removeOldRuns(string $key): void
    {
        $runs = $this->findRuns($key);

        foreach (array_slice($runs, 0, max(0, count($runs) - $this->kept)) as $run) {
            ProcessRunner::mustRun('Removing the artifacts of ' . basename($run), ['rm', '-rf', $run], '/');
        }
    }

    private function summarise(string $run): string
    {
        $suite = $this->readJunit($run);

        if ($suite === null) {
            return 'no test result';
        }

        $failed = (int) $suite['failures'] + (int) $suite['errors'];

        return sprintf('%s, %d tests, %d failed', $failed === 0 ? 'passed' : 'failed', (int) $suite['tests'], $failed);
    }

    /**
     * @return list<string>
     */
    private function listFailures(string $run): array
    {
        $suite = $this->readJunit($run);

        if ($suite === null) {
            return [];
        }

        $failures = [];

        foreach ($suite->xpath('//testcase[failure or error]') ?: [] as $case) {
            $failures[] = (string) $case['name'];
        }

        return $failures;
    }

    private function readJunit(string $run): ?SimpleXMLElement
    {
        $file = $run . '/pest.junit.xml';
        $xml = is_file($file) ? simplexml_load_file($file) : false;

        if ($xml === false) {
            return null;
        }

        return $xml->getName() === 'testsuites' ? ($xml->testsuite[0] ?? null) : $xml;
    }

    /**
     * @return list<string>
     */
    private function listFiles(string $run): array
    {
        $files = array_map(
            static fn (SplFileInfo $file): string => sprintf('%s  %d bytes', substr($file->getPathname(), strlen($run) + 1), $file->getSize()),
            self::findFiles($run),
        );
        sort($files);

        return $files;
    }

    /**
     * @return list<SplFileInfo>
     */
    private static function findFiles(string $directory): array
    {
        if (!is_dir($directory)) {
            return [];
        }

        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));

        return array_values(array_filter(iterator_to_array($files, false), static fn (SplFileInfo $file): bool => $file->isFile()));
    }
}
