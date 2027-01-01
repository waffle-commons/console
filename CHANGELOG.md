# Changelog — waffle-commons/console

All notable changes to this component are documented in this file.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and the project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).
Released in lockstep with the Waffle Commons umbrella tag.

## [Unreleased]

### Added
- `queue:failed` (`QueueFailedCommand`): lists the dead letters without their payload, removes one (`--remove=<id>`) or purges those it lists (`--purge`).
- `help <command>`: prints the command's synopsis, then its help when it has any; `help` alone lists the commands, as `list` does (D-051, D-052, D-056).
- `ArgvInput::withArgumentNames()`: a copy whose positional values are bound, in order, to the names given. The input itself never changes, a new call replaces the earlier binding, and the positional values beyond the names stay unbound (`getRawArguments()` only) (D-061).

### Deprecated
- `container:compile` (`Command\ContainerCompileCommand`), with `Compiler\ContainerCompiler` and `Exception\CompilerException`: the compiled container is retired (2026-12-28). Behind the `SecureContainer` the kernel boots with, it handed every service back to the runtime container, so it saved nothing.
- `route:compile` (`Command\RouteCompileCommand`): the router reads its routes from the code at every boot, never from the file it writes. `route:list` lists them.
- Both commands still work, and say so on the error output. They are removed in 1.0.0-RC1: drop them from `bin/waffle` and from the image build, and delete `var/cache/CompiledContainer.php` and `var/cache/routes.trie.php`. `serializer:compile` stays.
- `ArgvInput::bindArgumentNames()`: it mutates the input; use `withArgumentNames()`; removed in 1.0.0-RC1 (D-061).

### Security
- S-B1-02 (MEDIUM, queue).
- S-B1-07 (LOW, queue).
- S-B1-08 (LOW, queue).
- S-B2-09 (LOW, console).
- S-B2-01 (MEDIUM, console).
- S-A08-03 (LOW, console).
- S-A03-04 (LOW, console).
- Second audit, S-A05-02 (LOW, console).
- Second audit, S-A03-01 (MEDIUM, skeleton).

