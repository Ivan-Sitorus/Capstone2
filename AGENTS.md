# Orchestration Workflow (Plan-Agnostic, Short-Term)

This file defines how work is orchestrated in this repository. It is not tied to a single plan. Derive the task graph, ownership map, and gates from the active plan.

## 1. Principles

- Maximize safe parallelism, not raw agent count.
- Use a rolling, completion-driven pipeline; never impose a batch barrier.
- One active owner per file or area.
- Verify before merge; never merge unverified work.
- No workaround, monkey patch, or dead code.
- Prefer small, atomic changes with explicit acceptance criteria.

## 2. Parallel Execution Strategy

Before starting work:

1. Build a dependency graph from the plan: task dependencies, file ownership, shared resources, and decision gates.
2. Mark tasks as ready only when their dependencies are merged and no file lock is active.
3. Partition ready tasks into file-disjoint lanes. Shared files and shared resources get one owner.
4. Cap active workers at a resource-safe level. More agents is not automatically more throughput.
5. Fill every free worker slot with the next ready task. Do not wait for unrelated sibling tasks.

Safe to parallelize:

- independent foundations with disjoint files;
- read-only exploration and research;
- targeted verification using isolated databases or ports;
- UI surfaces that do not share CSS, components, or page files.

Do not parallelize:

- tasks that edit the same file or area;
- migrations and schema-dependent work;
- builds, asset publishing, or other exclusive outputs;
- tasks waiting on a decision gate or missing runtime evidence;
- tasks whose contract is not frozen.

## 3. Rolling Completion Pipeline

On every task completion:

1. Retrieve the result and inspect the actual diff.
2. Run targeted verification for that task only.
3. If verification passes and no dependency is unresolved, merge into the integration branch.
4. Mark the task done, unblock dependents, and refill the freed worker slot.
5. If the task fails, triage or fix it without blocking unrelated lanes.

Do not wait for all siblings in a batch. A slow sibling is not a hard barrier by itself.

## 4. Predictive Branching

Predictive branching means starting dependent work before its prerequisite finishes, using a frozen contract.

Allowed only when:

- the contract is frozen;
- files are disjoint from the prerequisite and other active work;
- the branch is at most one dependency hop away;
- no migration, global configuration, or asset publishing is involved;
- the work can be tested against a mock or contract boundary.

Workflow:

1. Branch from the integration base, not from an unmerged dependency branch.
2. Mock the dependency at its boundary.
3. Write contract tests for both sides.
4. When the dependency merges, rebase the predictive branch and re-run affected verification.
5. If the predictive branch finishes before its dependency, park it. It must not hold a worker slot.
6. If the contract changes, discard or redo the branch; never force a merge.

## 5. Hard Barriers

Wait only when one of these is true:

- a dependency contract is not merged yet;
- the task conflicts with an active file lock;
- a shared resource is exclusive: database, port, build, asset publishing, or migration;
- a decision gate is not closed;
- runtime evidence is required before a behavior fix can be chosen;
- the final integration gate requires the full set.

A slow task is not a hard barrier.

## 6. File Ownership and Locks

- Compute the lock map from the active plan before execution.
- One active owner per file, glob, or area.
- Treat shared configuration, providers, design tokens, global CSS, shared components, and migrations as exclusive resources.
- If overlap is unavoidable, serialize the work or split ownership explicitly.
- Never merge two branches that modify the same ownership area without a resolved integration step.
- Use worktrees or branches and merge into an integration branch, not directly into the main branch.

## 7. Verification Levels

- Per task: diff inspection, diagnostics, relevant greps, and targeted tests.
- Per merge: re-run the tests affected by that merge.
- Final: full verification matrix only at the integration gate.

Heavy checks that need a shared database, port, or build output must be queued. Do not run them concurrently with a conflicting lane.

## 8. Known Tooling Limitation

The installed OpenCode plugin may wake the parent only when all successful background tasks complete. If a turn is active, process every completed task before starting new work. If the parent is idle, this limitation remains until the tooling is changed. Do not poll or simulate progress.

## 9. Scope

- Applies to this repository only.
- Does not modify global OpenCode or plugin configuration.
- Does not change application behavior.
- Do not execute any plan until the user explicitly requests it.
