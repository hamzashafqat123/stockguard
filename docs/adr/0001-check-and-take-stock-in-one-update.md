# 1. Check and take the stock in one conditional UPDATE

**Status:** accepted

## Context

Reading the free stock and then writing the new number is not safe: two buyers can read the same number. This happens inside transactions too, at PostgreSQL's default isolation level. Three well-known methods prevent it. They differ most on one hot SKU, which is exactly the case that matters in a sale.

## Decision

```sql
UPDATE skus SET reserved = reserved + :n
WHERE id = :sku AND reserved + :n <= on_hand
```

One row updated means the stock was taken. No row updated means there was not enough. If another transaction holds the row, PostgreSQL waits, reads the newest version, and [checks the condition again](https://www.postgresql.org/docs/16/transaction-iso.html#XACT-READ-COMMITTED).

`CHECK (reserved >= 0 AND reserved <= on_hand)` repeats the rule for code that forgets the condition.

## Alternatives, measured

Each process takes one unit of the same SKU after another, and writes a ledger row in the same transaction. All three methods use the same write; only the way of checking differs. The optimistic method waits a random, growing time of up to 10 ms before it tries again.

| Method | Processes | Units per second | Slowest to fastest round | p50 | p99 | Attempts per unit |
|---|---|---|---|---|---|---|
| Conditional `UPDATE` | 1 | 2,588 | 2,257 to 2,640 | 0.4 ms | 0.6 ms | 1.00 |
| `SELECT FOR UPDATE` | 1 | 1,966 | 1,843 to 2,099 | 0.5 ms | 1.0 ms | 1.00 |
| Optimistic version | 1 | 2,072 | 1,978 to 2,079 | 0.4 ms | 0.8 ms | 1.00 |
| Conditional `UPDATE` | 4 | 3,717 | 3,542 to 3,820 | 1.0 ms | 2.5 ms | 1.00 |
| `SELECT FOR UPDATE` | 4 | 2,412 | 2,226 to 2,747 | 1.4 ms | 5.0 ms | 1.00 |
| Optimistic version | 4 | 2,008 | 1,994 to 2,009 | 0.5 ms | 1.2 ms | 1.10 |
| Conditional `UPDATE` | 12 | 2,849 | 2,542 to 2,867 | 3.2 ms | 16.6 ms | 1.00 |
| `SELECT FOR UPDATE` | 12 | 2,100 | 2,016 to 2,145 | 2.5 ms | 28.1 ms | 1.00 |
| Optimistic version | 12 | 1,660 | 1,310 to 1,715 | 0.5 ms | 220.5 ms | 1.44 |

`php bench/run.php`, on the machine and under the conditions described in the [README](../../README.md#benchmark). Each number is the median of three rounds of 5 seconds.

- **`SELECT ... FOR UPDATE`, then `UPDATE`.** Equally safe. The row stays locked for one more round trip, so every waiting buyer waits longer. It is the better choice when the decision needs more than one comparison.
- **An optimistic version column.** No lock while deciding, but on a hot row most of the competition is wasted work: 1.44 attempts per unit with 12 processes. It is also unfair. Half of the buyers are served very quickly, while the slowest 1% waited 220 ms or more. It suits rows that are rarely contested.
- **Serializable isolation.** Not measured. PostgreSQL would cancel conflicting transactions, so on a hot SKU it retries as the optimistic method does.

A second run, on the same laptop while other programs were busy, was slower and much less steady. With 12 processes the order was the same: 1,693, 1,079 and 775 units per second, and 1.91 attempts for the optimistic method. With 1 and 4 processes the rounds varied so much that the order means nothing.

## Consequences

- The rule is one line of SQL, and every counter change goes through it.
- "No row updated" does not say why. A second query finds the number for the error message, which may have changed by then.
- One SKU still takes one commit at a time. The [design notes](../DESIGN.md#at-100-times-the-traffic) say what to do about that.
- A cart needs one `UPDATE` for each SKU, so the order of locks matters. `StockKeeper` sorts them by id.
