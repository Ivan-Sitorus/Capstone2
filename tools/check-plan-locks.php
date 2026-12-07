#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * MinePOS plan lock validator.
 *
 * Parses the master task table (plan section 15.4) and the exclusive-glob lock
 * matrix (plan section 15.6) and verifies that:
 *
 *  - every task declares only paths/globs owned by its lane, or is read-only;
 *  - no task path/glob intersects another lane's exclusive glob;
 *  - no two lanes claim the same path/glob (except documented carve-outs).
 *
 * Carve-outs:
 *  - tools/check-migrations.sh belongs to L-SCHEMA, not L-QA's tools/**.
 *  - docker/host/** (including docker/host/Caddyfile) is host-maintained and is
 *    not owned by any application lane.
 *
 * This is a static plan/ownership check. It does not run application tests,
 * builds, deployments, or production tasks, and it does not approve a gate.
 *
 * Usage:
 *   php tools/check-plan-locks.php [--plan=docs/plan/minepos-sqlite-modernization.md]
 *
 * Exit codes:
 *   0  plan passes all lock checks
 *   1  lock conflict or ownership violation found
 *   2  usage error or unparsable plan
 */

final class PlanLockValidator
{
    private const EXIT_OK = 0;
    private const EXIT_CONFLICT = 1;
    private const EXIT_USAGE = 2;

    private const MIGRATION_CARVE_OUT = 'tools/check-migrations.sh';
    private const HOST_CARVE_OUT_FILE = 'docker/host/Caddyfile';
    private const HOST_CARVE_OUT_PREFIX = 'docker/host/';

    /** @var list<array{id:string,lane:string,raw_lane:string,files_cell:string,paths:list<array{path:string,read_only:bool}>}> */
    private array $tasks = [];

    /** @var array<string,list<string>> */
    private array $laneGlobs = [];

    /** @var array<string,list<string>> */
    private array $laneExceptions = [];

    /** @var list<string> */
    private array $errors = [];

    /** @var list<string> */
    private array $warnings = [];

    /** @var array<string,list<string>> */
    private array $taskFailures = [];

    /** Declared unique task count from the plan prose, if present. */
    private ?int $declaredTaskCount = null;

    public function __construct(private readonly string $planPath)
    {
    }

    public function run(): int
    {
        $this->line('MinePOS plan lock validator');
        $this->line('Plan: ' . $this->planPath);
        $this->line('Scope: static plan/ownership validation only; no application code, tests, build, deployment, or production task is executed.');
        $this->line('');

        $source = @file_get_contents($this->planPath);
        if ($source === false) {
            $this->errors[] = 'cannot read plan file: ' . $this->planPath;
            $this->printReport();

            return self::EXIT_USAGE;
        }

        $this->parseDeclaredTaskCount($source);

        if (!$this->parseTaskTable($source)) {
            $this->printReport();

            return self::EXIT_USAGE;
        }

        if (!$this->parseLockMatrix($source)) {
            $this->printReport();

            return self::EXIT_USAGE;
        }

        $this->validateStructure();
        $this->validateTaskOwnership();
        $this->validateCrossLaneIntersections();
        $this->validateLaneOverlaps();

        $this->printReport();

        return $this->errors === [] ? self::EXIT_OK : self::EXIT_CONFLICT;
    }

    // ---------------------------------------------------------------------
    // Parsing
    // ---------------------------------------------------------------------

    /**
     * Read the task count the plan declares about itself (section 15.4 prose,
     * e.g. "Tabel ini memuat **<count> task unik**"). Leaves the count unset
     * when absent so alternate/fixture plans without it still validate.
     */
    private function parseDeclaredTaskCount(string $source): void
    {
        if (preg_match('/\*\*(\d+)\s+task unik\*\*/iu', $source, $matches)) {
            $this->declaredTaskCount = (int) $matches[1];

            return;
        }

        if (preg_match('/\bTabel ini memuat\s+(\d+)\s+task unik/iu', $source, $matches)) {
            $this->declaredTaskCount = (int) $matches[1];
        }
    }

