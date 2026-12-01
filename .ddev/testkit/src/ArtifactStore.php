<?php

declare(strict_types=1);

namespace Testkit;

interface ArtifactStore
{
    /**
     * Takes over the complete directory of a run.
     */
    public function keep(string $checkout, string $run, string $directory): void;

    /**
     * @return list<string> the runs of the checkout, oldest first
     */
    public function listRuns(string $checkout): array;

    public function remove(string $checkout, string $run): void;

    /**
     * A local directory that holds the runs of the checkout, one directory per run.
     */
    public function provideRuns(string $checkout): string;

    /**
     * @return array{runs: int, bytes: int} what all checkouts keep together
     */
    public function measure(): array;
}