### Changed
- `security:compare-audit` scans the path of an input built by name; it scanned `src` and could pass. The command line is unchanged.
- `security:audit` and `security:compare-audit` exit 1 when they find something, as `igor:audit` does: a CI step that runs them fails on a finding. A usage error exits 64.
- Every command, and the application's own `[error]` line, print the control characters of a failure's message as C escapes (`\n`, `\r`, `\033`), so a message of several lines takes one. The dead-letter store keeps the message as given.
- `queue:work` settles each delivery through an internal `MessageSettler` (handle, acknowledge, retry, dead-letter), and `make:repository` splits its `execute()` into helpers: both drop under Mago's size thresholds (M-console-ops-12).
- `queue:failed` reads its options through an internal `FailedListOptions`, which brings the command under Mago's defect-score threshold; its options, messages and exit codes are unchanged (M-console-ops-12).
- The SEC-03 comparison scanner tokenises with `PhpToken::tokenize()`: typed tokens instead of `token_get_all()` arrays narrowed by a docblock (M-console-ops-13).
- `ConsoleApplication::run()` exits with the usage code (64) for a console `InvalidArgumentException`, and the Maker throws the component's own exceptions (`InvalidArgumentException` for a bad argument, `ConsoleException` otherwise) instead of SPL ones (M-console-ops-10).
- `db:migrate`, `db:rollback`, `db:status`, `data:warmup`, `queue:failed`, `cache:clear`, `route:compile` and `container:compile` catch only their collaborators' failures (the contract's exception or a runtime exception), with the same messages and exit codes; an engine error reaches `ConsoleApplication::run()`'s handler (`[error] …`, exit 1), after the pool reset where there is one (M-console-ops-10).
- `make:dto` and `make:entity` type a field given without a type as `string` and refuse `mixed` as a usage error; the container compiler and `route:compile` carry no `mixed` type (M-console-ops-06).
- The Maker writes through utils' `AtomicFile` and lints with `PhpLint` (the shared copies of what it did by hand).
- `queue:work --max-attempts` is at most 1 000 000 (`WorkerOptions::MAX_ATTEMPTS`), the most attempts the queue codec reads; a higher limit could never be reached.
- `queue:work` dead-letters, without handling it again, a delivery whose attempts were all spent by workers that stopped while handling it (a crash, a kill, memory exhaustion): it would stop every next worker too.
- `queue:work --queue` refuses a name outside the contracts' `QUEUE_NAME_PATTERN` as a usage error (exit 64), not on the first read (exit 1), which a supervisor would restart again and again.
- **Breaking:** requires PHP `^8.5.14` (was `^8.5`), the security release of December 2026.
- CI: TruffleHog v3.100.1 (pinned with its `version:` input), igor-php 0.11.0 (pinned for every step of the igor job), Composer 2.11.2 and the Codecov CLI v11.3.2, each a fixed release.
- Development dependencies: PHPUnit 12.5.45, psalm 6.21.4, igor-php `^0.11.0` and mago `^1.61`. `phpunit.xml` drops `cacheResult`, the PHPUnit 12.5 default.
- `composer igor` runs `scripts/igor-pinned.sh`: igor-php 0.11.0, the release pinned there, kept in `vendor/` after its first download.
- `composer mago` runs `scripts/mago-pinned.sh`: Mago 1.61.0, the release pinned there, checked against its SHA-256 before it runs, kept in `vendor/` after its first download.
- `igor.json`: `Psr\` is back among the safe namespaces, which igor's own defaults include.
- An unknown command exits with the usage code (64) at dispatch, `help <command>` included. A `CommandNotFoundExceptionInterface` thrown from a command's own `execute()` stays that command's failure (1) (D-050, D-059, D-060).
- `route:compile`, `container:compile` and the Maker bind their arguments on a copy (`withArgumentNames()`). `AbstractMakerCommand::bindArgumentNames()` returns that copy and binds any input, not only an `ArgvInput`: a maker reads its arguments from the input it returns (D-061).
- `ArgvInput::getOptions()` is typed `array<string, string|true>`: a bare flag is `true`, never `false` (D-063).
- The container compiler reads the class definitions through `CompilableContainerInterface::classDefinitions()` instead of reflecting a private `definitions` property, and refuses any other container with a `CompilerException` (D-077).
- The class `container:compile` generates declares `get(string $id): object` and `set(string $id, object|string $concrete)`, as the 0.1.0-beta8 `ContainerInterface` does (D-074). Regenerate the artefact after upgrading: one generated before 0.1.0-beta8 declares `get(): mixed`, which PHP refuses when it loads the class.
- `queue:work` follows the result of `acknowledge()` and `release()`. A delivery another worker settled first prints `settled elsewhere` instead of `handled`, `retry` or `failed`, with a warning in the log; a dead letter stored for it is kept, never removed, and logged as a possible duplicate (D-117 to D-119).
- The Maker's listener stub implements `EventListenerInterface`, the marker discovery registers listeners by (D-099), and its voter stub types the subject `?object` (D-152).
### Fixed
- What the Maker writes now loads and works as it is: `make:controller` puts `#[Route]` on the class, without which discovery skipped it, and names the route after the controller; `make:command` writes a `readonly` class, as `AbstractCommand` requires; `make:entity` imports the `ValidationException` its hooks throw, and `make:dto` uses utils' one, not waffle's deprecated copy; `make:repository` asks for a relational pool and names the SQL dialect it compiles for in a `DIALECT` constant, to set to your database's, and says so; `make:http-client` lets the client's PSR-18 exceptions through instead of wrapping each in an anonymous class.
- `route:compile` lets its artifact rehydrate exactly the classes the payload holds, so a format-2 trie artifact (its nodes, placeholders and patterns) reads back whole (M-http-10 follow-up).
- `route:compile <artifact-path>` writes to the path it is given; from `bin/waffle` it ignored it and wrote `var/cache/routes.trie.php`.
- `container:compile <artifact-path>` writes to the path it is given; from `bin/waffle` it ignored it and wrote `var/cache/CompiledContainer.php`.
- The class `container:compile` generates types its constructor on the contracts' `ContainerInterface`, so it accepts the container the kernel hands it (the `SecureContainer` decorator); it threw a `TypeError` and the kernel always fell back to reflection. Over a container other than the one it was compiled against, it delegates every id to that container.

## [0.1.0-beta7] — 2026-11

**Theme: `queue:work`, the migration lifecycle commands and one instance per service in AOT mode.**

### Changed
- **Mago analyzes the whole component with no ignore list.** The Beta-0 list silenced 56 analyzer codes in `src/` and `tests/` and hid 128 findings, now fixed natively: redundant casts, untyped JSON and reflection values (kept in one-element lists and narrowed in place: `Maker\Psr4Roots` reads `autoload.psr-4`, the container compiler keeps only class-name definitions), possibly-missing indexes, typed test doubles. The makers no longer call `bindArgumentNames()` through the `InputInterface` contract, which lacks it: `AbstractMakerCommand::bindArgumentNames()` binds positional names on the argv parser and leaves any other input, already named, as it is.
- **One instance per service in AOT mode (CARRY-06).** The compiled container's `get()` builds the services it inlines through the runtime container's `memoise()` (`waffle-commons/container` 0.1.0-beta7) and keeps its own memo as a fast path. A closure factory or an autowired service that resolves the same id through the runtime now gets the same instance. Before, it built a second one: Beta-6 accepted that as a known constraint. `reset()` only delegates now: the runtime's cascade resets each service once. The compiler refuses a runtime container class that lacks `memoise()` when any definition is inlinable. Artefacts compiled before this change keep their old behaviour until `container:compile` runs again.

