# 3. Holds expire by the database clock, and a sweeper returns the stock

**Status:** accepted

## Context

A buyer who walks away must not keep the stock. The deadline and a payment can come at the same moment, and there may be several web servers whose clocks differ.

## Decision

The deadline is written as `clock_timestamp() + hold` and compared with `clock_timestamp()`, both in PostgreSQL. PHP never supplies a time.

Ending a reservation is one conditional `UPDATE` on its row:

| Ending | Condition besides `status = 'held'` |
|---|---|
| Sold | `expires_at > clock_timestamp()` |
| Expired | `expires_at <= clock_timestamp()` |
| Released | none |

A payment and the sweeper can still meet: the payment arrives in time, waits for a lock, and the deadline passes. Then the row decides. Whoever changes the status first wins, and the other one updates nothing.

`stock:sweep --watch` looks for overdue holds once a second, and ends each one in its own transaction. Several sweepers may run at once.

`clock_timestamp()` is used instead of `now()`, because `now()` is the time at which the transaction started, which can be long before it got its lock.

## Alternatives

- **A delayed queue job for each hold.** Precise, but a lost job means lost stock, so a sweeper would be needed as well.
- **Ignore overdue holds when checking stock.** Returns units on the second, but the check can no longer be one comparison on one row.
- **Redis keys with a time limit.** The key and the counter are in different places, so a crash between the two loses stock.

## Consequences

- Payment stops exactly at the deadline, even if the sweeper is not running.
- Units come back about a second later, not at the deadline itself.
- If the sweeper is down, stock slowly gets stuck. That is the safe direction: it undersells.
- If the clock of the database server jumps, all deadlines jump with it.