    private function parseTaskTable(string $source): bool
    {
        $heading = '### 15.4 Master task table';
        $start = strpos($source, $heading);
        if ($start === false) {
            $this->errors[] = 'cannot find "' . $heading . '" in plan';

            return false;
        }

        $section = substr($source, $start + strlen($heading));
        $end = strpos($section, "\n### 15.5 ");
        if ($end !== false) {
            $section = substr($section, 0, $end);
        }

        $lines = preg_split('/\R/u', $section) ?: [];
        $headerSeen = false;
        $lineNumber = substr_count(substr($source, 0, $start), "\n");

        foreach ($lines as $line) {
            $lineNumber++;
            $cells = $this->splitTableRow($line);
            if ($cells === null) {
                continue;
            }

            if ($cells === []) {
                continue;
            }

            if (!$headerSeen) {
                if (isset($cells[0]) && strcasecmp($cells[0], 'Fase') === 0) {
                    $headerSeen = true;
                }
                continue;
            }

            if ($this->isSeparatorRow($cells)) {
                continue;
            }

            if (count($cells) !== 9) {
                $this->warnings[] = sprintf(
                    'master table line %d: expected 9 columns, found %d; row skipped',
                    $lineNumber,
                    count($cells)
                );
                continue;
            }

            $id = $cells[1];
            if (!preg_match('/^P\d+-\d+$/', $id)) {
                $this->errors[] = sprintf('master table line %d: invalid task ID `%s`', $lineNumber, $id);
                continue;
            }

            if (!preg_match('/\b(L-[A-Z]+(?:-[A-Z]+)*)\b/', $cells[2], $laneMatch)) {
                $this->errors[] = sprintf('task %s: cannot extract lane from `%s`', $id, $cells[2]);
                continue;
            }

            $lane = $laneMatch[1];
            $filesCell = $cells[4];
            $parsedFiles = $this->parseFilesCell($filesCell);

            $this->tasks[] = [
                'id' => $id,
                'lane' => $lane,
                'raw_lane' => $cells[2],
                'files_cell' => $filesCell,
                'paths' => $parsedFiles['paths'],
            ];
        }

        if ($this->tasks === []) {
            $this->errors[] = 'master task table parsed zero tasks';

            return false;
        }

        $ids = array_column($this->tasks, 'id');
        if (count($ids) !== count(array_unique($ids))) {
            $this->errors[] = 'master task table contains duplicate task IDs';
        }

        return true;
    }

    private function parseLockMatrix(string $source): bool
    {
        $heading = '### 15.6 File ownership dan lock matrix';
        $start = strpos($source, $heading);
        if ($start === false) {
            $this->errors[] = 'cannot find "' . $heading . '" in plan';

            return false;
        }

        $section = substr($source, $start + strlen($heading));
        $end = strpos($section, "\n### 15.7 ");
        if ($end !== false) {
            $section = substr($section, 0, $end);
        }

        $aStart = strpos($section, '#### A. Exclusive globs');
        if ($aStart === false) {
            $this->errors[] = 'cannot find "#### A. Exclusive globs" under section 15.6';

            return false;
        }

        $aSection = substr($section, $aStart);
        $bStart = strpos($aSection, '#### B.');
        if ($bStart !== false) {
            $aSection = substr($aSection, 0, $bStart);
        }

        $lines = preg_split('/\R/u', $aSection) ?: [];
        $headerSeen = false;
        $lineNumber = substr_count(substr($source, 0, $start), "\n");

        foreach ($lines as $line) {
            $lineNumber++;
            $cells = $this->splitTableRow($line);
            if ($cells === null || $cells === []) {
                continue;
            }

            if (!$headerSeen) {
                if (isset($cells[0]) && strcasecmp(trim($cells[0], " `\t"), 'Lane') === 0) {
                    $headerSeen = true;
                }
                continue;
            }

            if ($this->isSeparatorRow($cells)) {
                continue;
            }

            if (count($cells) !== 3) {
                $this->warnings[] = sprintf(
                    'lock matrix line %d: expected 3 columns, found %d; row skipped',
                    $lineNumber,
                    count($cells)
                );
                continue;
            }

            if (!preg_match('/`?(L-[A-Z]+(?:-[A-Z]+)*)`?/', $cells[0], $laneMatch)) {
                $this->warnings[] = sprintf(
                    'lock matrix line %d: cannot extract lane from `%s`; row skipped',
                    $lineNumber,
                    $cells[0]
                );
                continue;
            }

            $lane = $laneMatch[1];
            $globsCell = $cells[1];

            preg_match_all('/`([^`]+)`/u', $globsCell, $tokenMatches);
            $tokens = array_values(array_filter(
                array_map(static fn (string $token): string => trim($token), $tokenMatches[1] ?? []),
                static fn (string $token): bool => $token !== ''
            ));

            preg_match_all('/kecuali\s+`([^`]+)`/u', $globsCell, $exceptionMatches);
            $exceptions = array_values(array_filter(
                array_map(static fn (string $token): string => trim($token), $exceptionMatches[1] ?? []),
                static fn (string $token): bool => $token !== ''
            ));

            if ($exceptions !== []) {
                $tokens = array_values(array_filter(
                    $tokens,
                    static fn (string $token): bool => !in_array($token, $exceptions, true)
                ));
            }

            $existing = $this->laneGlobs[$lane] ?? [];
            $this->laneGlobs[$lane] = array_values(array_unique(array_merge($existing, $tokens)));
            $this->laneExceptions[$lane] = array_values(array_unique(array_merge(
                $this->laneExceptions[$lane] ?? [],
                $exceptions
            )));
        }

        $requiredLanes = [
            'L-INTEGRATION',
            'L-QA',
            'L-DB',
            'L-SCHEMA',
            'L-PROFILE',
            'L-FILAMENT',
            'L-STORAGE',
            'L-MINING',
            'L-VPS',
            'L-VERCEL',
            'L-ANDROID',
            'L-FE-TOOL',
            'L-FE-SHARED',
            'L-CASHIER',
            'L-CUSTOMER',
            'L-CSS',
            'L-AUTH',
            'L-DOCS',
        ];

        foreach ($requiredLanes as $lane) {
            if (!isset($this->laneGlobs[$lane])) {
                $this->errors[] = 'lock matrix: lane ' . $lane . ' is missing from section 15.6 A';
            } elseif ($this->laneGlobs[$lane] === []) {
                $this->errors[] = 'lock matrix: lane ' . $lane . ' has no exclusive globs';
            }
        }

        if (count($this->laneGlobs) !== 18) {
            $this->warnings[] = sprintf(
                'lock matrix: expected 18 lanes, parsed %d; plan section 15.2 documents 18 lanes',
                count($this->laneGlobs)
            );
        }

        if (!in_array(self::MIGRATION_CARVE_OUT, $this->laneGlobs['L-SCHEMA'] ?? [], true)) {
            $this->errors[] = 'lock matrix: L-SCHEMA must own carve-out `' . self::MIGRATION_CARVE_OUT . '`';
        }

        if (in_array(self::MIGRATION_CARVE_OUT, $this->laneGlobs['L-QA'] ?? [], true)) {
            $this->errors[] = 'lock matrix: L-QA tools/** must exclude carve-out `' . self::MIGRATION_CARVE_OUT . '`';
        }

        foreach ($this->laneGlobs as $lane => $globs) {
            foreach ($globs as $glob) {
                if ($glob === self::HOST_CARVE_OUT_FILE || str_starts_with($glob, self::HOST_CARVE_OUT_PREFIX)) {
                    $this->warnings[] = sprintf(
                        'lock matrix: %s lists host-maintained path `%s`; docker/host/** is outside app-lane ownership',
                        $lane,
                        $glob
                    );
                }
            }
        }

        return true;
    }

