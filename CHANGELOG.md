# Changelog

## Unreleased

### Added

- **`WARP_DB_TCP`** — `1` runs every throwaway mysqld on `127.0.0.1` with a
  free port and no Unix socket, `0` forces the socket. The build command then
  gets `DB_HOST` and `DB_PORT`, so the test connection must read them. Warp
  checks that first: if a `url`, a `read` / `write` / `direct` entry, a hard-coded
  host, a cached config or another default connection leads the build to any
  other server or to an sqlite file, it stops with an error and migrates
  nothing. On a Unix socket there is still no such check.
- **`WARP_DB_SLOTS_DIR`** — overrides `warp.db.slots_dir`.

### Fixed

- **`WARP_DB=1` in sandboxes without Unix sockets** — with `WARP_DB_TCP`
  unset, Warp uses TCP mode where creating a Unix socket fails (Claude Code's
  Linux sandbox, for one). Where AppArmor confines `/usr/sbin/mysqld`, as on
  Ubuntu, such a sandbox also needs `WARP_DB_MYSQLD` to point at a copy of
  `mysqld` outside `/usr/sbin` (see `docs/troubleshooting.md`). In TCP mode the
  runtime directory defaults to `.warp/run` in the app and the slots to a folder
  inside it, so nothing needs a writable `/tmp`. Everywhere else the flags,
  paths and defaults are those of 0.8.0.
- **A `mysqld` that cannot be signalled no longer hangs the run** — Warp waited
  forever for it to exit. It now finds out while `mysqld` starts, and fails with
  an error that names the pid and `WARP_DB_MYSQLD`. Later tests in the process
  fail at once with the same error instead of leaving one more `mysqld` each.
  When a snapshot build failed first, the error tells both.
- **Failed snapshot builds no longer pile up on disk** — a build first deletes
  what earlier builds left behind, also those of another version of the schema.
  It leaves alone a snapshot that another process is building at that moment.

## 0.8.0 - 2026-12-21

### Added

