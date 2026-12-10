<?php

declare(strict_types=1);

namespace Testkit;

use RuntimeException;
use Throwable;

spl_autoload_register(static function (string $class): void {
    $file = __DIR__ . '/src/' . substr($class, strlen(__NAMESPACE__) + 1) . '.php';

    if (is_file($file)) {
        require $file;
    }
});

const APPLICATIONS_DIRECTORY = '/var/www/html/app';
const ARTIFACTS_DIRECTORY = '/var/www/html/data/artifacts';

function createArtifacts(Configuration $configuration): Artifacts
{
    $store = match ($configuration->artifactsStore) {
        'local' => new LocalArtifactStore(ARTIFACTS_DIRECTORY),
        default => throw new RuntimeException(sprintf('There is no artifact store called %s. testkit.yaml offers local.', $configuration->artifactsStore)),
    };

    return new Artifacts($store, $configuration->artifactsKept);
}

/**
 * A test installs the class definitions of its fixtures for good. The analysis runs in a slot of its own, so it sees
 * only what the installation built, as in CI.
 *
 * @param 'test'|'analyse' $use
 * @param callable(SlotApplication): int $command
 */
function runInSlot(Configuration $configuration, Slots $slots, string $key, string $use, Arguments $arguments, callable $command): int
{
    $phpVersion = $arguments->options['php'] ?? $configuration->defaultPhpVersion;
    $databaseServer = $arguments->options['db'] ?? $configuration->defaultDatabaseServer;
    $configuration->assertPhpVersion($phpVersion);
    $configuration->versionOfDatabaseServer($databaseServer);

    $target = Target::fromSource($key, APPLICATIONS_DIRECTORY . '/sources/' . $key, $arguments->options['tag'] ?? '');
    [$slot, $tookOverSlot] = $slots->claim(sprintf('%s|%s|php%s|%s', $key, $use, $phpVersion, $databaseServer));

    return $slots->runExclusively($slot, static function () use ($configuration, $target, $slot, $phpVersion, $databaseServer, $arguments, $tookOverSlot, $command): int {
        $application = new SlotApplication($configuration, $target, $slot, $phpVersion, $databaseServer);
        $application->buildOrUpdate($arguments->has('fresh'), $tookOverSlot);

        return $command($application);
    });
}

function runTests(Configuration $configuration, Slots $slots, string $key, Arguments $arguments): int
{
    $pestArguments = $arguments->passedOn;
    $artifacts = createArtifacts($configuration);
    $keepsArtifacts = $arguments->has('artifacts');

    return runInSlot($configuration, $slots, $key, 'test', $arguments, static function (SlotApplication $application) use ($configuration, $key, $arguments, $pestArguments, $artifacts, $keepsArtifacts): int {
        $report = $application->applicationDirectory() . '/var/report';

        if (!is_dir($report)) {
            mkdir($report, recursive: true);
        }

        $application->restoreInstallation();
        $environment = $application->testEnvironment();

        $environment[Artifacts::PREVIOUS_VARIABLE] = $artifacts->providePreviousRuns($key);

        if ($keepsArtifacts) {
            $environment[Artifacts::VARIABLE] = Artifacts::prepareRunDirectory($application);
        }

        $startedAt = time();
        $exitCode = ProcessRunner::run(
            $application->phpCommand('vendor/bin/pest', '--log-junit', 'var/report/pest.junit.xml', ...$pestArguments),
            $application->applicationDirectory(),
            $environment,
        );

        if ($keepsArtifacts) {
            $kept = $artifacts->keep($key, $application, [
                'php' => $arguments->options['php'] ?? $configuration->defaultPhpVersion,
                'database' => $arguments->options['db'] ?? $configuration->defaultDatabaseServer,
                'pestArguments' => $pestArguments,
                'commits' => [
                    'checkout' => $arguments->options['commit'] ?? 'unknown',
                    ...readLinkedCommits($configuration, $application),
                ],
            ], $exitCode, $startedAt);
            echo "\nArtifacts kept as run {$kept}\n";
        }

        return $exitCode;
    });
}