    /**
     * @return array{paths:list<array{path:string,read_only:bool}>,read_only:bool}
     */
    private function parseFilesCell(string $cell): array
    {
        $paths = [];

        if (preg_match_all('/`([^`]+)`/u', $cell, $matches, PREG_OFFSET_CAPTURE) && ($matches[1] ?? []) !== []) {
            $captures = $matches[1];
            $count = count($captures);

            foreach ($captures as $index => $capture) {
                $token = trim($capture[0]);
                if ($token === '') {
                    continue;
                }

                $tokenEnd = $capture[1] + strlen($capture[0]);
                $nextStart = $index + 1 < $count ? $captures[$index + 1][1] : strlen($cell);
                $tail = substr($cell, $tokenEnd, max(0, $nextStart - $tokenEnd));
                $readOnly = stripos($tail, 'read-only') !== false;

                $paths[] = [
                    'path' => $token,
                    'read_only' => $readOnly,
                ];
            }
        }

        $trimmed = trim($cell);
        $noScope = $paths === [] && ($trimmed === '' || str_starts_with($trimmed, '—') || str_starts_with($trimmed, '-'));

        return [
            'paths' => $paths,
            'read_only' => $noScope,
        ];
    }

    /**
     * Split a markdown table row on unescaped pipes.
     *
     * @return list<string>|null
     */
    private function splitTableRow(string $line): ?array
    {
        $line = trim($line);
        if ($line === '' || !str_starts_with($line, '|')) {
            return null;
        }

        $parts = preg_split('/(?<!\\\\)\|/u', $line);
        if ($parts === false || count($parts) < 3) {
            return null;
        }

        array_shift($parts);
        array_pop($parts);

        return array_map(static fn (string $part): string => trim($part), $parts);
    }

    /**
     * @param list<string> $cells
     */
    private function isSeparatorRow(array $cells): bool
    {
        if ($cells === []) {
            return false;
        }

        foreach ($cells as $cell) {
            if (!preg_match('/^:?-{3,}:?$/', trim($cell))) {
                return false;
            }
        }

        return true;
    }

    // ---------------------------------------------------------------------
    // Validation
    // ---------------------------------------------------------------------

    private function validateStructure(): void
    {
        $uniqueTaskCount = count(array_unique(array_column($this->tasks, 'id')));

        if ($this->declaredTaskCount !== null && $uniqueTaskCount !== $this->declaredTaskCount) {
            $this->warnings[] = sprintf(
                'master task table: parsed %d unique task(s); the plan declares %d unique task(s)',
                $uniqueTaskCount,
                $this->declaredTaskCount
            );
        }

        foreach ($this->tasks as $task) {
            if (!isset($this->laneGlobs[$task['lane']])) {
                $this->failTask(
                    $task['id'],
                    sprintf('task %s: lane %s is not present in the section 15.6 lock matrix', $task['id'], $task['lane'])
                );
            }
        }
    }

