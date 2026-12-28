# Design notes

## Problem

Many buyers want the last few units of the same product at the same moment. Requests get repeated, processes die, and buyers walk away without paying. No unit may be promised twice, and no unit may stay promised to nobody.

## Approach

Each SKU has two counters: `on_hand`, the units on the shelf, and `reserved`, the part of them that is promised. A buyer first gets a hold with a deadline. It ends in one of three ways: sold, released or expired.

**Why it cannot oversell.** One `UPDATE` checks `reserved + n <= on_hand` and adds `n`. If another transaction has changed the row, PostgreSQL waits for it and then checks the condition again with the new numbers. A `CHECK` constraint repeats the rule, for code that does not go through `StockKeeper`.

**Why the ledger matches.** The same statement that changes a counter writes the ledger row. There is no moment when one exists without the other.

**Why a reservation ends once.** Every ending starts with `UPDATE reservations SET status = ... WHERE status = 'held'`. The first one wins. The others wait, find the status changed, and do nothing. A unique index in the ledger repeats this rule.

**Why it cannot deadlock.** A deadlock needs a circle of transactions, each waiting for the next. Here locks are always taken in the order key, reservation, SKUs by id. Nobody who holds a later one ever waits for an earlier one.

## Data model

```mermaid
erDiagram
    skus ||--o{ reservation_lines : "in"
    reservations ||--|{ reservation_lines : "has"
    skus ||--o{ stock_movements : "history"
    reservations ||--o{ stock_movements : "2 per line once ended"
    reservations ||--o{ idempotency_keys : "made or paid by"
    skus {
        bigint id
        text code
        bigint on_hand
        bigint reserved "CHECK 0 to on_hand"
    }
    reservations {
        uuid id
        text status "held, sold, released, expired"
        timestamptz expires_at "database clock"
    }
    reservation_lines {
        bigint quantity
    }
    stock_movements {
        text kind
        bigint on_hand_change
        bigint reserved_change
    }
    idempotency_keys {
        text key
        text fingerprint "hash of the request"
    }
```

A sale changes both counters by the same amount, so units sold are the sum of the `sold` rows in the ledger. That makes the promise `reserved + sold <= units ever received` the same as `reserved <= on_hand`.

## Two buyers, one lamp left

```mermaid
sequenceDiagram
    participant A as Buyer A
    participant P as PostgreSQL
    participant B as Buyer B
    A->>P: claim key a
    B->>P: claim key b
    A->>P: UPDATE lamp, reserved + 1 <= on_hand
    P-->>A: 1 row, and its ledger row
    B->>P: UPDATE lamp, reserved + 1 <= on_hand
    Note over P,B: waits for A
    A->>P: write the reservation, commit
    P-->>B: checks again with the new numbers: 0 rows
    B->>P: roll back, key b is free again
    B-->>B: 409, out of stock
```

## When things go wrong

| Event | Result |
|---|---|
| A process dies before its commit | PostgreSQL rolls everything back: counters, ledger, reservation and key |
| It dies after the commit, before the answer | The reservation stands. The retry with the same key gets it back |
| The connection breaks during the commit | The client gets a `503` and cannot know the outcome. The same request with the same key finds out |
| The same request arrives twice at once | The copy waits for the key. If the first one succeeds, the copy gets its reservation. If it fails, the copy does the work |
| A lock is not free within 5 s | `503` with `Retry-After` |
| A client goes silent in mid-transaction | PostgreSQL ends the session after 10 s and frees its locks |
| The sweeper is down | Nothing is oversold. Expired holds cannot be paid for, but their units stay reserved until it is back |
| Clocks differ between servers | No effect. Deadlines are written and compared by the database |

## Trade-offs

- **An expired hold blocks its units until the sweeper has passed**, normally a second or two. The other choice, ignoring overdue holds when checking stock, would need a sum over reservations in the hottest statement.
- **A payment is in time if its `UPDATE` reaches the reservation before the deadline.** It may commit a moment later.
- **Refusals are not remembered.** An out-of-stock answer leaves its key free, so a late copy of a refused request can still get a hold when stock comes back. If nobody pays, it expires.
- **A replay shows the reservation as it is now**, not a copy of the first answer. A client that retries late learns that its hold has expired.

## Limits

They are listed in the [README](../README.md#limits).

## At 100 times the traffic

1. **Many ordinary SKUs:** they do not touch each other. The disk is the limit first: more disk speed, group commit, then partitions of the ledger by month. A connection pooler belongs in front of PostgreSQL.
2. **One very hot SKU:** its row allows one commit at a time. Split its stock into, say, 16 rows, and let a buyer try them in random order. The last units then take several tries to find, and a large quantity may need several rows, locked in order.
3. **A launch with far more buyers than stock:** put a waiting room in front, so that most requests never reach the row.
4. **Audit:** store checked totals per SKU and day, and add only the newer rows.
5. **Several warehouses:** each has its own counters. Choosing the warehouse becomes a step before the reservation.