/**
 * @return array<string, string>
 */
function readLinkedCommits(Configuration $configuration, SlotApplication $application): array
{
    $commits = [];

    foreach (array_keys($configuration->composerSymlinks) as $package) {
        if (!is_link($application->applicationDirectory() . '/vendor/' . $package)) {
            continue;
        }

        $git = 'git -c safe.directory=* -C ' . escapeshellarg('/mnt/composer-symlinks/' . $package);
        $commit = trim((string) shell_exec($git . ' rev-parse HEAD 2>/dev/null'));
        $changed = trim((string) shell_exec($git . ' status --porcelain 2>/dev/null')) !== '';
        $commits[$package] = $commit === '' ? 'unknown' : $commit . ($changed ? '+changes' : '');
    }

    return $commits;
}

function showArtifacts(Configuration $configuration, string $key, ?string $run): int
{
    $artifacts = createArtifacts($configuration);
    echo $run === null ? $artifacts->listRuns($key) : $artifacts->showRun($key, $run), "\n";

    return 0;
}

/**
 * Resets the slot to the installation, loads the test stories and serves the slot.
 */
function serveApplication(SlotApplication $application): string
{
    $application->restoreInstallation();
    $application->loadStories();

    return $application->serve();
}

function serveSlot(Configuration $configuration, Slots $slots, string $key, Arguments $arguments): int
{

    return runInSlot($configuration, $slots, $key, 'test', $arguments, static function (SlotApplication $application): int {
        echo serveApplication($application), "\n";

        return 0;
    });
}

/**
 * Processes the kernel OOM-killed in this container.
 */
function countKilledForMemory(): int
{
    preg_match('/^oom_kill (\d+)$/m', (string) @file_get_contents('/sys/fs/cgroup/memory.events'), $match);

    return (int) ($match[1] ?? 0);
}

/**
 * Runs a frontend's Playwright suite against its backend slot. The suite starts the frontend via webServer.
 */
function runEndToEnd(Configuration $configuration, Slots $slots, string $key, Arguments $arguments): int
{
    $frontend = APPLICATIONS_DIRECTORY . '/sources/' . ($arguments->options['frontend'] ?? throw new RuntimeException('Name the frontend.'));
    $playwrightArguments = $arguments->passedOn;

    return runInSlot($configuration, $slots, $key, 'test', $arguments, static function (SlotApplication $application) use ($configuration, $frontend, $playwrightArguments): int {
        serveApplication($application);
        $killedBefore = countKilledForMemory();
        $directory = $application->prepareFrontend($frontend);

        $exitCode = ProcessRunner::run(
            // Node sizes builds and workers by the host's CPUs. Pinning to the container's CPUs cuts build memory and
            // leaves CPU to other slots.
            ['taskset', '-c', '0-' . max(0, (int) ceil($configuration->cpus) - 1), 'npx', 'playwright', 'test', '--reporter=line', ...$playwrightArguments],
            $directory,
            $application->frontendEnvironment(),
        );

        // Results go back to the synced source. The shell script copies them into the frontend checkout.
        foreach (['test-results', 'playwright-report'] as $results) {
            if (is_dir($directory . '/' . $results)) {
                ProcessRunner::run(['rsync', '-a', '--delete', $directory . '/' . $results . '/', $frontend . '/' . $results . '/'], '/');
            }
        }

        if (countKilledForMemory() > $killedBefore) {
            fprintf(STDERR, "Out of memory: the kernel killed a process, e.g. the frontend build. Raise memory in .ddev/testkit.yaml (currently %s) and run ddev restart.\n", $configuration->memory);
        }

        return $exitCode;
    });
}

/**
 * Records <directory>/scenes.js of a checkout in Chromium, against its served slot with workers running. The shell
 * copies the recording into the checkout.
 */
