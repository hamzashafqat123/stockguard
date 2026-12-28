# 4. An idempotency key is claimed in the transaction that does the work

**Status:** accepted

## Context

A client that gets no answer has to ask again, and must not end up with two holds or two sales. Copies can arrive at the same moment, on different servers.

## Decision

Reserve, confirm and stock adjustments need an `Idempotency-Key`. The first statement of the transaction is `INSERT ... ON CONFLICT DO NOTHING` into `idempotency_keys`. Everything else follows in the same transaction.

- If the row went in, the request is new and does its work.
- If another transaction has just inserted the key, PostgreSQL waits for it to finish. On commit the copy finds the row. On rollback the copy inserts its own and does the work.
- A hash of the request is stored with the key. The same key with another request is a `422`.
- A replay returns the reservation that the key belongs to, as it is now.

Releasing needs no key. Releasing twice changes nothing the second time.

## Alternatives

- **Middleware that stores the response.** Works for any endpoint, but it commits separately from the work. A crash in between either repeats the work or blocks the key for good.
- **A unique key column on `reservations`.** One table less, but confirm and adjust need keys too, and one key could be used for two kinds of request.
- **Claiming the key last.** Copies would then compete for stock first, and near the end of a sale the copy could take the last unit from another buyer until it rolls back.

## Consequences

- A refused request rolls back its key as well. Asking again later is allowed to succeed.
- Keys are never deleted here. A real service would delete them after some days.
- Keys are global. With several API clients, the key would need a client id.
- Copies hold a database connection while they wait, for up to the lock timeout.
