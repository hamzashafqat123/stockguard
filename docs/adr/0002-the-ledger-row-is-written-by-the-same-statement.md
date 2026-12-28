# 2. The ledger row is written by the statement that changes the counter

**Status:** accepted

## Context

The counters answer "how many are free?" quickly, but they cannot explain themselves. A ledger can, as long as it never disagrees with them. Two writes that belong together tend to drift apart when somebody adds a third code path years later.

## Decision

`StockKeeper::move()` is the only code that changes a counter. It is one SQL statement: a conditional `UPDATE` in a `WITH` clause, whose returned row feeds the `INSERT` into `stock_movements`. No row updated means no ledger row.

The table is append-only: a trigger refuses `UPDATE`, `DELETE` and `TRUNCATE`. Constraints refuse movements that make no sense, such as a sale that leaves the shelf untouched. Two partial unique indexes allow each reservation one start and one ending per SKU.

`GET /api/audit` compares three independent things: the counters, the sums of the ledger, and the lines of all open reservations.

## Alternatives

- **No counters, only the ledger.** Nothing can disagree, but every check would sum up the history, and there would be no row to lock.
- **A trigger that writes the ledger when a counter changes.** It would also catch changes made by hand. But the trigger does not know why a counter changed or for which reservation, unless that is passed along through session settings.
- **Two separate statements in one transaction.** Just as safe on a crash, but easier to get half right in new code, and one more round trip while the row is locked.

## Consequences

- A counter that somebody changes by hand shows up in the audit. The constraint still prevents overselling.
- Each reservation writes at least two ledger rows per line. The table grows for ever, and the audit slows down with it.
- The owner of the database can switch the trigger off. The demo connects as the owner; a real service should not.