    private function validateTaskOwnership(): void
    {
        foreach ($this->tasks as $task) {
            if ($task['paths'] === []) {
                continue;
            }

            foreach ($task['paths'] as $entry) {
                if ($entry['read_only']) {
                    continue;
                }

                if ($this->laneOwnsPath($task['lane'], $entry['path'])) {
                    continue;
                }

                $this->failTask(
                    $task['id'],
                    sprintf(
                        'task %s (%s): `%s` is not covered by any %s exclusive glob and is not marked read-only',
                        $task['id'],
                        $task['lane'],
                        $entry['path'],
                        $task['lane']
                    )
                );
            }
        }
    }

    private function validateCrossLaneIntersections(): void
    {
        foreach ($this->tasks as $task) {
            foreach ($task['paths'] as $entry) {
                if ($this->isHostMaintained($entry['path'])) {
                    continue;
                }

                foreach ($this->laneGlobs as $otherLane => $globs) {
                    if ($otherLane === $task['lane']) {
                        continue;
                    }

                    if ($this->isCarveOutExempt($entry['path'], $otherLane)) {
                        continue;
                    }

                    $hits = [];
                    foreach ($globs as $glob) {
                        if ($this->globsIntersect($entry['path'], $glob)) {
                            $hits[] = $glob;
                        }
                    }

                    if ($hits === []) {
                        continue;
                    }

                    $this->failTask(
                        $task['id'],
                        sprintf(
                            'task %s (%s): `%s` intersects %s exclusive glob(s): %s',
                            $task['id'],
                            $task['lane'],
                            $entry['path'],
                            $otherLane,
                            '`' . implode('`, `', array_values(array_unique($hits))) . '`'
                        )
                    );
                }
            }
        }
    }