function recordScenes(Configuration $configuration, Slots $slots, string $key, Arguments $arguments): int
{
    $directory = trim($arguments->positional[1] ?? throw new RuntimeException('Name the directory of the scenes.'), '/');
    $scenes = APPLICATIONS_DIRECTORY . '/sources/' . $key . '/' . $directory . '/scenes.js';
    $output = APPLICATIONS_DIRECTORY . '/.recordings/' . $key . '/' . $directory;

    if (!is_file($scenes)) {
        throw new RuntimeException(sprintf('%s/scenes.js does not exist.', $directory));
    }

    $rehearse = $arguments->has('rehearse');

    return runInSlot($configuration, $slots, $key, 'test', $arguments, static function (SlotApplication $application) use ($scenes, $output, $rehearse): int {
        $url = serveApplication($application);
        $stopWorkers = $application->startWorkers();

        try {
            return ProcessRunner::run(
                ['node', __DIR__ . '/record/record.js', $scenes, $output],
                '/',
                [...$application->servedEnvironment(), 'RECORD_URL' => $url, 'RECORD_REHEARSE' => $rehearse ? '1' : '0'],
            );
        } finally {
            $stopWorkers();
        }
    });
}

function runAnalysis(Configuration $configuration, Slots $slots, string $key, Arguments $arguments): int
{
    $check = $arguments->positional[1] ?? null;
    $writeBaseline = $arguments->has('baseline');

    return runInSlot($configuration, $slots, $key, 'analyse', $arguments, static function (SlotApplication $application) use ($check, $writeBaseline): int {
        $startedAt = time();

        $exitCode = ProcessRunner::run(
            $application->phpCommand(
                'vendor/bin/opendxp-test',
                'analyse',
                $application->packageDirectory(),
                ...($check !== null ? [$check] : []),
                ...($writeBaseline ? ['--baseline'] : []),
            ),
            $application->applicationDirectory(),
            $application->runEnvironment(),
        );

        if ($writeBaseline && $exitCode === 0) {
            $application->copyBaselinesToSource($startedAt);
        }

        return $exitCode;
    });
}

/**
 * Makes this process the leader of its own process group, so an abort reaches everything it started.
 */
function registerRun(Arguments $arguments): void
{
    $runId = $arguments->options['run'] ?? null;

    if ($runId === null) {
        return;
    }

    posix_setsid();
    $runFile = runFile($runId);
    file_put_contents($runFile, (string) getmypid());
    register_shutdown_function(static fn () => @unlink($runFile));
}

function abortRun(string $runId): int
{
    $processGroup = (int) @file_get_contents(runFile($runId));

    if ($processGroup < 1) {
        return 0;
    }

    posix_kill(-$processGroup, SIGTERM);

    for ($waited = 0; $waited < 50 && posix_kill(-$processGroup, 0); ++$waited) {
        usleep(100_000);
    }

    if (posix_kill(-$processGroup, 0)) {
        posix_kill(-$processGroup, SIGKILL);
    }

    @unlink(runFile($runId));

    return 0;
}

function runFile(string $runId): string
{
    return APPLICATIONS_DIRECTORY . '/.locks/run-' . basename($runId);
}

function printStatus(Configuration $configuration, Slots $slots): int
{
    printf("php        %s (default %s)\n", implode(', ', $configuration->phpVersions), $configuration->defaultPhpVersion);
    printf("databases  %s (default %s)\n", implode(', ', array_keys($configuration->databaseServers)), $configuration->defaultDatabaseServer);
    printf("services   %s\n", $configuration->services === [] ? 'none' : implode(', ', $configuration->services));
    printf("memory     %s\n", $configuration->memory);
    printf("cpus       %s\n", $configuration->cpus);

    $kept = createArtifacts($configuration)->measure();
    printf("artifacts  %d runs, %.1f MB, the last %d of each command\n\n", $kept['runs'], $kept['bytes'] / 1048576, $configuration->artifactsKept);

    $occupiedSlots = $slots->occupiedSlots();

    for ($number = 1; $number <= $configuration->slots; ++$number) {
        $key = $occupiedSlots[$number] ?? null;
        $runningMark = $key !== null && $slots->isRunning($number) ? '  running' : '';
        printf("  slot %d  %s%s\n", $number, $key ?? 'free', $runningMark);
    }

    return 0;
}

