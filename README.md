# StockGuard

An inventory reservation service in Laravel and PostgreSQL that never promises more units than it has, however many buyers check out at once.

[![CI](https://github.com/hamzashafqat123/stockguard/actions/workflows/ci.yml/badge.svg)](https://github.com/hamzashafqat123/stockguard/actions/workflows/ci.yml) [![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](LICENSE)

![StockGuard demo page in its unsafe mode](docs/screenshot.jpg)

*The demo's unsafe mode: buyers read the stock, then write it. With the real code, exactly 12 of them get a lamp.*

This is a reference implementation of one problem. It has never run a real shop.

## What it does

- Holds stock for a buyer until a deadline. The hold then ends as sold, released or expired.
- Reserves carts with several products, all lines or none.
- Answers a repeated request with the first reservation, using an idempotency key.
- Records every change of stock in an append-only ledger, and can compare the two at any time.

**The guarantee:** units held plus units sold never exceed the units received, every reservation ends exactly once, and the ledger always adds up to the counters. This holds when processes are killed, too.

## Why it's interesting

- **The check is part of the write.** One `UPDATE` asks whether enough is free and takes it. There is no gap in which another buyer could read the same number. The core is one class: [`StockKeeper.php`](app/Stock/StockKeeper.php).
- **The ledger cannot be forgotten.** The statement that changes a counter also writes the ledger row.
- **The database does not trust the application.** Constraints refuse overselling, a second ending and an edited history, even from a console.
- **One order for all locks.** Two carts with the same products in opposite order wait for each other instead of deadlocking.
- **Time comes from the database.** A payment and an expiry can arrive together, and web servers can have different clocks. One row still decides who wins.
- **Races in the tests are forced, not hoped for.** A test holds a lock until PostgreSQL reports that all competing processes are waiting for it, then lets go.

## Architecture

```mermaid
flowchart LR
    C[Client] -- "Idempotency-Key" --> A[Laravel API]
    A --> T
    S[Sweeper<br/>once a second] --> T
    subgraph T[StockKeeper, one transaction]
        direction LR
        K[Claim the key] --> R[Reservation:<br/>one ending] --> M["Counter and ledger row,<br/>SKU by SKU in id order"]
    end
    T --> P[(PostgreSQL 16<br/>constraints)]
    U[Audit] --> P
```

| Part | Role |
|---|---|
| [`app/Stock`](app/Stock) | The core. `StockKeeper` writes, `StockReader` reads and audits. |
| [`database/migrations`](database/migrations) | The tables, in SQL. Half of the safety is here. |
| [`app/Http`](app/Http) | Validation, status codes and problem+json errors. |
| [`app/Demo`](app/Demo) | The demo page and the unsafe version. |
| [`scripts/LocalPostgres.php`](scripts/LocalPostgres.php) | Runs a real PostgreSQL 16 as a child process, for the demo, tests and benchmark on Windows. |

More detail: [design notes](docs/DESIGN.md) and the decision records on [the conditional update](docs/adr/0001-check-and-take-stock-in-one-update.md), [the ledger](docs/adr/0002-the-ledger-row-is-written-by-the-same-statement.md), [expiry](docs/adr/0003-holds-expire-by-the-database-clock.md) and [idempotency](docs/adr/0004-a-key-is-claimed-in-the-same-transaction.md).

## How I know it works

81 tests run against a real PostgreSQL 16, not SQLite and not a mock. The competitors are separate operating system processes, each with its own connection.

| Test | Result |
|---|---|
| 120 buyers in 10 processes want 25 units. All 10 are waiting on the row before any may go on | Exactly 25 get one, 95 are refused |
| 40 parallel HTTP requests to 4 web server processes, for 7 units | 7 times `201`, 33 times `409` |
| Two carts in opposite order while the first SKU is locked | Both wait for it, and neither has locked the second one |
| 180 carts of 3 SKUs in crossing orders, from 6 processes | All succeed, 0 deadlocks |
| Payment against release, forced in both orders, and 8 payments against each other | One winner each time |
| A payment that waits for a lock while its deadline passes, then meets two sweepers | It is sold once, and the sweepers do nothing |
| 8 copies of one request inside the database at once | One reservation, and all 8 get its id |
| A process killed after each single write of a reservation and of a sale | Nothing changed, and the same key works again |
| A web server killed while its request is half done | The same. The retry goes to another server |
| 6 processes doing 80 random operations each, audited all the time | The counters match the ledger, and match what the processes were told |

No test depends on speed. The suite passed ten times in a row on a busy laptop, and once more with random pauses of up to 0.2 seconds added while locks were held (`TEST_PAUSES=1`).

I also broke the code on purpose, one rule at a time, with [`scripts/mutate.php`](scripts/mutate.php). It runs the 51 tests of the core each time and puts the code back:

| Change | Tests that failed |
|---|---|
| Take stock without checking that it is there | 7 |
| The same, and drop the CHECK constraint too | 10 |
| Read the stock first, then write the new number | 7 |
| Lock the SKUs of a cart in the order they were sent | 4 |
| End a reservation without locking its SKUs in order | 1 |
| End a reservation without checking that it is still held | 6 |
| Accept payment after the deadline | 1 |
| Expire holds before their deadline | 1 |
| Take the time from PHP | 2 |
| Ignore a key that was used before | 6 |
| Do not compare the request of a repeated key | 1 |
| Work without a transaction | 18 |
| Start the hold before the stock was taken | 1 |
| Forget the ledger row when a hold expires | 5 |
| Let the ledger be edited | 2 |
| Allow two endings in the ledger | 1 |

## Benchmark

`php bench/run.php` on an Intel i5-8250U laptop (4 cores, 8 threads) with 8 GB RAM and PHP 8.3. Clients and PostgreSQL share the machine, PostgreSQL has 16 MB of shared buffers, and commits are synchronous, which is the default. The buyers call `StockKeeper` directly, without HTTP. Each row is the median of three rounds of 5 seconds.

| Buyers (processes) | SKUs | Reservations per second | p50 | p99 |
|---|---|---|---|---|
| 1 | 1 | 406 | 2.3 ms | 4.3 ms |
| 4 | 1 | 656 | 5.7 ms | 15.4 ms |
| 12 | 1 | 618 | 14.2 ms | 88.3 ms |
| 4 | 100 | 806 | 4.6 ms | 14.2 ms |
| 12 | 100 | 1,412 | 6.5 ms | 32.8 ms |

With one SKU, everyone queues for the same row, so more buyers do not help. A second run, while other programs were using the disk and processor, gave 178, 404, 327, 666 and 1,323 per second, so treat these as a rough guide.

[ADR 1](docs/adr/0001-check-and-take-stock-in-one-update.md) compares the conditional update with `SELECT FOR UPDATE` and optimistic versions on one hot SKU.

## Tech stack

PHP 8.3, Laravel 13, PostgreSQL 16, PHPUnit, PHPStan, Pint, Docker, GitHub Actions.

## API overview

| Method | Path | Purpose |
|---|---|---|
| POST | `/api/reservations` | Reserve a cart. Needs a key |
| GET | `/api/reservations/{id}` | A reservation and its lines |
| POST | `/api/reservations/{id}/confirm` | Sell it. Needs a key |
| POST | `/api/reservations/{id}/release` | Give the stock back |
| GET, POST | `/api/skus` | List SKUs, or add one |
| GET | `/api/skus/{code}` | One SKU: on hand, reserved and free |
| POST | `/api/skus/{code}/adjustments` | Restock, or correct the count. Needs a key |
| GET | `/api/audit` | Compare the counters with the ledger and the open reservations |
| GET | `/health` | `503` if the database does not answer |
| POST, GET | `/demo/{guarded or unsafe}/...` | For the demo page |

The API reference is at `/docs/api`. "Needs a key" means an `Idempotency-Key` header: a new value for each request, the same value for each retry. A replay has the header `Idempotency-Replayed: true`. Out of stock, expired and already ended are `409`. After a `503`, send the same request again.

## Run locally

Needs Windows, PHP 8.3 with `pdo_pgsql`, `curl`, `mbstring`, `openssl` and `zip`, and Composer. No Docker and no installed PostgreSQL.

```powershell
composer install
php scripts/demo.php
```

Open http://127.0.0.1:8305. The first run downloads PostgreSQL 16 (24 MB, about 100 MB unpacked) into `.postgres` in this folder and checks its checksum. Ctrl+C stops the web server, the sweeper and PostgreSQL. The data is kept for the next start; delete `.postgres` to begin again.

To reserve something yourself, with the demo running:

```powershell
$api = "http://127.0.0.1:8305/api"
Invoke-RestMethod $api/skus -Method Post -ContentType application/json -Body '{"code": "mug", "name": "Mug", "on_hand": 3}'
$cart = '{"lines": [{"sku": "mug", "quantity": 2}], "hold_seconds": 60}'
Invoke-RestMethod $api/reservations -Method Post -ContentType application/json -Body $cart -Headers @{ "Idempotency-Key" = "my-cart" }
```

Run the last line again: the same reservation comes back. Change the key, and the answer is `409`, because only one mug is free. After a minute the hold expires.

On Linux or macOS, set `DB_URL` to a PostgreSQL 16 server first, as in [`.env.example`](.env.example).

## Run tests

```powershell
composer test
composer lint
composer analyse
```

The tests take two to four minutes on the laptop above. They start the same local PostgreSQL and stop it at the end. To use another server, set `STOCKGUARD_TEST_DB_URL` first. CI does that with a `postgres:16` container. Each test uses a schema of its own and drops it.

`composer mutate` breaks the code on purpose, as described above. It takes about half an hour.

## Run with Docker

```powershell
docker compose up --build
```

This starts PostgreSQL 16, the API and the sweeper at http://localhost:8305.

## Limits

- **No sign-in.** Anyone who can reach the API can reserve, sell and restock. It listens on 127.0.0.1 only. Keys are not separated by client either.
- **One hot SKU is a queue.** Its reservations commit one after another.
- **Expired stock comes back when the sweeper runs**, about a second after the deadline. If the sweeper is down, stock stays reserved. That undersells, but never oversells.
- **It does not take money.** Confirm after the payment succeeds. If the hold expires first, the shop has to refund.
- **One PostgreSQL server, one warehouse.** A replica that is behind when it takes over can lose the latest reservations, unless replication is synchronous.
- **The ledger and the keys grow for ever**, and the audit reads the whole ledger.
- **The local demo serves one web request at a time**, because PHP's built-in server does. The sale on the page uses four processes of its own.

## Prior art

- [django-oscar](https://github.com/django-oscar/django-oscar), a shop framework for Django. I read its stock model (`partner/abstract_models.py`), the order code that uses it, and several issues, as a checklist. It also keeps two counters, allocates at checkout and consumes at shipping, and it raises the counter with a database expression, after lost updates were reported in [#1811](https://github.com/django-oscar/django-oscar/issues/1811) and [#2102](https://github.com/django-oscar/django-oscar/issues/2102). Three more cases came from there: carts that lock products in opposite order ([#4594](https://github.com/django-oscar/django-oscar/pull/4594)), one product on several lines ([#2637](https://github.com/django-oscar/django-oscar/issues/2637)), and a check made in memory before the write ([#4664](https://github.com/django-oscar/django-oscar/pull/4664)). The main difference is that its `allocate` adds without a condition, because availability is checked earlier, and its documentation says that the net stock can become negative in unusual cases. Here the condition, a constraint, deadlines, a ledger and idempotency keys are part of the reservation itself.
- [PostgreSQL 16: Transaction isolation](https://www.postgresql.org/docs/16/transaction-iso.html#XACT-READ-COMMITTED). Its section on Read Committed explains why a waiting `UPDATE` checks its condition again, which is what StockGuard is built on.
- [The Idempotency-Key header, IETF draft](https://datatracker.ietf.org/doc/draft-ietf-httpapi-idempotency-key-header/), for the header name and for refusing a key that comes back with another request.

No code was copied from any of these.

## Project structure

```
app/       Stock (the core), Http, Demo
database/  migrations
routes/    api, demo, and the sweeper command
tests/     one file per promise, and Support for the processes
bench/     the benchmark
scripts/   demo, mutate, smoke test, local PostgreSQL
docs/      DESIGN.md, adr/
```

## What I'd add next

- Extending a hold, for buyers who are still typing their card number.
- An outbox table, so that other systems hear about each sale exactly when it commits.
- Checked daily totals, so that the audit reads only new ledger rows.

Hamza Shafqat · https://hamza-shafqat.pages.dev