### Added
- **`queue:work` ([QUEUE-02]).** `Command\QueueWorkCommand` runs the queue worker against contracts only
  (`QueueConsumerInterface`, `FailedMessageStoreInterface`, `MessageHandlerInterface`, `ResettableInterface`, the
  PSR-20 clock, a PSR-3 logger, the tracer and the propagator); the application wires the driver in `bin/waffle`.
  It retries with an exponential back-off, dead-letters a message with its full envelope after the last attempt,
  resets the container after every message, recycles on a message count or a memory ceiling, drains on SIGTERM and
  SIGINT through `pcntl`, and runs each message in a consumer span that continues the dispatcher's trace.
  `Queue\WorkerOptions` reads and bounds its options (`--queue`, `--max-messages`, `--memory-limit`,
  `--max-attempts`, `--backoff`, `--wait`).
- The command carries no class-level `#[WorkerSafe(scope: 'cli')]`: unlike the one-shot commands, one invocation
  handles thousands of messages. It is stateless (`final readonly`) instead.
- Its tests send a real SIGTERM and SIGINT to the test process to prove the drain.
- **Migration lifecycle ([OPS-03]).** `Command\MigrationStatusCommand` (`db:status`) lists every version found on
  disk or in the migration log as applied, pending or missing, with its application time and whether it has a down
  script. `Command\MigrationRollbackCommand` (`db:rollback [--steps=N]`) reverts the N most recent versions, 1 by
  default; a `--steps` that is not a whole number of at least 1 exits 64 (usage) before the database is touched.
  Both depend on contracts only (`MigrationRunnerInterface`, `ResettableInterface`) and reset the pool on the way
  out, like `db:migrate`.
- `Maker\Command\MakeMigrationCommand` (`make:migration <Name>`) writes `Version<YYYYMMDD><NN>_<Name>.sql` and its
  `.down.sql` into the migrations directory (the `$migrationsPath` the application passes, or `--target=`): the date
  comes from the injected PSR-20 clock, NN is the day's next free number (01 to 99). Both files hold only comments,
  which the runner refuses, so an unedited file is never logged.
- `AbstractMakerCommand::writeTextFile()`: the same atomic write as `writeFile()`, without the `php -l` check, for
  output that is not PHP source.

### Dependencies
- `psr/clock` and `psr/log` are direct requirements. `ext-pcntl` is suggested: without it, a signal stops the worker
  at once, and the message in flight is delivered again once the queue reclaims it.

## [0.1.0-beta6] — 2026-09

**Theme: code-generation and AOT hardening.**

### Fixed
- Waffle Maker validates every interpolated CLI token against strict identifier/type grammars and runs `php -l` on generated source before the atomic write, closing a codegen-injection path (Beta6 audit FIX-01).
- The generated route cache rehydrates with `unserialize(..., ['allowed_classes' => [MatchedRoute::class]])` instead of an unrestricted call (defence-in-depth; no untrusted-input path reached it).
- The compiled container memoises **only inlined services**: passthrough singletons delegate to the runtime container instead of being memoised twice, so a `ResettableInterface` service resets exactly once per request in AOT mode as it does interpreted.

### Changed
- **Worker-safety audit coverage.** This component was never audited by `wfl igor`: it had no `igor-php/igor-php` in `require-dev`, so the ecosystem runner silently skipped it for four releases. It now ships `igor.json`, the `composer igor` script, and the dev dependency, and is part of the 0-KO gate.
- **Worker-safety annotations.** The CLI-only classes (`ConsoleApplication`, `ArgvInput`, `StreamOutput`, `NullOutput`, and the built-in commands) carry a class-level `#[WorkerSafe(scope: 'cli')]`: they are constructed per `bin/waffle` invocation and never enter the FrankenPHP worker container.

### Documentation
- The README now links into the central Diátaxis documentation tree (DOC-02).

## [0.1.0-beta5] — 2026-07-08

**Theme: context-aware voters & unpredictable temp names.**

