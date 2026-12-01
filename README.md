# OpenDXP Testkit

Runs the tests and static checks of an OpenDXP bundle, of OpenDXP core or of an OpenDXP project on
your machine.

A test suite needs an installed OpenDXP application, a database and a compiled container. The
testkit builds that application in a slot of its own and runs Pest or the static checks there. Your
checkout stays as it is. Nothing is installed into it and nothing is written back.

The README of [open-dxp/test-foundation](https://github.com/open-dxp/test-foundation) describes how
you set up a package for tests.

## Requirements

- Docker and [DDEV](https://ddev.com)
- git, rsync and bash
- Node.js, only for the MCP server

## Getting started

```bash
git clone https://github.com/open-dxp/docker-testkit
cd docker-testkit
ddev start
```

Then run the tests of a checkout:

```bash
/path/to/docker-testkit/testkit test /path/to/your/bundle
```

The target is always the whole git repository, wherever inside it you start. Without a path, the
testkit takes the current directory. To call it as `testkit` from anywhere, link
it into your PATH:

```bash
ln -s /path/to/docker-testkit/testkit ~/.local/bin/testkit
```

If you prefer not to change your PATH, an alias does the same:

1. Open `~/.bashrc` or `~/.zshrc`.
2. Add `alias testkit=/path/to/docker-testkit/testkit`.
3. Open a new terminal.

Inside the testkit directory, `ddev test`, `ddev analyse`, `ddev release` and `ddev slots` work as well. They need a path.

## Versions

The testkit is not a Composer package. The branch `2.x` is the current version. It installs the test
foundation in the version the package requires.

## Commands

```
testkit test    [path] [--php 8.3] [--db mariadb] [--fresh] [--artifacts] [pest options and test paths]
testkit analyse [path] [lint|phpstan|deptrac|phparkitect] [--baseline] [--php 8.3] [--db mariadb]
testkit serve   [path] [--php 8.3] [--db mariadb] [--fresh]
testkit e2e     [path] [--frontend path] [--php 8.3] [--db mariadb] [--fresh] [playwright options]
testkit record  [path] <directory> [--output dir] [--rehearse] [--fresh]
testkit status
testkit release [path | --all]
testkit artifacts [path] [run]
```

Everything the testkit does not know goes to Pest as it stands:

```bash
testkit test tests/Feature/Area/ImageTest.php
testkit test --filter=Headline
testkit test --exclude-group=browser
```

A path counts as the target only when it is a checkout, with a `composer.json` or a `.git`.

`analyse` runs every check the package configures. Name one check to run only that one.

`analyse --baseline` writes the PHPStan baseline beside the package's `phpstan.neon` into your
checkout. It is the only command that writes into a checkout.

`--fresh` builds the slot again from nothing. Use it when a dependency was released and you want it.

The testkit hands `FOUNDRY_FAKER_SEED` from your shell to the run:

```bash
FOUNDRY_FAKER_SEED=819793 testkit test --filter=Headline
```

## Artifacts

A run keeps nothing by default. With `--artifacts`, the testkit keeps what the run leaves behind,
like the artifacts of a CI run:

- the result of Pest as JUnit XML
- the files the tests wrote to the directory in `$TESTKIT_ARTIFACTS`
- when the run happened, its PHP version and database, and the commit of the checkout and of every
  linked package, marked `+changes` where a checkout had uncommitted changes

```bash
testkit test --artifacts tests/Feature/Checkout
testkit artifacts
testkit artifacts 20261201-100847-php8.4-mysql
```

`testkit artifacts` lists the kept runs of a checkout, newest first. Name a run to see its result,
its failed tests, its commits and its files. The files lie below `data/artifacts/` in the testkit,
which git ignores and which outlives every slot.

A test that wants to keep a file of its own, such as a report, writes it to `$TESTKIT_ARTIFACTS`.
The directory is empty at the start of every run. Without `--artifacts` the variable is not set,
so such a test needs a place to write to instead.

`$TESTKIT_PREVIOUS_ARTIFACTS` is set in every test run. It is the directory of the runs kept for the
checkout, one directory per run, so a test can compare with a file an earlier run kept.

The testkit keeps the newest 3 runs of each command, the same Pest arguments on the same PHP version
and database, and removes older ones as it keeps a new one. `artifacts.store` in `testkit.yaml` decides
where they are kept. `local`, the default, keeps them in `data/artifacts`. A run of another command never pushes one
out. `testkit status` shows how many runs are kept and how much space they take.

## In a browser

`serve` resets the slot database, loads the test stories and serves the slot over https, e.g.
`https://slot-2.testkit.ddev.site`. `slot-2-api.testkit.ddev.site` is an alias for apps that serve
their API on a separate host. The slot stays up until it runs again or the testkit restarts.

`e2e` serves the slot and runs a frontend's Playwright suite against it. The frontend is
`frontend/app` in the project, or the checkout `--frontend` points to. The testkit installs its
packages and browser and runs `npx playwright test`. The suite starts the frontend itself via
`webServer` in `playwright.config.ts`. Test results are copied back into the frontend checkout.

| Variable | Value |
|---|---|
| `API_BASE_URI` | `https://slot-2-api.testkit.ddev.site` |
| `E2E_BASE_URL` | `https://slot-2-web.testkit.ddev.site`, proxied to the frontend |
| `E2E_PORT` | frontend port, `3002` for slot 2 |
| `NEXT_DIST_DIR` | `.next-e2e`, separate from the dev build |
| `MAILPIT_API` | Mailpit API of the container, which receives the backend's mails |

The backend gets `E2E_HOST`, the frontend host, for stories that create a site.

Each slot runs its own PHP version, also when the web server runs another one.

The default `memory: 4g` in `.ddev/testkit.yaml` covers tests and static checks. Frontend builds
need more: a Next.js 16 production build took 4.3 to 5 GB. Set at least `6g` for `e2e`, better
`8g`, since all slots share the container's memory. Run `ddev restart` afterwards. `e2e` reports
when the kernel kills a process for lack of memory.

## Recording

`record` serves the slot, starts its message workers and lets Playwright play the scenes in
`<directory>/scenes.js` in the admin. It writes `raw.mp4` at 1920x1080 and `marks.json`, the
second of each mark in the video.

```js
module.exports = {
    user: 'editor',
    passwordVariable: 'EDITOR_PASSWORD',
    async play({ page, mark, click, rehearse }) {
        await page.evaluate(() => opendxp.helpers.openElement('/products/bike', 'object'));
        mark('opened');
        await click(page.getByText('Save & Publish'));
    },
};
```

| Argument | Meaning |
|---|---|
| `page` | the Playwright page, signed in as `user` |
| `mark(label)` | notes the current second under `label` in `marks.json` |
| `click(locator)` | moves the visible pointer to the element and clicks it |
| `rehearse` | true with `--rehearse`. The scenes stop short of anything that costs money |

The stories of the checkout create `user`. Its password comes from the variable that
`passwordVariable` names. Declare it under `extra.opendxp-test.environment` and set it in
`.ddev/testkit.yaml`, see [Variables of a project](#variables-of-a-project).

The recording lands in `var/<directory>`. With `--output`, it lands in that folder, and
`<directory>` counts from the folder's parent: `testkit record screencasts/demo --output
screencasts/recordings` writes to `screencasts/recordings/demo`. When a scene fails, `error.png`
shows the page at that moment.

## Variables of a project

A project that runs on DDEV keeps its local variables under `web_environment` in
`.ddev/config.yaml`. The testkit hands them to every command in the slot. A project without DDEV
puts the variables its tests need into a versioned `.env.test`, which Symfony loads during tests.

## Configuration

`.ddev/testkit.dist.yaml` holds the defaults. Put what you want to change into `.ddev/testkit.yaml`,
which is not versioned. Maps are merged key by key, lists are replaced. A change needs
`ddev restart`, which empties every slot.

| Key                 | Meaning                                                                           |
|---------------------|-----------------------------------------------------------------------------------|
| `slots`             | How many runs may happen at the same time. The default is 5.                      |
| `php`               | The PHP versions offered and the default one.                                     |
| `databases`         | The database servers offered and the default one.                                 |
| `registry`          | A composer repository besides packagist, for closed-source packages.              |
| `composer_symlinks` | Packages taken from a checkout on your machine instead of from a registry.        |
| `services`          | Services a suite needs, from the catalogue.                                       |
| `environment`       | Values for the variables the tests of a package declare, such as an API key.      |
| `memory`            | The memory limit of the testkit container. All slots share it. The default is 4g. |
| `cpus`              | The cores the testkit container may use. All slots share them. The default is 4.  |
| `artifacts`         | `kept`: how many runs of each command are kept, 3 by default. `store`: where.     |

### Working on a dependency

`composer_symlinks` maps a package name to a checkout:

```yaml
composer_symlinks:
    open-dxp/test-foundation: /home/you/projects/test-foundation
    open-dxp/opendxp: /home/you/projects/opendxp
```

Every slot that needs such a package links your checkout into `vendor`, and an edit there is live in
the next run. The checkout is mounted read-only. Its `composer.json` has to carry the package name
you give.

A branch has no version a constraint such as `^1.3` would accept. A linked checkout therefore counts
as the major version of its newest tag followed by `.99.99`, for example `1.99.99`.

### Services

The testkit offers `redis` and `opensearch`, with the same images as CI. Each service sets its
variable, as [External services](https://github.com/open-dxp/test-foundation#external-services)
lists:

```yaml
services: [redis, opensearch]
```

On start, each listed service gets a file `.ddev/docker-compose.<service>.yaml`. If you need a
different setting, edit that file. The testkit then leaves it alone. When you remove the service from
the list, the testkit deletes the file unless you edited it.

### Environment variables

A test against an outside service, such as a payment sandbox or a translation API, needs a key. The
package names the variables its tests read in its `composer.json`:

```json
"extra": {
    "opendxp-test": {
        "environment": ["DEEPL_API_KEY"]
    }
}
```

You keep the values under `environment` in `.ddev/testkit.yaml`:

```yaml
environment:
    DEEPL_API_KEY: your-key
```

The testkit hands a value only to the tests of a package that names the variable. The installation
and the static checks never receive it. A variable without a value stays unset, and a test that
needs it skips itself. The testkit never prints a value. A change takes effect on the next run and
needs no `ddev restart`.

## Slots

Each run gets a slot: a directory with its own application and its own database. A slot belongs to
one checkout, one PHP version and one database server, and either to the tests or to the static
checks. The second run of the same combination reuses it and takes seconds.

The static checks have a slot of their own because a test installs the class definitions of its
fixtures for good. In its own slot, the analysis sees only what the installation built, as it does
in CI.

A slot is built again when the `composer.json` of the checkout or of a linked package changes, or
the lock file or class definitions of a project. It is also built again when its saved database is
missing. Everything else is copied into the slot before every run.

When every slot is taken, the slot that was idle longest is built again for the new run. Two runs of
the same combination wait for each other.

After the installation, the testkit saves the database of the slot. Before every test run, it
restores this database when its content differs from the installation. Every run therefore starts
from a fresh installation, as in CI. A write outside the transaction of a test lasts until the run
ends. A run that rolled every test back leaves nothing to restore.

```bash
testkit status
testkit release
testkit release --all
```

`ddev stop` releases every slot. It refuses to stop while a run is in a slot.

## Agents

`mcp-server/` is an MCP server for Claude Code and any other client that speaks MCP. Its tools are
`run_tests`, `run_analysis`, `serve_slot`, `run_e2e`, `release_slots`, `testkit_status` and
`artifacts`. Each takes the path of a checkout. `run_tests` keeps the artifacts of a run with
`artifacts: true`.

```bash
claude mcp add --scope user opendxp-testkit -- node /path/to/docker-testkit/mcp-server/index.js
```

`ddev start` installs the server's dependencies on the first start.