    private function validateLaneOverlaps(): void
    {
        $lanes = array_keys($this->laneGlobs);
        sort($lanes);
        $count = count($lanes);

        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                $laneA = $lanes[$i];
                $laneB = $lanes[$j];

                foreach ($this->laneGlobs[$laneA] as $globA) {
                    foreach ($this->laneGlobs[$laneB] as $globB) {
                        if ($this->isAllowedCarveOutOverlap($laneA, $globA, $laneB, $globB)) {
                            continue;
                        }

                        if ($this->globsIntersect($globA, $globB)) {
                            $this->errors[] = sprintf(
                                'lock matrix overlap: %s `%s` intersects %s `%s`; exclusive globs must not overlap',
                                $laneA,
                                $globA,
                                $laneB,
                                $globB
                            );
                        }
                    }
                }
            }
        }
    }

    // ---------------------------------------------------------------------
    // Ownership and carve-outs
    // ---------------------------------------------------------------------

    private function laneOwnsPath(string $lane, string $path): bool
    {
        if ($this->isHostMaintained($path)) {
            return true;
        }

        if ($path === self::MIGRATION_CARVE_OUT) {
            return $lane === 'L-SCHEMA';
        }

        $unitSource = $this->unitTestSource($path);
        if ($unitSource !== null && $this->laneOwnsPattern($lane, $unitSource)) {
            return true;
        }

        return $this->laneOwnsPattern($lane, $path);
    }

    private function laneOwnsPattern(string $lane, string $pattern): bool
    {
        foreach ($this->laneGlobs[$lane] ?? [] as $glob) {
            if ($this->globContains($glob, $pattern)) {
                return true;
            }
        }

        return false;
    }

    private function isHostMaintained(string $path): bool
    {
        $normalized = $this->normalizePath($path);

        return $normalized === self::HOST_CARVE_OUT_FILE
            || str_starts_with($normalized, self::HOST_CARVE_OUT_PREFIX);
    }

    private function isCarveOutExempt(string $path, string $otherLane): bool
    {
        if ($path === self::MIGRATION_CARVE_OUT && $otherLane === 'L-QA') {
            return true;
        }

        return $this->isHostMaintained($path);
    }

    private function isAllowedCarveOutOverlap(string $laneA, string $globA, string $laneB, string $globB): bool
    {
        if ($laneA === 'L-SCHEMA' && $globA === self::MIGRATION_CARVE_OUT && $laneB === 'L-QA' && $globB === 'tools/**') {
            return true;
        }

        return $laneB === 'L-SCHEMA'
            && $globB === self::MIGRATION_CARVE_OUT
            && $laneA === 'L-QA'
            && $globA === 'tools/**';
    }

    /**
     * Map tests/Unit/<path>/<Name>Test.php to the app source it exercises.
     *
     * Section 15.6: tests/Unit/** follows the lane that owns the tested code.
     */
    private function unitTestSource(string $path): ?string
    {
        $normalized = $this->normalizePath($path);
        if (!str_starts_with($normalized, 'tests/Unit/')) {
            return null;
        }

        if (!preg_match('#^tests/Unit/(.+)/([^/]+)Test\.php$#', $normalized, $matches)) {
            return null;
        }

        return 'app/' . $matches[1] . '/' . $matches[2] . '.php';
    }

    private function failTask(string $taskId, string $message): void
    {
        $this->errors[] = $message;
        $this->taskFailures[$taskId][] = $message;
    }

    // ---------------------------------------------------------------------
    // Glob containment
    // ---------------------------------------------------------------------

    /**
     * Does every path matched by $taskPattern also match $laneGlob?
     */
    private function globContains(string $laneGlob, string $taskPattern): bool
    {
        $laneGlob = $this->normalizePath($laneGlob);
        $taskPattern = $this->normalizePath($taskPattern);

        if (!$this->hasWildcard($taskPattern)) {
            return $this->globMatch($laneGlob, $taskPattern);
        }

        if ($laneGlob === $taskPattern) {
            return true;
        }

        $laneSegments = $this->splitGlob($laneGlob);
        $taskSegments = $this->splitGlob($taskPattern);

        $laneCount = count($laneSegments);
        if ($laneCount > 0 && $laneSegments[$laneCount - 1] === '**') {
            $prefix = array_slice($laneSegments, 0, $laneCount - 1);
            if ($this->prefixCoveredByTask($prefix, $taskSegments)) {
                return true;
            }
        }

        if (!in_array('**', $taskSegments, true)) {
            return $this->containsFixedSegments($taskSegments, 0, $laneSegments, 0, []);
        }

        return $this->samplesContained($laneGlob, $taskPattern);
    }

    /**
     * Every path matched by the task starts with a prefix matching $prefix.
     *
     * @param list<string> $prefix
     * @param list<string> $taskSegments
     */
    private function prefixCoveredByTask(array $prefix, array $taskSegments): bool
    {
        $index = 0;

        foreach ($prefix as $prefixSegment) {
            if (!isset($taskSegments[$index])) {
                return false;
            }

            if ($taskSegments[$index] === '**') {
                return false;
            }

            if (!$this->segmentContains($prefixSegment, $taskSegments[$index])) {
                return false;
            }

            $index++;
        }

        return true;
    }

    /**
     * @param list<string> $taskSegments
     * @param list<string> $laneSegments
     * @param array<string,bool> $memo
     */
    private function containsFixedSegments(array $taskSegments, int $taskIndex, array $laneSegments, int $laneIndex, array $memo): bool
    {
        $key = $taskIndex . ':' . $laneIndex;
        if (isset($memo[$key])) {
            return $memo[$key];
        }

        if ($taskIndex === count($taskSegments)) {
            for ($index = $laneIndex; $index < count($laneSegments); $index++) {
                if ($laneSegments[$index] !== '**') {
                    return $memo[$key] = false;
                }
            }

            return $memo[$key] = true;
        }

        if ($laneIndex === count($laneSegments)) {
            return $memo[$key] = false;
        }

        if ($laneSegments[$laneIndex] === '**') {
            if ($this->containsFixedSegments($taskSegments, $taskIndex, $laneSegments, $laneIndex + 1, $memo)) {
                return $memo[$key] = true;
            }

            return $memo[$key] = $this->containsFixedSegments(
                $taskSegments,
                $taskIndex + 1,
                $laneSegments,
                $laneIndex,
                $memo
            );
        }

        if (!$this->segmentContains($laneSegments[$laneIndex], $taskSegments[$taskIndex])) {
            return $memo[$key] = false;
        }

        return $memo[$key] = $this->containsFixedSegments(
            $taskSegments,
            $taskIndex + 1,
            $laneSegments,
            $laneIndex + 1,
            $memo
        );
    }

    /**
     * Segment-level language inclusion: L($task) subset of L($lane).
     */
    private function segmentContains(string $lane, string $task): bool
    {
        if ($lane === $task) {
            return true;
        }

        if (!$this->hasWildcard($task)) {
            return $this->segmentMatch($lane, $task);
        }

        $alphabet = [];
        foreach ([$lane, $task] as $pattern) {
            $length = strlen($pattern);
            for ($index = 0; $index < $length; $index++) {
                $char = $pattern[$index];
                if ($char !== '*' && $char !== '?') {
                    $alphabet[$char] = true;
                }
            }
        }

        $alphabet = array_keys($alphabet);
        $other = "\x01";
        while (in_array($other, $alphabet, true)) {
            $other .= "\x01";
        }
        $alphabet[] = $other;

        $startTask = $this->epsilonClosure($task, [0]);
        $startLane = $this->epsilonClosure($lane, [0]);
        $queue = [[$startTask, $startLane]];
        $seen = [$this->stateKey($startTask, $startLane) => true];

        while ($queue !== []) {
            [$taskStates, $laneStates] = array_shift($queue);

            $taskAccepting = in_array(strlen($task), $taskStates, true);
            $laneAccepting = in_array(strlen($lane), $laneStates, true);

            if ($taskAccepting && !$laneAccepting) {
                return false;
            }

            foreach ($alphabet as $char) {
                $nextTask = $this->nfaStep($task, $taskStates, $char, $other);
                if ($nextTask === []) {
                    continue;
                }

                $nextLane = $this->nfaStep($lane, $laneStates, $char, $other);
                $key = $this->stateKey($nextTask, $nextLane);
                if (isset($seen[$key])) {
                    continue;
                }

                $seen[$key] = true;
                $queue[] = [$nextTask, $nextLane];
            }
        }

        return true;
    }

    /**
     * @param list<int> $states
     * @return list<int>
     */
    private function epsilonClosure(string $pattern, array $states): array
    {
        $set = [];
        $stack = [];

        foreach ($states as $state) {
            if ($state >= 0 && $state <= strlen($pattern) && !isset($set[$state])) {
                $set[$state] = true;
                $stack[] = $state;
            }
        }

        while ($stack !== []) {
            $state = array_pop($stack);
            if ($state < strlen($pattern) && $pattern[$state] === '*' && !isset($set[$state + 1])) {
                $set[$state + 1] = true;
                $stack[] = $state + 1;
            }
        }

        $result = array_keys($set);
        sort($result);

        return $result;
    }

    /**
     * @param list<int> $states
     * @return list<int>
     */
    private function nfaStep(string $pattern, array $states, string $char, string $other): array
    {
        $next = [];
        $length = strlen($pattern);

        foreach ($states as $state) {
            if ($state >= $length) {
                continue;
            }

            $patternChar = $pattern[$state];

            if ($patternChar === '*') {
                $next[] = $state;
            } elseif ($patternChar === '?') {
                $next[] = $state + 1;
            } elseif ($char !== $other && $patternChar === $char) {
                $next[] = $state + 1;
            }
        }

        return $this->epsilonClosure($pattern, $next);
    }

    /**
     * @param list<int> $taskStates
     * @param list<int> $laneStates
     */
    private function stateKey(array $taskStates, array $laneStates): string
    {
        return implode(',', $taskStates) . '|' . implode(',', $laneStates);
    }

    /**
     * Do the two path globs match at least one common path?
     */
    private function globsIntersect(string $left, string $right): bool
    {
        $leftSegments = $this->splitGlob($this->normalizePath($left));
        $rightSegments = $this->splitGlob($this->normalizePath($right));

        return $this->intersectSegments($leftSegments, 0, $rightSegments, 0, []);
    }

    /**
     * @param list<string> $left
     * @param list<string> $right
     * @param array<string,bool> $memo
     */
    private function intersectSegments(array $left, int $leftIndex, array $right, int $rightIndex, array $memo): bool
    {
        $key = $leftIndex . ':' . $rightIndex;
        if (isset($memo[$key])) {
            return $memo[$key];
        }

        if ($leftIndex === count($left) && $rightIndex === count($right)) {
            return $memo[$key] = true;
        }

        if ($leftIndex === count($left)) {
            return $memo[$key] = $this->allDoubleStar(array_slice($right, $rightIndex));
        }

        if ($rightIndex === count($right)) {
            return $memo[$key] = $this->allDoubleStar(array_slice($left, $leftIndex));
        }

        if ($left[$leftIndex] === '**') {
            if ($this->intersectSegments($left, $leftIndex + 1, $right, $rightIndex, $memo)) {
                return $memo[$key] = true;
            }

            return $memo[$key] = $this->intersectSegments(
                $left,
                $leftIndex,
                $right,
                $rightIndex + 1,
                $memo
            );
        }

        if ($right[$rightIndex] === '**') {
            if ($this->intersectSegments($left, $leftIndex, $right, $rightIndex + 1, $memo)) {
                return $memo[$key] = true;
            }

            return $memo[$key] = $this->intersectSegments(
                $left,
                $leftIndex + 1,
                $right,
                $rightIndex,
                $memo
            );
        }

        if (!$this->segmentGlobsIntersect($left[$leftIndex], $right[$rightIndex])) {
            return $memo[$key] = false;
        }

        return $memo[$key] = $this->intersectSegments(
            $left,
            $leftIndex + 1,
            $right,
            $rightIndex + 1,
            $memo
        );
    }

    /**
     * @param list<string> $segments
     */
    private function allDoubleStar(array $segments): bool
    {
        foreach ($segments as $segment) {
            if ($segment !== '**') {
                return false;
            }
        }

        return true;
    }

    /**
     * Segment-level glob intersection (no "/" inside a segment).
     */
    private function segmentGlobsIntersect(string $left, string $right): bool
    {
        if ($left === $right) {
            return true;
        }

        $leftLength = strlen($left);
        $rightLength = strlen($right);
        $memo = [];

        $dp = function (int $leftIndex, int $rightIndex) use (&$dp, &$memo, $left, $right, $leftLength, $rightLength): bool {
            $key = $leftIndex . ':' . $rightIndex;
            if (isset($memo[$key])) {
                return $memo[$key];
            }

            if ($leftIndex === $leftLength && $rightIndex === $rightLength) {
                return $memo[$key] = true;
            }

            if ($leftIndex === $leftLength) {
                for ($index = $rightIndex; $index < $rightLength; $index++) {
                    if ($right[$index] !== '*') {
                        return $memo[$key] = false;
                    }
                }

                return $memo[$key] = true;
            }

            if ($rightIndex === $rightLength) {
                for ($index = $leftIndex; $index < $leftLength; $index++) {
                    if ($left[$index] !== '*') {
                        return $memo[$key] = false;
                    }
                }

                return $memo[$key] = true;
            }

            $leftChar = $left[$leftIndex];
            $rightChar = $right[$rightIndex];

            if ($leftChar === '*' && $rightChar === '*') {
                return $memo[$key] = $dp($leftIndex + 1, $rightIndex) || $dp($leftIndex, $rightIndex + 1);
            }

            if ($leftChar === '*') {
                return $memo[$key] = $dp($leftIndex + 1, $rightIndex) || $dp($leftIndex, $rightIndex + 1);
            }

            if ($rightChar === '*') {
                return $memo[$key] = $dp($leftIndex, $rightIndex + 1) || $dp($leftIndex + 1, $rightIndex);
            }

            $compatible = $leftChar === '?' || $rightChar === '?' || $leftChar === $rightChar;

            return $memo[$key] = $compatible ? $dp($leftIndex + 1, $rightIndex + 1) : false;
        };

        return $dp(0, 0);
    }

    /**
     * Fallback containment check for task globs containing "**" that are not
     * covered by the prefix fast path. Generates bounded witnesses from the
     * task glob and requires every witness to match the lane glob.
     */
    private function samplesContained(string $laneGlob, string $taskPattern): bool
    {
        $segments = $this->splitGlob($taskPattern);
        $variants = [[]];

        foreach ($segments as $segment) {
            if ($segment === '**') {
                $options = [[], ['__glob__'], ['__glob1__', '__glob2__']];
            } else {
                $options = $this->expandSegmentSamples($segment);
            }

            $next = [];
            foreach ($variants as $prefix) {
                foreach ($options as $option) {
                    $next[] = array_merge($prefix, $option);
                }
            }

            if (count($next) > 128) {
                $next = array_slice($next, 0, 128);
            }

            $variants = $next;
        }

        foreach ($variants as $variant) {
            if ($variant === []) {
                continue;
            }

            if (!$this->globMatch($laneGlob, implode('/', $variant))) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<list<string>>
     */
    private function expandSegmentSamples(string $segment): array
    {
        if (!$this->hasWildcard($segment)) {
            return [[$segment]];
        }

        $samples = [];
        foreach ([['__star__', 'x'], ['zz', 'q'], ['a', 'b']] as [$star, $question]) {
            $samples[] = [str_replace(['*', '?'], [$star, $question], $segment)];
        }

        return $samples;
    }

    // ---------------------------------------------------------------------
    // Literal/glob matching
    // ---------------------------------------------------------------------

    private function globMatch(string $pattern, string $value): bool
    {
        $patternSegments = $this->splitGlob($this->normalizePath($pattern));
        $valueSegments = $this->splitGlob($this->normalizePath($value));

        return $this->matchSegments($patternSegments, 0, $valueSegments, 0);
    }

    /**
     * @param list<string> $pattern
     * @param list<string> $value
     */
    private function matchSegments(array $pattern, int $patternIndex, array $value, int $valueIndex): bool
    {
        if ($patternIndex === count($pattern)) {
            return $valueIndex === count($value);
        }

        if ($pattern[$patternIndex] === '**') {
            if ($this->matchSegments($pattern, $patternIndex + 1, $value, $valueIndex)) {
                return true;
            }

            return $valueIndex < count($value)
                && $this->matchSegments($pattern, $patternIndex, $value, $valueIndex + 1);
        }

        if ($valueIndex === count($value)) {
            return false;
        }

        return $this->segmentMatch($pattern[$patternIndex], $value[$valueIndex])
            && $this->matchSegments($pattern, $patternIndex + 1, $value, $valueIndex + 1);
    }

    private function segmentMatch(string $pattern, string $value): bool
    {
        $patternIndex = 0;
        $valueIndex = 0;
        $starIndex = -1;
        $matchIndex = 0;
        $patternLength = strlen($pattern);
        $valueLength = strlen($value);

        while ($valueIndex < $valueLength) {
            if ($patternIndex < $patternLength
                && ($pattern[$patternIndex] === '?' || $pattern[$patternIndex] === $value[$valueIndex])
            ) {
                $patternIndex++;
                $valueIndex++;
                continue;
            }

            if ($patternIndex < $patternLength && $pattern[$patternIndex] === '*') {
                $starIndex = $patternIndex;
                $matchIndex = $valueIndex;
                $patternIndex++;
                continue;
            }

            if ($starIndex !== -1) {
                $patternIndex = $starIndex + 1;
                $matchIndex++;
                $valueIndex = $matchIndex;
                continue;
            }

            return false;
        }

        while ($patternIndex < $patternLength && $pattern[$patternIndex] === '*') {
            $patternIndex++;
        }

        return $patternIndex === $patternLength;
    }

    private function hasWildcard(string $pattern): bool
    {
        return strpbrk($pattern, '*?') !== false;
    }

    private function normalizePath(string $path): string
    {
        $path = trim($path);
        $path = str_replace('\\', '/', $path);

        while (str_starts_with($path, './')) {
            $path = substr($path, 2);
        }

        return $path;
    }

    /**
     * @return list<string>
     */
    private function splitGlob(string $pattern): array
    {
        $pattern = trim($pattern, '/');
        if ($pattern === '') {
            return [];
        }

        return explode('/', $pattern);
    }

    // ---------------------------------------------------------------------
    // Output
    // ---------------------------------------------------------------------

    private function printReport(): void
    {
        $taskIds = array_column($this->tasks, 'id');
        $laneCount = count($this->laneGlobs);

        $this->line('');
        $this->line('Parsed master task table: ' . count($this->tasks) . ' task(s), ' . count(array_unique($taskIds)) . ' unique ID(s)');
        $this->line('Parsed lock matrix: ' . $laneCount . ' lane(s) with exclusive globs');

        if ($this->laneExceptions !== []) {
            foreach ($this->laneExceptions as $lane => $exceptions) {
                if ($exceptions === []) {
                    continue;
                }

                $this->line('Lock matrix exception: ' . $lane . ' excludes `' . implode('`, `', $exceptions) . '`');
            }
        }

        $this->line('');
        $this->line('Task scopes:');

        foreach ($this->tasks as $task) {
            $status = $this->taskStatus($task);
            $pathCount = count($task['paths']);
            $readOnlyCount = count(array_filter($task['paths'], static fn (array $path): bool => $path['read_only']));

            if ($pathCount === 0) {
                $detail = 'no edit scope (read-only/—)';
            } elseif ($readOnlyCount === $pathCount) {
                $detail = $pathCount . ' read-only path(s)';
            } else {
                $detail = $pathCount . ' path(s)';
            }

            $this->line(sprintf('[%s] %s %s: %s', $status, $task['id'], $task['lane'], $detail));
        }

        $this->line('');

        if ($this->warnings !== []) {
            $this->line('WARNINGS:');
            foreach ($this->warnings as $warning) {
                $this->line('  - ' . $warning);
            }
            $this->line('');
        }

        if ($this->errors !== []) {
            $this->line('CONFLICTS / ERRORS:');
            foreach ($this->errors as $error) {
                $this->line('  - ' . $error);
            }
            $this->line('');
            $this->line('RESULT: FAIL (' . count($this->errors) . ' error(s))');

            return;
        }

        $this->line('RESULT: PASS (' . count($this->tasks) . ' task(s), ' . $laneCount . ' lane(s), 0 conflict(s))');
    }

    /**
     * @param array{id:string,lane:string,raw_lane:string,files_cell:string,paths:list<array{path:string,read_only:bool}>} $task
     */
    private function taskStatus(array $task): string
    {
        if (isset($this->taskFailures[$task['id']])) {
            return 'FAIL';
        }

        if ($task['paths'] === []) {
            return 'READ-ONLY';
        }

        $readOnly = count(array_filter($task['paths'], static fn (array $path): bool => $path['read_only']));
        if ($readOnly === count($task['paths'])) {
            return 'READ-ONLY';
        }

        return 'OK';
    }

    private function line(string $message): void
    {
        echo $message . PHP_EOL;
    }
}

// -------------------------------------------------------------------------
// CLI
// -------------------------------------------------------------------------

$options = getopt('', ['plan:', 'help']);
if ($options === false) {
    fwrite(STDERR, "Usage: php tools/check-plan-locks.php [--plan=<path>]\n");
    exit(2);
}

if (isset($options['help'])) {
    fwrite(STDOUT, "MinePOS plan lock validator\n\n");
    fwrite(STDOUT, "Usage: php tools/check-plan-locks.php [--plan=<path>]\n\n");
    fwrite(STDOUT, "Default plan: docs/plan/minepos-sqlite-modernization.md\n");
    fwrite(STDOUT, "Exit 0 on pass, 1 on conflict, 2 on usage/parse error.\n");
    exit(0);
}

$root = dirname(__DIR__);
$defaultPlan = $root . DIRECTORY_SEPARATOR . 'docs' . DIRECTORY_SEPARATOR . 'plan' . DIRECTORY_SEPARATOR . 'minepos-sqlite-modernization.md';
$planPath = isset($options['plan']) && is_string($options['plan']) && $options['plan'] !== ''
    ? $options['plan']
    : $defaultPlan;

if (!str_starts_with($planPath, '/') && !preg_match('/^[A-Za-z]:[\\\\\/]/', $planPath)) {
    $planPath = getcwd() . DIRECTORY_SEPARATOR . $planPath;
}

$validator = new PlanLockValidator($planPath);
exit($validator->run());