- **Machine-wide mysqld budget** — at most `WARP_DB_MAX_SERVERS` worker mysqlds
  run at once across every checkout on the machine (default: one per CPU core,
  Pest's own worker count; no limit if `fidry/cpu-core-counter` is missing or
  can't count). A worker over the budget prints one line and waits for a slot;
  slots are close-on-exec flocks under `/tmp/warp-db-slots`, so a crashed
  worker never keeps one, even when its mysqld outlives it. `0` turns the
  budget off. Config: `warp.db.max_servers`, `warp.db.slots_dir`.

### Fixed

- **Warm Gate registrations reset per test** — abilities, policies,
  before/after hooks, string callbacks, the policy guesser and the default
  denial response a test registers on the boot Gate no longer reach later
  tests in the same warm process. The default manifest records the Gate's
  boot registrations once per base application and puts them back before
  every sandbox.
- **Timing capture on Pest 3** — per-test timings are attributed to their
  test file under Pest 3, which keeps the file path in a private
  static `$__filename` where Pest 4 and 5 keep a public one. Before, every
  Pest 3 test came back unattributed and the timings artifact was empty.
- **Worker mysqld memory** — the throwaway worker and golden-build mysqld now
  start with `--table_open_cache=200`, `--table_definition_cache=400`,
  `--innodb_buffer_pool_size=32M`, `--innodb_log_buffer_size=8M` and
  `--temptable_max_ram=64M`, so each holds a few hundred MB instead of MySQL
  8.4's production defaults. Trigger-heavy schemas no longer grow each worker
  to 1–4 GB, since every cached open table keeps its own parsed copy of its
  triggers. `performance_schema` stays on, because host tests read it (for
  example `performance_schema.data_locks`); its own buffers are trimmed with
  `--performance_schema_digests_size=1000` and a zero size for the four
  `performance_schema_events_*_history_long_size` buffers, whose consumers are
  off by default. So the four `events_*_history_long` tables stay empty even
  when a host enables their consumers at runtime, and the statement digest
  summary holds at most 1000 rows per worker.

### Changed

- **PHP 8.6, PHPUnit 13 and Pest 5** — Warp runs on PHP 8.4, 8.5 and 8.6,
  and now accepts `phpunit/phpunit` `^11.1 || ^12.0 || ^13.0` and
  `phpunit/php-file-iterator` `^5.0 || ^6.0 || ^7.0`. No PHPUnit version is
  dropped. Warp's own suite runs on Pest 5 (`pestphp/pest ^5.4`), and CI
  tests PHP 8.4, 8.5 and 8.6, plus PHPUnit 11 (Pest 3) and PHPUnit 12
  (Pest 4) lanes on PHP 8.4. Shard discovery handles php-file-iterator
  7.0.1's new `Iterator`/`ExcludeIterator` constructors and PHPUnit 13's
  XML configuration `Loader`. Warm sandboxes keep Laravel's parallel-testing
  callbacks (cache prefix, compiled-view path, test database) on
  orchestra/testbench-core 11.8+, which resolves `ParallelTesting` through
  its facade before the service provider binds it.

## 0.7.2 - 2026-11-08

### Fixed

- **Native AIO off for throwaway mysqld** — worker and golden
  (`--initialize-insecure`) mysqld now start with `--innodb-use-native-aio=OFF`,
  so many parallel suites no longer exhaust the host-wide `fs.aio-max-nr` and
  abort with `io_setup()` EAGAIN.
- **Failed worker boot cleanup** — a worker whose clone or mysqld start fails
  (on first boot or on recycle) no longer leaves its worker directory or a
  stray mysqld behind. Cleanup errors are swallowed so the original exception
  is the one reported.

## 0.7.1 - 2026-08-07

### Fixed

- **CLI help and empty states** — `warp --help` / `-h` / `help` and
  `warp <command> --help` print command descriptions and exit 0 (no more
  `unknown option: --help`). Empty `warp timings` / `warp merge` messages name
  the TimingExtension → `WARP_TIMINGS=1` → `warp merge` path.
- **Host-app getting started** — README and getting-started lead with the modern
  Laravel wiring (`createClassicApplication()` → `parent::createApplication()`)
  instead of an obsolete “rename your createApplication body / re-require
  bootstrap/app.php” path; hermeticity failures name the isolate escape hatch.

## 0.7.0 - 2026-08-05

### Changed

- **Architecture cleanup (pass 4)** — host-facing surface unchanged. Internals:
  `Db\WorkerRuntime` for per-worker CoW clone + mysqld lifecycle;
  `Db\SnapshotBuildRunner` for the migrate/seed build subprocess;
  `Timing\EventTelemetry` for pure file/seconds helpers so
  `ExtensionRegistrar` no longer depends on the PHPUnit Extension entry;
  `Warm\WarmBootProbes` for opt-in diagnostic hooks on warm boot. Remaining
  package-private types marked `@internal` (CLI, Support FS helpers, shard
  discovery, snapshot plumbing). Prefer the public symbols table in
  `docs/configuration.md` / README over reflecting `@internal` class names.

## 0.6.0 - 2026-08-05

### Changed

- **Architecture cleanup (pass 3)** — host-facing surface unchanged. Internals:
  `Support\ProcessProbe` + `Db\DeadWorkerSweep` for orphan worker reaping;
  `Warm\SandboxBuilder` for per-test clone assembly; `Timing\ExtensionRegistrar`
  owns PHPUnit subscriber wiring so `TimingExtension` is bootstrap-only;
  `TimingCollector` duration DRY; pure `Shard\ShardDiscovery` for shard file
  list + timing-key root. Prefer documented public symbols over reflecting
  `@internal` class names.

- **Architecture cleanup (pass 2)** — host-facing surface unchanged. Internals:
  `FileLock::withLockOr` for soft-open timings reads; pure `Timing\ShardTotals`
  for shard root-mismatch policy; `Timing\PendingBatches` owns pending/
  scan+fold so `TimingStore` is lifecycle-only. Prefer documented public symbols
  over reflecting `@internal` class names.

## 0.5.0 - 2026-08-04

### Changed

- **Architecture cleanup (warm split / pure timing core)** — host-facing
  surface unchanged; package internals reorganized and marked `@internal`
  (`WarmSession`, `BootSnapshot`, `DefaultResetSteps`, `ObjectAccess`,
  `TimingsMerge`). Prefer the public symbols table in `docs/configuration.md`
  / README over reflecting internal class names.

### Removed

- **`TimingStore::aggregate()`** — pure per-file totals math moved to
  `Timing\TimingsMerge::aggregate()` (internal). Hosts and tooling should use
  `TimingStore::fileTotals()` (still public; delegates to the pure core) or
  `TimingStore::load()` for the raw test map. Direct `TimingStore::aggregate()`
  call sites break.
- **`RawPHP\Warp\Db\Dirs`** — BC class alias removed. The helper lives only at
  `RawPHP\Warp\Support\Dirs` and was never a documented public API; update any
  out-of-tree `use RawPHP\Warp\Db\Dirs` imports.

## 0.4.0 - 2026-07-29

### Fixed

- **WARP_DB worker datadir teardown races** (`Dirs::delete` + recycle/shutdown):
  under parallel Pest with `WARP_MODE` + `WARP_DB`, InnoDB temp files
  (`#ib_redo*_tmp` and similar) could disappear or reappear mid-walk during
  worker datadir cleanup, so bare `unlink`/`rmdir` in `Dirs.php` became
  Laravel testing `ErrorException`s on otherwise green bystander tests.
  `Dirs::delete` is now race-safe (ENOENT ignored mid-walk; bounded retry on
  "directory not empty"; non-ENOENT failures still surface). After
  `mysqld` stop in `recycle()`/`shutdown()`, a short settle runs before
  datadir delete so the tree is quieter before cleanup.

### Changed

- **Release process** is now scripted: `scripts/release.sh` (and
  `composer release` / `composer release:dry`) runs CHANGELOG + quality gates,
  creates an annotated semver tag, and pushes **tag only** for Packagist.
  See `docs/RELEASES.md` and the project `/release` skill.

## 0.3.2 - 2026-07-11

### Changed

- **`warp shard` root-mismatch policy** (`ShardCommand`): when the recorded
  timings `root` differs from the shard-time canonical root but the recorded
  **relative** keys still match discovered files, warp now **uses the timings**
  (emitting a `timings root differs … using them` warning) instead of hard-
  failing with exit 2. A differing absolute root is metadata only — relative
  keys that match are portable — so this unblocks the legitimate committed/
  shared-baseline workflow: a `.warp/timings` artifact recorded on one machine
  (e.g. `/Users/…`) and sharded on a differently-rooted clone or CI runner
  (e.g. `/home/runner/…`). The prior behaviour treated this as a "real
  misconfiguration" and failed every shard. The "no recorded key matches"
  path still degrades to count-balanced (unchanged).

### Added

- **`WARP_STRICT_ROOT`** env opt-in: set to any non-empty value (other than
  `0`) to restore the old fail-loudly behaviour — a stored/canonical root
  mismatch becomes a hard error (exit 2) even when relative keys still match.

## 0.3.1 - 2026-07-11

### Fixed

- **Throwaway `mysqld` connection exhaustion** (`WARP_DB`): the per-worker
  snapshot `mysqld` booted with `--no-defaults` and no `--max_connections`, so
  it fell back to MySQL's stock 151 default. Under warm-worker mode a single
  worker process stays alive across a whole suite and exhausted that ceiling
  with `SQLSTATE[08004] [1040] Too many connections`. Raised to `1000` for the
  ephemeral, durability-off test instance. Runtime start flag only — the golden
  snapshot datadir and `SnapshotKey` are unchanged.

## 0.3.0 - 2026-07-10

### Added

- **S3 — per-test timing capture + duration-balanced CI sharding**: a PHPUnit
  extension (`RawPHP\Warp\Timing\TimingExtension`, engaged via `WARP_TIMINGS=1`)
  records every test's duration with file attribution into a portable
  `.warp/timings` artifact; the new `warp` CLI packs CI shards to equal
  duration via deterministic LPT (`warp shard <k>/<n>`), collapsing
  count-based shard spread to the mean. `warp timings` prints artifact stats.
- `WarpMode::timingsEnabled()`, `WARP_TIMINGS_DIR` env override, `bin/warp`
  composer binary.
- `bench/shard-spread.sh` — S3 gate harness (count-based vs duration-balanced
  spread report from recorded timings).

### Changed

- `warp shard` now exits 2 when discovery finds zero test files, keeping that
  error distinct from exit 3 legitimately empty shards.

## 0.2.0 - 2026-07-08

### Added

- **S2 — golden-snapshot DB provisioning** (`WARP_DB=1`): per-worker copy-on-write
  clones of a content-addressed golden MySQL datadir, served by throwaway `mysqld`
  instances on private unix sockets. Replaces the ~14.4s per-worker migrate/seed
  fixed cost with a ~2s clone+boot; parallel-safe by construction.
- `WarpMode::databaseEnabled()`, `SnapshotDatabaseManager` (`apply`/`recycle`/`shutdown`),
  `warpRecycleDatabase()` test helper, `warp.db.*` config surface,
  `WARP_DB_MYSQLD` / `WARP_DB_SNAPSHOT_DIR` / `WARP_DB_RUNTIME_DIR` env overrides.
- `bench/db-provision.sh` — S2 gate harness (fixed-cost delta + 4-way multi-mysqld PoC).

## 0.1.0 - 2026-07-05

First public release.

- **Breaking (pre-release):** vendor-prefixed the PHP namespace root from bare `Warp\` to `RawPHP\Warp\` (and `Warp\Tests\` → `RawPHP\Warp\Tests\`) to match PSR-4 convention and avoid collisions ahead of public release. Update all `use Warp\…` imports to `use RawPHP\Warp\…`. The Composer package name `rawphp/warp` and the `WarpMode` class / `WARP_MODE` env var are unchanged.
- **Breaking (pre-release):** renamed the warm-mode env switch `WARP_WARM=1` → `WARP_MODE`, now accepting `1`, `on`, or `true` as engaged. Clean break — the legacy `WARP_WARM` variable is no longer read.
- S1 warm-worker PoC: warm application factory, reset manifest, hermeticity sentinel, `InteractsWithWarmApplication` trait, benchmark + parity harness.
- S1 gate: PASSED — Gate A 97.4× framework-tax reduction (53.57ms → 0.55ms), Gate B PARITY OK on 1,372 tests; see docs/reports/2026-07-04-s1-gate.md.
