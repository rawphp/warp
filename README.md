# Warp

**A warm-worker test engine for Laravel + Pest.**

Warp boots your Laravel application **once per PHP process** and hands each test a
sandboxed shallow clone of it, instead of paying the full framework bootstrap
(~50 ms) on every single test. Classic mode stays the default; warm mode is opt-in
per run via `WARP_MODE=1` and is designed to produce **byte-identical outcomes** to
classic mode.

**Host-app path:** [Install](#installation) · [Wire the trait](#usage) · [Run warm](#2-run-the-suite-warm) · [Getting started](docs/getting-started.md)

## Scope (product boundary)

Warp is a **test-acceleration stack for Laravel + Pest**, not a general test
framework or CI platform. The package stops at the three surfaces already shipped.
New work should deepen these jobs — not add adjacent products under the same name.

### Warp is

| Surface | Job | How you opt in |
|---------|-----|----------------|
| **Warm engine** | Boot Laravel once per PHP process; hand each test a sandbox; fail loud on shared-state leaks; keep classic mode as the default and parity as the bar | `WARP_MODE=1` + `InteractsWithWarmApplication` |
| **Snapshot DB** | Golden MySQL datadir + per-worker copy-on-write clones so parallel workers skip migrate/seed fixed cost | `WARP_DB=1` (optional; MySQL 8) |
| **Timings + duration shards** | Record per-test durations and pack CI shards by time instead of file count | `WARP_TIMINGS=1`, `TimingExtension`, `bin/warp` (`merge` / `shard` / `timings`) |

Hard invariants (do not trade these away):

- **Classic default** — with Warp flags unset, host suite behaviour is unchanged.
- **Parity first** — warm mode aims for byte-identical outcomes to classic; speed is the benefit, not a licence to diverge.
- **Opt-in stages** — warm, snapshot DB, and timings are independent switches; none is mandatory to install the package.
- **Host owns the app** — Illuminate comes from the consuming app (or Testbench in Warp’s own suite); Warp is not a mini-framework.

### Warp is not

These belong elsewhere (another package, the host app, Pest/PHPUnit, or CI vendor tooling). Do **not** grow them into this repository without an explicit product decision to split packages:

- A **Pest or PHPUnit replacement** — Warp plugs into them; it does not reimplement runners, assertions, or the DSL.
- A **general parallel test runner** — use Pest/`paratest`; Warp warms and provisions *inside* those workers.
- A **full test orchestrator / daemon** — no long-lived `warp test` scheduler, worker pool manager, or job queue.
- **Result / test-impact cache** — no content-addressed skip of tests from coverage maps, local memoization of pass/fail, or remote shared result cache.
- **Change-based test selection** — no git-diff → “run only these tests” engine.
- **Flake quarantine / flake ledger product** — isolation and hermeticity stay; auto-rerun policies and quarantine lanes do not.
- **Generic MySQL or container ops** — snapshot DB exists only to make *Laravel test workers* cheap and isolated, not as a DBaaS or docker-compose substitute.
- **App-specific test helpers** — domain factories, fakes, and suite conventions stay in the host app; Warp exposes reset/extension points instead.
- **Cross-framework support** — Laravel + Pest (and PHPUnit extension points Pest already uses). Not Symfony, not plain PHPUnit apps as a first-class product line.

Internal design notes may sketch later stages (see [`docs/specs/`](docs/specs/)). **Sketches are not the product boundary.** Until something is listed under **Warp is** above (and shipped behind an opt-in flag), it is out of scope for this package.

## Measured results

Measured on YardPilot's `tests/Feature/Quotes` suite (1,372 DB-backed tests):

| Gate | Result |
|------|--------|
| **A — per-test framework tax** | classic **53.57 ms/test** → warm **0.55 ms/test** (**97.4× reduction**) |
| **B — outcome parity** | `PARITY OK` — all 1,372 tests byte-identical classic vs warm; full suite **2.8× faster** warm |

Measured on a large suite (18,921 tests, 12 parallel processes):

| Metric | Classic | Warm |
|--------|---------|------|
| **Duration** | 802.08s | 314.23s |
| **Failures** | 1 (timing assertion, run too slow) | 0 |
| **Assertions** | 54,024 | 54,276 |

**2.55× speedup, 60.8% reduction, 487.9s saved per run.** The classic run's single failure was a
timing assertion that blew out under the slower run — warm mode's run had zero failures, which
illustrates a secondary benefit: warm mode **eliminates timing-based test flakiness caused by slow
cold-boot runs**.

See [`docs/reports/2026-07-04-s1-gate.md`](docs/reports/2026-07-04-s1-gate.md) for the full gate report
and [`docs/specs/2026-07-04-warp-test-engine-design.md`](docs/specs/2026-07-04-warp-test-engine-design.md) for the design.

---

## Requirements

- PHP **8.4+**
- Laravel **13**, Pest **4** (provided by the consuming app — Warp itself requires only `php`)

Warp's `composer.json` requires **only `php`**; every Illuminate class comes from the app
that installs it (or from `orchestra/testbench` in Warp's own suite). This guarantees zero
version conflicts when path-installed into a host app.

## Installation

```bash
composer require --dev rawphp/warp
```

## User documentation

Task-based guides for install, concepts, commands, configuration, and troubleshooting:

- **[docs/README.md](docs/README.md)** — documentation index
- [Getting started](docs/getting-started.md) — trait wiring, classic then warm
- [Concepts](docs/concepts.md) — classic vs warm, sandbox, resets, parity
- [Usage and commands](docs/usage.md) — Pest, env flags, `bin/warp`, CI sharding
- [Configuration](docs/configuration.md) — ResetManifest, `warp.db.*`, timings
- [Troubleshooting](docs/troubleshooting.md) — symptom → cause → fix

Design specs and gate reports remain under [`docs/specs/`](docs/specs/) and [`docs/reports/`](docs/reports/).

## Usage

### 1. Add the trait to your base `TestCase`

Current Laravel already implements `createApplication()` on
`Illuminate\Foundation\Testing\TestCase`. Warp’s trait overrides that method and
needs a cold-boot hook: implement `createClassicApplication()` by delegating to the
parent (the usual path for an empty host `TestCase`):

```php
namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RawPHP\Warp\Concerns\InteractsWithWarmApplication;

abstract class TestCase extends BaseTestCase
{
    use InteractsWithWarmApplication;

    /** Cold boot — same path Laravel uses without Warp. */
    protected function createClassicApplication(): Application
    {
        return parent::createApplication();
    }
}
```

That's the whole integration. With `WARP_MODE` unset, the trait calls
`createClassicApplication()` every time (classic behaviour). If you still ship a
custom `createApplication()` on the class, move that body into
`createClassicApplication()` instead of keeping both (see
[Getting started](docs/getting-started.md)).

### 2. Run the suite warm

```bash
# Classic (default, unchanged):
./vendor/bin/pest

# Warm mode — boot once, sandbox each test:
WARP_MODE=1 ./vendor/bin/pest
```

With Pest's `--parallel`, every paratest worker becomes warm automatically.

### 3. Customise the reset manifest (when needed)

A shallow `clone` of the application shares boot-resolved singletons between sandboxes. The
`ResetManifest` handles them declaratively; `ResetManifest::default()` covers Laravel's own
stateful services. Override `warpResetManifest()` to add app-specific ones:

```php
use RawPHP\Warp\ResetManifest;
use Spatie\Permission\PermissionRegistrar;

protected function warpResetManifest(): ResetManifest
{
    return ResetManifest::default()
        // Spatie's registrar caches permissions per instance — re-resolve fresh per test.
        ->forget(PermissionRegistrar::class);
}
```

`ResetManifest` primitives:

| Method | Purpose |
|--------|---------|
| `forget(string ...$ids)` | Drop a stateful leaf service so the sandbox re-resolves it fresh (e.g. `cache`, `session`, `view`). |
| `repoint(string $id, string $property)` | Rewrite a shared singleton's back-reference (`$container`/`$app`) to the sandbox without replacing the object (e.g. `router`, `events`, `db`). |
| `flush(string $id, string $method)` | Call a public reset method on a per-test service (e.g. `auth` → `forgetGuards`). |
| `add(Closure $step)` | A custom `fn ($sandbox, $base) => …` step for anything the primitives don't cover. |

### 4. Escape hatch — force a classic boot

Some tests genuinely can't share a warm base. Opt them out and Warp gives them a fresh cold
boot (and skips the hermeticity check):

```php
use RawPHP\Warp\Attributes\Isolated;

#[Isolated]
final class NeedsAFreshAppTest extends TestCase { /* … */ }
```

or per-test with a Pest group:

```php
it('needs isolation', function () {
    // …
})->group('warp-isolated');
```

## Snapshot DB provisioning (S2)

`WARP_DB=1` replaces the per-worker `migrate:fresh`/schema-load fixed cost with an
instant copy-on-write clone of a **golden datadir** — a fully migrated MySQL data
directory built once per schema change and cached under `.warp/snapshots/` (add
`.warp/` to your app's `.gitignore`). Each worker gets its own throwaway `mysqld`
on a private unix socket, so parallel workers can't collide by construction. Where
unix sockets are blocked, each gets a loopback port of its own instead (see
[TCP mode](#tcp-mode)).

```bash
# Warm workers + snapshot DB:
WARP_MODE=1 WARP_DB=1 ./vendor/bin/pest --parallel
```

Requirements: MySQL 8 binaries on the machine (`mysqld` + `mysqladmin`; Homebrew,
apt, or point `WARP_DB_MYSQLD` at one) and a `mysql`-driver test connection.
Per-test isolation is unchanged — `RefreshDatabase` transaction-wraps as before;
the golden snapshot just makes its migrate step a no-op.

**Host wiring (required):** the golden build runs as a subprocess with
`DB_CONNECTION`, `DB_SOCKET`, `DB_DATABASE`, `DB_USERNAME`, and `DB_PASSWORD`
injected into its env, pointed at the golden build `mysqld`. Other parent
`DB_*` values (for example `DB_HOST` / `DB_PORT`) are inherited unless
overridden in `warp.db.build_env`. In [TCP mode](#tcp-mode) `DB_HOST` and
`DB_PORT` are injected too, and `DB_SOCKET`, `DB_URL` and `DATABASE_URL` are
empty. Your test connection config must read these env vars:

```php
// config/database.php — the connection named by config('warp.db.connection')
'mysql' => [
    // ...
    'host' => env('DB_HOST', '127.0.0.1'), // TCP mode, with the port
    'port' => env('DB_PORT', '3306'),
    'unix_socket' => env('DB_SOCKET', ''),
],
```

Without `unix_socket`, the build subprocess falls back to whatever socket your driver
defaults to instead of the per-worker one warp provisioned — this can silently
target the wrong database in a single process, and fails outright
(`SQLSTATE[HY000] [2002] No such file or directory`) under `--parallel`.

<a id="tcp-mode"></a>
**TCP mode:** some sandboxes (Claude Code's on Linux, for one) let no program
create a unix socket and keep `/tmp` read-only. Warp notices the first and runs
every `mysqld` on `127.0.0.1` with a free port of its own and no unix socket.
Its runtime files then default to `.warp/run` inside the app, which git ignores
with the rest of `.warp/`. Two environment variables control this:

| Variable | Effect |
|----------|--------|
| `WARP_DB_TCP` | `1` = always TCP, `0` = always the unix socket. Unset: TCP only when creating a unix socket fails |
| `WARP_DB_SLOTS_DIR` | Overrides `warp.db.slots_dir`, in both modes. In TCP mode the slots default to a folder in the runtime dir, so `max_servers` counts per checkout; point every checkout at one directory to share the budget |

**Where AppArmor confines `/usr/sbin/mysqld`** (Ubuntu's MySQL package installs
such a profile), TCP mode alone is not enough inside Claude Code's sandbox:
AppArmor refuses every signal Warp sends to `mysqld`, so Warp cannot stop it and
the run fails. Point `WARP_DB_MYSQLD` at a copy outside `/usr/sbin`, with its
plugins and messages beside it. Once per checkout, from the app's root:

```bash
dir="$PWD/.warp/mysql"
mkdir -p "$dir/bin" "$dir/lib/mysql" "$dir/share"
cp /usr/sbin/mysqld "$dir/bin/"
cp -r /usr/lib/mysql/plugin "$dir/lib/mysql/"
cp -r /usr/share/mysql "$dir/share/"

WARP_DB=1 WARP_DB_MYSQLD="$dir/bin/mysqld" ./vendor/bin/pest --parallel
```

Copy it again after a MySQL upgrade.

**In TCP mode the build only migrates Warp's own server.** Warp first boots the
app as the build would and reads the connection. If a `url`, a
`read` / `write` / `direct` entry, a hard-coded host, a cached config or another
default connection (an sqlite file included) leads anywhere but Warp's `mysqld`,
the run stops with an error and nothing is migrated
([what to do](docs/troubleshooting.md#build-target)). On a unix socket there is no
such check: the build must use a connection that takes `unix_socket` from
`DB_SOCKET`, or `migrate --force` changes whatever server or file it does use.

The throwaway `mysqld` has a `root` user without a password. In both modes any
user on the same machine can connect to it while the tests run, so keep real
data out of it.

Optional config, all under `config('warp.db')`:

| Key | Default | Purpose |
|-----|---------|---------|
| `connection` | `database.default` | Which connection to rewire (must be `mysql` driver) |
| `database` | the connection's `database` | Schema name baked into the snapshot |
| `hash_paths` | `database/migrations`, `database/seeders` | Files whose content keys the snapshot |
| `build_command` | `php artisan migrate --force` | Command that builds the schema (swap in `--seed` for a fixture universe) |
| `build_env` | `[]` | Extra env for the build command (wins over the injected `DB_*` vars) |
| `snapshot_dir` | `.warp/snapshots` | Golden snapshot cache (env: `WARP_DB_SNAPSHOT_DIR`) |
| `runtime_dir` | `/tmp/warp-db`; `.warp/run` in TCP mode | Clone + socket dir — keep it short, sockets live here (env: `WARP_DB_RUNTIME_DIR`) |
| `mysqld` | auto-discovered | Path to `mysqld` (env: `WARP_DB_MYSQLD`) |
| `max_servers` | one per CPU core | Worker mysqlds allowed at once across the machine (per checkout in TCP mode unless `WARP_DB_SLOTS_DIR` is shared); extra workers wait for a slot. `0` = no limit; the default is also no limit if `fidry/cpu-core-counter` (installed with Pest's parallel runner) is missing or can't count (env: `WARP_DB_MAX_SERVERS`) |
| `slots_dir` | `/tmp/warp-db-slots`; `slots` in the runtime dir in TCP mode | Lock files for `max_servers`; every checkout must share it for the limit to hold across the machine (env: `WARP_DB_SLOTS_DIR`) |

Tests that must **commit** (DDL, multi-connection assertions) can call
`$this->warpRecycleDatabase()` for a fresh committed state via a sub-second
re-clone from golden.

## Timing capture + duration-balanced CI sharding (S3)

At 100k tests, count-based CI sharding leaves minutes on the table: shards get
equal file counts but wildly unequal durations, and the run is as slow as the
unluckiest shard. Warp records real per-test durations and packs shards to
equal **time** instead — shard spread collapses to the mean.

### 1. Register the timing extension (one-time)

```xml
<!-- phpunit.xml -->
<extensions>
    <bootstrap class="RawPHP\Warp\Timing\TimingExtension"/>
</extensions>
```

The extension is a no-op unless `WARP_TIMINGS` is set — with it unset,
behaviour is byte-identical to before.

### 2. Record timings on full runs

```bash
WARP_TIMINGS=1 ./vendor/bin/pest --parallel
./vendor/bin/warp merge
```

Every test's duration lands in `.warp/timings/` (override with
`WARP_TIMINGS_DIR`), keyed per test with file attribution. Parallel workers
write lock-free pending batches; `warp merge` is the explicit compaction step
that folds them into `timings.json`. Run it once after recording, before
persisting `.warp/timings/` as a CI artifact/cache, and refresh that artifact
on scheduled full runs. Record on **full** runs so every file gets measured
weight. Method `--filter` runs **upsert only** (sibling test ids are retained):
a file’s prior entries are superseded only when that file finished completely
— every enumerated test terminated in that process.

**Canonical root.** Timing keys are anchored to the directory of the
`phpunit.xml` actually used (its `--configuration` value, or the auto-discovered
config), not to the working directory the run was launched from. This is the
same root `warp shard` resolves discovered files against, so recording with
`pest -c sub/phpunit.xml` from a parent directory and sharding with
`warp shard N/M --configuration=sub/phpunit.xml` from that same parent produce
intersecting keys. Only pure CLI-path runs with no XML config fall back to the
current directory. The canonical root is stamped (absolute, `realpath`'d) into
`timings.json` and every pending batch, and `warp shard` fails loudly (non-zero
exit, naming both roots) rather than silently degrading if the artifact's root
does not match the shard-time root.

`warp shard` and `warp timings` are read-only: they overlay pending batches in
memory and do not rewrite the artifact, so read-only CI artifact restores are
supported. `WARP_TIMINGS_DIR` is honored by every timing subcommand
(`merge`, `shard`, and `timings`); pass `--timings-dir=DIR` when a command
needs an explicit override. Inspect any time with:

```bash
./vendor/bin/warp timings
```

### 3. Shard CI by duration

```bash
# shard 3 of 8 - prints this shard's test files, one per line:
./vendor/bin/warp shard 3/8
```

With no path arguments, `warp shard` discovers tests from `phpunit.xml` or
`phpunit.xml.dist` testsuites, including configured directories, files,
suffixes, prefixes, and excludes. Use `--configuration=path/to/phpunit.xml`
to point at a non-default config. If no PHPUnit config exists, Warp falls back
to `tests/` discovery with the `Test.php` suffix; pass paths explicitly or use
`--suffix=` to change that fallback.

`warp shard` weighs each discovered file by recorded duration (unmeasured
files get the average) and LPT-packs them into equal-duration bins. Timing keys
are paths relative to the canonical root — the `phpunit.xml` directory (see
[Record timings](#2-record-timings-on-full-runs)) — so `tests`, `./tests`, and
absolute paths inside the config root resolve to the same shard plan. The
printed shard paths are relative to that same root, so they are directly
runnable by PHPUnit/Pest when you invoke it from the same working directory with
the same `--configuration` value you passed to `warp shard`. All CI nodes for a
run must use the same Warp version: mixed versions across the canonical-key
format change can compute divergent plans. Restore the **same** timings artifact
on every shard of a run; if its stamped root does not match the shard-time root
(for example, a `--configuration` pointing at a different config directory than
the one recorded against), `warp shard` exits non-zero and names both roots
instead of silently falling back to count-balanced.

With no timings recorded it degrades gracefully to count-balanced sharding
(warning on stderr; stdout stays clean for `$( )` consumption). Shard exit
codes are:

| Exit | Meaning | CI recipe consequence |
|------|---------|-----------------------|
| 0 | Shard has files; stdout is the newline-delimited file list. | Run Pest with `FILES`. |
| 2 | Usage, discovery, timings, zero discovered test files, or other shard error. | Fail the job with the same code. |
| 3 | Empty shard (more shards than files). | Skip cleanly; do not run Pest with an empty file list. |

Use an exit-code-aware guard under `sh -e`; this exact contract is exercised by
Warp's integration suite:

```bash
set +e
FILES=$(./vendor/bin/warp shard "${CI_NODE_INDEX}/${CI_NODE_TOTAL}")
rc=$?
set -e

if [ "$rc" -eq 3 ]; then
    echo "[warp] shard is empty; skipping pest"
    exit 0
fi

if [ "$rc" -ne 0 ]; then
    exit "$rc"
fi

./vendor/bin/pest $FILES
```

Pre-UR-011 timing artifacts are a clean break: delete old `.warp/timings/`
contents, record a fresh full run, run `warp merge`, and persist the new
artifact.

## How it works

- **`WarmApplicationFactory`** boots the base app once per process and hands each test a
  shallow `clone` with fresh container/config anchors. The container's `bindings`/`instances`
  arrays are copied by value, so anything a test binds or resolves dies with its sandbox.
  Boot-resolved singletons shared by reference are handled by the manifest. The base's `db`
  manager is shared across sandboxes, keeping `RefreshDatabase`'s migrate-once + per-test
  transaction model intact.
- **`ResetManifest`** — the data-driven reset applied to every sandbox.
- **`HermeticitySentinel`** fingerprints env vars, the base config hash, and a static-probe
  registry after every test. If a test leaks shared state, the sentinel **fails that test**
  with attribution:

  ```
  [warp] hermeticity violation — this test leaked shared state: …. Fix the leak, or mark #[Isolated] / group("warp-isolated") if the test must change process state.
  ```

  A leak that corrupts the base scraps it, so the next test reboots pristine. This is the
  correctness backstop that lets warm mode stay honest.

## Public API

| Symbol | Description |
|--------|-------------|
| `RawPHP\Warp\Concerns\InteractsWithWarmApplication` | The trait host `TestCase`s use. |
| `RawPHP\Warp\WarpMode::enabled(): bool` | `true` when `WARP_MODE` is `1`, `on`, or `true`. |
| `RawPHP\Warp\Attributes\Isolated` | Class attribute forcing a classic boot. |
| `RawPHP\Warp\ResetManifest` | `default()` / `forget()` / `repoint()` / `flush()` / `add()`. |
| `RawPHP\Warp\WarmApplicationFactory` | `sandbox()` / `base()` / `bootCount()` / `checkHermeticity()` / `scrap()`. |
| `RawPHP\Warp\Sentinel\HermeticitySentinel` | Post-test leak detector. |
| `RawPHP\Warp\WarpMode::databaseEnabled(): bool` | `true` when `WARP_DB` is `1`, `on`, or `true`. |
| `RawPHP\Warp\Db\SnapshotDatabaseManager` | `apply()` / `recycle()` / `shutdown()` — per-worker snapshot DB provisioning. |
| `RawPHP\Warp\WarpMode::timingsEnabled(): bool` | `true` when `WARP_TIMINGS` is `1`, `on`, or `true`. |
| `RawPHP\Warp\Timing\TimingExtension` | PHPUnit extension recording per-test durations (register in `phpunit.xml`). |
| `RawPHP\Warp\Timing\TimingStore` | `load()` / `fileTotals()` — the portable timings artifact I/O shell. |
| `RawPHP\Warp\Shard\DurationBalancedSharder` | `assign()` — deterministic LPT shard packing. |
| `bin/warp` | `warp merge` / `warp shard <k>/<n>` / `warp timings` CLI. |

## Benchmarks

The gate harness lives under `bench/`:

```bash
# Gate A — per-test framework tax (classic vs warm marginal ms/test):
bench/warm-tax.sh /path/to/your/app

# Gate B — outcome parity on a suite (classic vs warm junit diff):
bench/parity.sh /path/to/your/app tests/Feature/YourSuite

# Gate S2 — DB provisioning fixed cost (classic migrate vs snapshot clone):
bench/db-provision.sh /path/to/your/app

# Gate S3 — shard spread: count-based vs duration-balanced (record + report):
bench/shard-spread.sh /path/to/your/app 8
```

## Development

```bash
composer install
./vendor/bin/pest        # package suite (Unit classic + Feature warm)
```

## Status

The warm-worker model is proven on real Laravel suites, from a few thousand tests up to
large parallel runs. See the [gate report](docs/reports/2026-07-04-s1-gate.md) for full
methodology and results.
