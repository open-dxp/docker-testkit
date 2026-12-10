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
    public const string PREVIOUS_VARIABLE = 'TESTKIT_PREVIOUS_ARTIFACTS';

    public function __construct(
        private ArtifactStore $store,
        private int $keptPerCommand,
    ) {
    }

    public static function prepareRunDirectory(SlotApplication $application): string
    {
        @unlink($application->applicationDirectory() . '/var/report/pest.junit.xml');
        $directory = $application->applicationDirectory() . '/var/artifacts';
        ProcessRunner::mustRun('Emptying the artifacts of the last run', ['rm', '-rf', $directory], '/');
        mkdir($directory, recursive: true);

        return $directory;
    }

    public function providePreviousRuns(string $checkout): string
    {
        return $this->store->provideRuns($checkout);
    }

    /**
     * @param array<string, mixed> $facts what the run was, its php version, database, Pest arguments and commits
     *
     * @return string the name of the kept run
     */
    public function keep(string $checkout, SlotApplication $application, array $facts, int $exitCode, int $startedAt): string
    {
        $name = sprintf('%s-php%s-%s', date('Ymd-His', $startedAt), $facts['php'] ?? '', $facts['database'] ?? '');
        $run = $application->applicationDirectory() . '/var/kept-run';
        ProcessRunner::mustRun('Collecting the artifacts', ['rm', '-rf', $run], '/');
        mkdir($run . '/files', recursive: true);

        $junit = $application->applicationDirectory() . '/var/report/pest.junit.xml';

        if (is_file($junit)) {
            copy($junit, $run . '/pest.junit.xml');
        }

        ProcessRunner::mustRun('Collecting the files of the tests', ['rsync', '-a', $application->applicationDirectory() . '/var/artifacts/', $run . '/files/'], '/');
        file_put_contents($run . '/run.json', json_encode([
            'startedAt' => date(DATE_ATOM, $startedAt),
            'finishedAt' => date(DATE_ATOM),
            'exitCode' => $exitCode,
            'command' => self::nameCommand($facts),
            ...$facts,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");

        $this->store->keep($checkout, $name, $run);
        $this->removeOldRuns($checkout);

        return $name;
    }

    public function listRuns(string $checkout): string
    {
        $runs = $this->store->provideRuns($checkout);
        $lines = array_map(
            fn (string $run): string => sprintf('%s  %s', $run, $this->summarise($runs . '/' . $run)),
            array_reverse($this->store->listRuns($checkout)),
        );

        return $lines === [] ? 'No artifacts are kept for this checkout.' : implode("\n", $lines);
    }

    public function showRun(string $checkout, string $name): string
    {
        $run = $this->store->provideRuns($checkout) . '/' . basename($name);

        if (!is_file($run . '/run.json')) {
            throw new RuntimeException(sprintf('There is no run %s. testkit artifacts lists the runs.', $name));
        }

        $failures = $this->listFailures($run);

        return implode("\n", [
            sprintf('%s  %s', basename($run), $this->summarise($run)),
            '',
            trim((string) file_get_contents($run . '/run.json')),
            ...($failures === [] ? [] : ['', 'Failed:', ...array_map(static fn (string $test): string => '  ' . $test, $failures)]),
            '',
            'Files:',
            ...array_map(static fn (string $file): string => '  ' . $file, $this->listFiles($run)),
        ]);
    }

    /**
     * @return array{runs: int, bytes: int}
     */
    public function measure(): array
    {
        return $this->store->measure();
    }

    /**
     * Runs of the same command, the same Pest arguments on the same php version and database, replace each other. A
     * run of another command never pushes one out.
     */
    private function removeOldRuns(string $checkout): void
    {
        $runs = $this->store->provideRuns($checkout);
        $byCommand = [];

        foreach ($this->store->listRuns($checkout) as $run) {
            $facts = json_decode((string) file_get_contents($runs . '/' . $run . '/run.json'), true);
            $byCommand[(string) ($facts['command'] ?? $run)][] = $run;
        }

        foreach ($byCommand as $kept) {
            foreach (array_slice($kept, 0, max(0, count($kept) - $this->keptPerCommand)) as $run) {
                $this->store->remove($checkout, $run);
            }
        }
    }

    /**
     * @param array<string, mixed> $facts
     */
    private static function nameCommand(array $facts): string
    {
        $arguments = array_values(array_diff((array) ($facts['pestArguments'] ?? []), ['--colors=never']));

        return trim(sprintf('php%s %s %s', $facts['php'] ?? '', $facts['database'] ?? '', implode(' ', $arguments)));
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
        $cases = $this->readJunit($run)?->xpath('//testcase[failure or error]') ?: [];

        return array_values(array_map(static fn (SimpleXMLElement $case): string => (string) $case['name'], $cases));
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
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($run, FilesystemIterator::SKIP_DOTS));
        $described = array_map(
            static fn (SplFileInfo $file): string => sprintf('%s  %d bytes', substr($file->getPathname(), strlen($run) + 1), $file->getSize()),
            array_filter(iterator_to_array($files, false), static fn (SplFileInfo $file): bool => $file->isFile()),
        );
        sort($described);

        return $described;
    }
}