### Added
- `Command\ContainerCompileCommand` (`container:compile`) + `Compiler\ContainerCompiler` — the AOT-01 service-container compiler. Reads the booted, locked runtime container's definition map and emits a generated `CompiledContainer` (default artifact `var/cache/CompiledContainer.php`) with hardcoded constructor wiring for inlinable definitions, delegating closures/pre-registered objects to the composed runtime container. The emitted graph is identical to the runtime container's; only the resolution mechanism (static calls instead of reflection) changes. Source is hand-assembled — no codegen dependency — to hold the contracts-only perimeter. `Exception\CompilerException` is raised when a graph cannot be compiled to static source.
- `Command\RouteCompileCommand` (`route:compile`) — the AOT-02 routing-table compiler. Serialises the router's priority-sorted `MatchedRoute` list to a build-time artifact (default `var/cache/routes.trie.php`) the router rehydrates at boot, skipping discovery on the hot path. An optional app-wired trie-builder closure may produce the concrete `RouteTrie` array; with none injected the command serialises the route list directly and the router rebuilds the trie at boot (mandatory fallback, identical behaviour either way).

### Changed
- Waffle Maker `make:voter`: the generated voter (`voter.stub`) and the `AllowAllVoter` test helper now implement the context-aware `decide(SecurityContextInterface $ctx, mixed $subject = null): bool` signature — the authenticated identity is reachable via `$ctx->getIdentity()` and `$subject` carries the resource under decision (still fail-closed by default). The stub now imports `Waffle\Commons\Contracts\Auth\SecurityContextInterface`.
- **DX-01** — `Maker\AbstractMakerCommand` now derives the atomic-write temp-file suffix from `bin2hex(random_bytes(6))` instead of `uniqid('wfl', true)`, removing the guessable temp path (Anti-OWASP A05:2021).
- `mago.toml`: the `cyclomatic-complexity` linter rule is now enabled with a ratchet `threshold = 50` (previously disabled).

## [0.1.0-beta4] — 2026-06-13

**Theme: timing-safety gate.**

### Added
- `Audit\SensitiveComparisonScanner` + `Command\SensitiveComparisonAuditCommand` (`security:compare-audit`) — a `token_get_all` scan that bans naive `===` / `!==` on secret/token/HMAC/signature operands which must use `hash_equals()` (SEC-03); also exposed monorepo-wide as `wfl compare-audit`.

### Changed
- Worker-safety migration to igor-php 0.7 (`#[WorkerSafe]`).

## [0.1.0-beta3] — 2026-06-07

**Theme: identity federation & stateless persistence (ecosystem wave).**

### Added
- `Waffle\Commons\Console\Command\MemoryAuditCommand` (`igor:audit`) — streams the monorepo-wide Igor memory-leak & state-mutation audit (`igor.sh`). Thin by design: it depends only on `Waffle\Commons\Contracts\Runtime\AuditRunnerInterface` (the `proc_open` engine lives in `waffle-commons/runtime`), so `console` gains no dependency edge. Returns `NO_INPUT` when the audit script is absent and `FAILURE` when Igor reports dangerous shared state. Distinct from `security:audit`, which audits ABAC/CSRF route coverage.
- `Waffle\Commons\Console\Command\DataWarmupCommand` (`data:warmup`) — pre-compiles registered SQR trees (and any other `DataWarmerInterface` artifact) into OPcache shared memory ahead of the first live request (Roadmap Beta-3 "CLI Route & Cache Warmup"). Depends only on the new `Contracts\Data\Warmup\DataWarmerInterface`; applications wire their concrete warmers in `bin/waffle`. Idempotent and strictly CLI-side.
- Waffle Maker: `make:entity` — immutable RFC-022 persistence entity with PHP 8.5 property-hook validation (`entity` stub) — and `make:repository` — stateless repository composing the worker-safe `SQLRepository` plus its `DataMapperInterface` mapper pair (`repository` / `repository_mapper` stubs, `--table` / `--identity` options, entity-suffix normalisation).

### Changed
- Lockstep version bump; `composer.lock` refreshed with the beta-3 dependency wave.

### Tests
- `MemoryAuditCommandTest` and the `FakeAuditRunner` helper added — cover `--local`/`-s` flag forwarding, the missing-script (`NO_INPUT`) path, and pass/fail exit mapping against a fake runner.
- `DataWarmupCommandTest` — empty registry, multi-warmer aggregation, "nothing to warm" reporting and failure exit mapping.
- `MakerCommandsTest` extended for `make:entity` (generated hooks + constructor) and `make:repository` (repository + mapper pair, `Repository`-suffix and `--table` defaults, metadata/edge cases).

## [0.1.0-beta2.1] — 2026-05-30

### Changed
- Lockstep re-tag of `0.1.0-beta2` (umbrella housekeeping patch) — no source changes in this component.

## [0.1.0-beta2] — 2026-05-29

### Changed
- Lockstep version bump; `composer.lock` refreshed to align with the ecosystem-wide dependency wave.

## [0.1.0-beta1]

See the umbrella [CHANGELOG](../CHANGELOG.md#010-beta1) for the full Beta-1 narrative — zero-magic CLI runtime with explicit command registration.