function releaseSlots(Slots $slots, Arguments $arguments): int
{
    $key = $arguments->positional[0] ?? null;
    $releaseAll = $arguments->has('all');

    if ($key === null && !$releaseAll) {
        throw new RuntimeException('Name a path or pass --all.');
    }

    $releasedSlots = array_filter(
        $slots->occupiedSlots(),
        static fn (string $slotKey): bool => $releaseAll || str_starts_with($slotKey, $key . '|'),
    );
    $busyNumbers = array_values(array_filter(array_keys($releasedSlots), static fn (int $number): bool => $slots->isRunning($number)));

    if ($busyNumbers !== [] && $arguments->has('fail-if-busy')) {
        foreach ($busyNumbers as $number) {
            fprintf(STDERR, "slot %d is running %s\n", $number, $releasedSlots[$number]);
        }

        fwrite(STDERR, "Nothing was released.\n");

        return 1;
    }

    foreach ($releasedSlots as $number => $slotKey) {
        if (in_array($number, $busyNumbers, true)) {
            printf("slot %d is running and stays\n", $number);

            continue;
        }

        $slot = $slots->slotNumbered($number);
        $databaseServer = substr($slotKey, strrpos($slotKey, '|') + 1);

        ProcessRunner::mustRun(sprintf('Emptying slot %d (%s)', $number, $slotKey), ['rm', '-rf', $slot->path], '/');
        ProcessRunner::run(SlotApplication::mysqlCommand($databaseServer, 'DROP DATABASE IF EXISTS ' . $slot->databaseName), '/');
        $slots->release($number);
    }

    removeUnusedSources($slots);

    return 0;
}

function removeUnusedSources(Slots $slots): void
{
    $usedKeys = array_map(static fn (string $slotKey): string => explode('|', $slotKey)[0], $slots->occupiedSlots());

    foreach (glob(APPLICATIONS_DIRECTORY . '/sources/*', GLOB_ONLYDIR) ?: [] as $sourceDirectory) {
        if (!in_array(basename($sourceDirectory), $usedKeys, true)) {
            ProcessRunner::mustRun('Removing the copy of ' . basename($sourceDirectory), ['rm', '-rf', $sourceDirectory], '/');
        }
    }
}

try {
    $configuration = Configuration::load(dirname(__DIR__));
    $slots = new Slots(APPLICATIONS_DIRECTORY, $configuration->slots);
    $arguments = Arguments::parse(array_slice($argv, 2), in_array($argv[1] ?? null, ['test', 'e2e'], true));
    $key = $arguments->positional[0] ?? null;

    if (in_array($argv[1] ?? null, ['test', 'analyse', 'serve', 'e2e', 'record'], true)) {
        registerRun($arguments);
    }

    exit(match ($argv[1] ?? null) {
        'test' => runTests($configuration, $slots, $key ?? throw new RuntimeException('Name a target.'), $arguments),
        'analyse' => runAnalysis($configuration, $slots, $key ?? throw new RuntimeException('Name a target.'), $arguments),
        'serve' => serveSlot($configuration, $slots, $key ?? throw new RuntimeException('Name a target.'), $arguments),
        'e2e' => runEndToEnd($configuration, $slots, $key ?? throw new RuntimeException('Name a target.'), $arguments),
        'record' => recordScenes($configuration, $slots, $key ?? throw new RuntimeException('Name a target.'), $arguments),
        'status' => printStatus($configuration, $slots),
        'release' => releaseSlots($slots, $arguments),
        'abort' => abortRun($key ?? throw new RuntimeException('Name a run.')),
        'artifacts' => showArtifacts($configuration, $key ?? throw new RuntimeException('Name a target.'), $arguments->positional[1] ?? null),
        default => throw new RuntimeException('Commands: test, analyse, serve, e2e, record, status, release, artifacts.'),
    });
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n");

    exit(1);
}
