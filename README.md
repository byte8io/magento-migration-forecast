# Migration Forecast for Magento 2 and Mage-OS

[![CI](https://github.com/byte8io/magento-migration-forecast/actions/workflows/ci.yml/badge.svg)](https://github.com/byte8io/magento-migration-forecast/actions/workflows/ci.yml)
[![Packagist](https://img.shields.io/packagist/v/byte8/module-migration-forecast)](https://packagist.org/packages/byte8/module-migration-forecast)
[![Licence: MIT](https://img.shields.io/badge/licence-MIT-blue.svg)](LICENSE.txt)

Know what `setup:upgrade` will do to your database **before** you run it.

The module adds two commands:

| Command | What it does |
|---|---|
| `bin/magento setup:db:forecast` | Lists every pending schema change, the MySQL algorithm each one will use, whether it blocks writes, and roughly how long it will take on the tables you actually have. Read-only. |
| `bin/magento setup:guarded-upgrade` | Shows the same forecast, then runs the real `setup:upgrade` — only if the forecast is within the limits you set, or you confirm at the prompt. |

Example output (illustrative figures):

```
$ bin/magento setup:db:forecast
+------------------+---------------+-------------------------------+-----------+----------+-----------+--------+--------+
| Table            | Change        | Name                          | Algorithm | Impact   | Rows      | Data   | Est.   |
+------------------+---------------+-------------------------------+-----------+----------+-----------+--------+--------+
| sales_order_item | modify column | sku                           | COPY      | blocking | 2,100,000 | 600 MB | ~41s   |
| sales_order_item | add column    | fixture_note                  | INSTANT   | instant  | 2,100,000 | -      | -      |
| sales_order_item | add index     | SALES_ORDER_ITEM_FIXTURE_NOTE | INPLACE   | online   | 2,100,000 | -      | merged |
| sales_order_grid | add column    | fixture_tag                   | COPY      | blocking | 1,400,000 | 400 MB | ~27s   |
+------------------+---------------+-------------------------------+-----------+----------+-----------+--------+--------+
  merged: done by the same ALTER TABLE that rewrites the table; no time of its own.
  sales_order_item sku: Changed: length.
  sales_order_grid fixture_tag: INSTANT is unavailable on tables with a FULLTEXT index. ...

Pending data patches (not costed): 1
  - Acme\Widget\Setup\Patch\Data\SeedWidgets

DDL forecast: 2 blocking, 1 instant, 1 online; ~71s, ~68s write-blocking (confidence: medium).
Plus 1 data patch not costed.
```

`setup:db:forecast` is read-only: it never alters the database, never writes a
file, and never fails a build unless you give it a limit. Neither command
replaces, wraps or alters `setup:upgrade` itself.

## Why

`setup:db:status` tells you *that* an upgrade is needed. `--dry-run` tells you
*which SQL* will run. Neither tells you whether that SQL finishes in a blink or
holds a lock on `sales_order_item` for four minutes — which is the only thing
you need to know to decide if a release can go out at 2 PM.

## Install

```bash
composer require byte8/module-migration-forecast
bin/magento module:enable Byte8_MigrationForecast
bin/magento setup:upgrade
```

The only dependency is the framework itself. There is nothing to configure, no
licence key, no telemetry and no network call of any kind.

## Compatibility

| Platform | Versions | How it is verified |
|---|---|---|
| **Mage-OS** | 2.x, 3.x | Clean install + end-to-end forecast in CI on every commit |
| **Magento Open Source** | 2.4.9 | Clean install + end-to-end forecast in CI on every commit |
| Magento Open Source | 2.4.4 – 2.4.8 | Same framework line (`magento/framework ^103.0`); not run in CI |
| Adobe Commerce | 2.4.4 – 2.4.9 | Same framework line; not run in CI |
| **PHP** | 8.1 – 8.5 | Unit tests in CI on every version |
| **MySQL** | 8.4 | CI database. The classification follows MySQL 8's online-DDL rules, so 8.0 behaves the same except where noted under Limits |
| MariaDB | 10.6, 11.4 | Developed on 10.6. The cost rates and the MariaDB rows of the matrix (instant column drops, nullability changes) were measured on 11.4; the rest of the matrix is MySQL's, so treat the class as an approximation |

On Mage-OS the requirement on `magento/framework` is satisfied by
`mage-os/framework`, so `composer require` works unchanged — no patches, no
alternative package.

## Commands

### `setup:db:forecast`

Run it on the new code, before `setup:upgrade`:

```bash
bin/magento setup:db:forecast
```

| Option | What it does |
|---|---|
| `--format=json` | Machine-readable output for CI and deploy tooling (see [JSON output](#json-output)). Default `text`. |
| `--max-seconds=N` | Exit `1` when the predicted DDL duration exceeds `N` seconds. |
| `--max-blocking-seconds=N` | Exit `1` when the write-blocking part exceeds `N` seconds. |
| `--fail-on-uncosted` | Exit `1` when any patch or setup script is pending, because its cost is unknown. |
| `--inplace-rate=N` | Rows per second your host manages for an index build. Default `200000`. |
| `--copy-rate=N` | Rows per second your host manages for a table copy, on top of `--copy-mb-rate`. Default `200000`. |
| `--copy-mb-rate=N` | Megabytes of table data per second your host manages for a table copy. Default `20`. |

| Exit code | Meaning |
|---|---|
| `0` | Forecast built; no limit was given, or none was exceeded. |
| `1` | A limit was exceeded, the forecast could not be built, or `--format` was invalid. |

Gate a deploy with it:

```bash
# Refuse to deploy in business hours if writes would be blocked for more than 10 seconds.
bin/magento setup:db:forecast --max-blocking-seconds=10 || exit 1
bin/magento setup:upgrade --keep-generated
```

### `setup:guarded-upgrade`

Forecast and upgrade in one step. It prints the forecast and then runs the real
`setup:upgrade`, in a separate process, exactly as if you had typed it.

```bash
bin/magento setup:guarded-upgrade --keep-generated
```

**At a terminal** it asks `Run setup:upgrade now? [y/N]` before proceeding. It
does not ask when nothing is pending.

**Unattended** (CI, deploy scripts, anything without a terminal) it never
prompts. The limits you pass decide:

```bash
bin/magento setup:guarded-upgrade --keep-generated --max-blocking-seconds=10
```

| Option | What it does |
|---|---|
| `--max-seconds=N` | Do not run `setup:upgrade` when the predicted DDL duration exceeds `N` seconds. |
| `--max-blocking-seconds=N` | Do not run `setup:upgrade` when the write-blocking part exceeds `N` seconds. |
| `--fail-on-uncosted` | Do not run `setup:upgrade` when any patch or setup script is pending. |
| `--inplace-rate=N`, `--copy-rate=N`, `--copy-mb-rate=N` | Host rates, as for `setup:db:forecast`. |
| `-y`, `--yes` | Do not ask for confirmation at a terminal. |
| `--keep-generated` | Passed through to `setup:upgrade`. |

| Exit code | Meaning |
|---|---|
| `0` | The forecast was within limits and `setup:upgrade` succeeded. |
| `2` | `setup:upgrade` was **not run**: a limit was exceeded, the forecast could not be built, or you answered no. Nothing was changed. |
| anything else | `setup:upgrade` ran and failed; this is its own exit code. |

Without any limit, an unattended run always proceeds — set at least one for it
to guard anything. Of `setup:upgrade`'s own options only `--keep-generated` is
passed through; for the others, run the two commands separately.

#### GitHub Actions

```yaml
- name: Upgrade the database, unless it would block writes for too long
  run: |
    status=0
    bin/magento setup:guarded-upgrade --keep-generated --max-blocking-seconds=10 || status=$?
    if [ "$status" -eq 2 ]; then
      echo "::error::Migration forecast is over the limit. Schedule this release for a maintenance window."
    fi
    exit "$status"
```

Run it where `setup:upgrade` would run — on the server, or over SSH from the
workflow — because the forecast needs the live database.

### JSON output

`bin/magento setup:db:forecast --format=json` prints one object:

| Field | Type | Meaning |
|---|---|---|
| `up_to_date` | bool | Nothing is pending: no DDL, no patches, no setup scripts. |
| `predicted_secs` | int | Bootstrap overhead plus all DDL. Patches and scripts are not included. |
| `blocking_secs` | int | Part of the DDL during which some table rejects writes. |
| `confidence` | string | `high`, `medium` or `low` — how far the DDL figure can be trusted (see [Confidence](#confidence)). |
| `uncosted` | int | Number of pending patches and setup scripts, which are listed but not costed. |
| `summary` | string | The one-line summary shown at the end of the text output. |
| `schema_changes` | array | One entry per pending change: `table`, `kind`, `name`, `algorithm` (`metadata`, `instant`, `inplace`, `copy`), `impact` (`metadata`, `instant`, `online`, `blocking`), `rebuilds_table`, `blocks_writes`, `rows` (null when unknown), `data_bytes` (table data size, set when the change rewrites the table), `est_secs`, `merged` (true when the same `ALTER TABLE` already rewrites the table for another change; `est_secs` is then 0), `note`. |
| `tables` | object | Per affected table: `rows`, `bytes` (data plus indexes), `data_bytes` (data only), `est_secs`, `blocks_writes`. |
| `data_patches`, `schema_patches` | array | Class names of patches not yet applied. |
| `legacy_scripts` | array | Modules whose `Install`/`Upgrade` scripts will run. |
| `warnings` | array | Anything that makes the forecast incomplete, such as a module not yet in `app/etc/config.php`. |

`kind` is one of `new_table`, `drop_table`, `modify_table`, `recreate_table`,
`add_column`, `drop_column`, `modify_column`, `add_index`, `drop_index`,
`add_constraint`, `drop_constraint`.

## How it works

1. **The diff is Magento's own.** Both commands ask the declarative-schema
   engine for the difference between the merged `db_schema.xml` files and the
   live database — the exact operation list `setup:upgrade` executes,
   `db_schema_whitelist.json` rules included.
2. **Each operation is classified** against MySQL 8 / InnoDB's online-DDL
   matrix:

   | Change | Algorithm | Rebuilds table | Writes during it |
   |---|---|---|---|
   | New / drop table | metadata | no | allowed |
   | Add column | INSTANT | no | allowed |
   | Add auto-increment column | INPLACE | yes | **blocked** |
   | Drop column | INPLACE | yes | allowed |
   | Drop unindexed column on MariaDB 10.4+ or MySQL 8.0.29+ | INSTANT | no | allowed |
   | Modify column: comment or default | metadata | no | allowed |
   | Modify column: extend `VARCHAR` within the same length-byte class | INPLACE | no | allowed |
   | Modify column: to `NULL` (MariaDB 10.4+, MySQL) | INPLACE | yes | allowed |
   | Modify column: to `NOT NULL` on MariaDB 10.4+ | INPLACE | yes | allowed |
   | Modify column: to `NOT NULL` on MySQL | COPY | yes | **blocked** |
   | Modify column: anything else (type, shrink, unsigned…) | COPY | yes | **blocked** |
   | Add index / unique | INPLACE | no | allowed |
   | Add foreign key, supporting index exists | metadata | no | allowed |
   | Add foreign key, no supporting index | INPLACE | no | allowed |
   | Add FULLTEXT index | INPLACE | no | **blocked** |
   | Add primary key | INPLACE | yes | allowed |
   | Drop index / unique / foreign key | metadata | no | allowed |
   | Drop primary key | COPY | yes | **blocked** |
   | Table engine / charset / resource | COPY | yes | **blocked** |
   | Any rebuild of a table that has a FULLTEXT index | COPY | yes | **blocked** |

   MySQL makes a column `NOT NULL` in place only under a strict SQL mode, and
   Magento runs schema setup with `SQL_MODE='NO_AUTO_VALUE_ON_ZERO'`, so there
   it is a table copy. When the server version cannot be read, or the server
   is older than MariaDB 10.4, a nullability change is costed as a copy both
   ways.

3. **Row-scaled operations are costed** from the table's size in
   `information_schema`:

   | Work | Seconds |
   |---|---|
   | Table copy | rows ÷ `--copy-rate` + data MB ÷ `--copy-mb-rate` |
   | In-place rebuild | 40% of a copy of the same table |
   | Index build | rows ÷ `--inplace-rate` |

   A copy grows with the data size as well as the row count: on the host the
   rates were measured on, the same 2,000,000 rows copied in 10 s at 249 MB
   and in 29 s at 984 MB. Magento sends all changes to one table as a single
   `ALTER TABLE`, so a table is rewritten once however many changes force it,
   and that rewrite builds the new indexes too. The heaviest rewrite is
   costed; the others show as `merged`.
4. **What cannot be costed is listed, not guessed.** Pending data patches,
   schema patches and legacy `Install`/`Upgrade` scripts are arbitrary PHP. They
   are named beside the DDL forecast and never folded into it: the seconds you
   see are DDL plus bootstrap, nothing else.

### Confidence

Confidence describes the DDL figure only. A pending patch does not lower it —
a release with a trivial data patch still gets a trustworthy DDL forecast, and
the patch is reported on its own line for you to judge.

| Level | Meaning |
|---|---|
| `high` | Every affected table's size was read, and the row-sized work is under 5 seconds or was costed at rates you gave for this host. |
| `medium` | 5 seconds or more of row-sized work was costed at the default rates, or some table sizes could not be read and class defaults were used. |
| `low` | A module not yet in `app/etc/config.php` ships a `db_schema.xml` the diff cannot see, so DDL is missing from the figure. |

Use `--fail-on-uncosted` if you would rather stop a pipeline whenever a patch
is pending than review it by eye.

## Limits

- **It is an estimate.** Table sizes for InnoDB are approximate, and MySQL 8
  caches them for up to a day (`information_schema_stats_expiry`), so they can
  be stale after a bulk load. The default rates are half the speed of the one
  host they were measured on (MariaDB 11.4, 2,000,000-row tables): a margin,
  not a measurement of your host. Time one real `ALTER` on your host and pass
  your own rates: if a copy took half the forecast, double `--copy-rate` and
  `--copy-mb-rate`.
- **It forecasts DDL time, not total upgrade time.** Most of a `setup:upgrade`
  is not DDL. Framework DDL outside the declarative schema (recurring scripts,
  indexer replica tables) also runs on every upgrade and is not counted.
- **When in doubt it assumes the slower class.** A dropped column is instant
  only when the server version, the table's row format and the column's
  indexes are all known to allow it. Aurora MySQL reports a version that reads
  as 8.0.0, so an instant drop is never assumed there.
- **Instant changes have a limit on MySQL.** After 64 instant column changes
  MySQL 8.0.29+ rebuilds the table on the next one; the forecast still calls
  it instant.
- **The MySQL rows are from its manual, not measured.** The rates, the
  instant column drop and the nullability change were measured on MariaDB 11.4
  only.
- **Metadata-lock waits are not modelled.** Even an instant `ALTER` queues
  behind a long-running transaction on the same table.
- **Modules missing from `app/etc/config.php`** are enabled by `setup:upgrade`
  but are invisible to the diff until then. The command warns about each one.
- **MariaDB** follows the same matrix closely enough for the classification to
  hold, but apart from instant column drops and nullability changes it was
  written against MySQL 8's documentation.
- **Split databases:** tables on a non-default connection are sized through
  their own connection, but this path is not covered by CI.

## Open source and Mage-OS

This module is open source under the MIT licence and works on Mage-OS. It is
developed in the open at
[github.com/byte8io/magento-migration-forecast](https://github.com/byte8io/magento-migration-forecast)
and distributed through Packagist, which also lists it in the
[Mage-OS Extension Directory](https://directory.mage-os.org/).

Its maintainer is a member of the [Mage-OS Association](https://mage-os.org/).
The module is an independent Byte8 project; it is not an official Mage-OS
package.

## Contributing

Issues and pull requests are welcome — above all, real measurements. If the
forecast was wrong on your store, that is the most useful thing you can tell us.

- [CONTRIBUTING.md](CONTRIBUTING.md) — setup, checks, how to change the matrix
- [SECURITY.md](SECURITY.md) — reporting a vulnerability
- [CODE_OF_CONDUCT.md](CODE_OF_CONDUCT.md)
- [CHANGELOG.md](CHANGELOG.md)

The unit tests are framework-free and run from a plain clone with `phpunit`.

## Credits

Built and maintained by [Byte8](https://byte8.io). Extracted from the
migration-intelligence engine in [Orbit](https://byte8.io/products/orbit), Byte8's
zero-downtime deployment service for Magento, where the same forecast sizes the
traffic-hold window for each deploy.

## Licence

MIT — see [LICENSE.txt](LICENSE.txt).
