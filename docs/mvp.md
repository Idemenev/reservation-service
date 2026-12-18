# Reservation Service MVP

**Status** — Approved on 2026-12-18. Implementation follows [Foundation](foundation.md).

The service reserves units of a single resource per request.

## Capacity and time

The service owns two tables. Resources are provisioned outside the API.

| Table | Required data and constraints |
| --- | --- |
| `resources` | Primary key `id`, non-negative integer `capacity`. |
| `reservations` | Primary key `id`, foreign key `resource_id`, positive integer `quantity`, `idempotency_key`, `status`, `expires_at`. Enforce uniqueness on `(resource_id, idempotency_key)`. |

Use PostgreSQL `NOT NULL` and `CHECK` constraints to enforce `capacity >= 0`,
`quantity > 0` and `status IN ('pending', 'confirmed', 'cancelled')`. Verify
that the database rejects invalid values, including a stored `expired` status.

A new reservation is `pending` and expires exactly 15 minutes after the creation
decision. Store the deadline as a timezone-aware timestamp. At time `t` a pending
reservation is active only while `t < expires_at`. At equality it is already
`expired`. Derive this state on read without updating the row or running a job.

Compute availability for one resource using the same instant `t` for every row.

    available = capacity
              - sum(quantity of confirmed reservations)
              - sum(quantity of pending reservations with expires_at > t)

An empty sum is zero. Confirmed units count even after the original deadline.
Cancelled and expired reservations consume no units. Never store an availability
counter. A successful write must leave `0 <= available <= capacity`.

## HTTP contract

Use JSON objects, integer IDs and UTC RFC 3339 timestamps. Every reservation
object includes its effective status and original deadline.

| Request | Input | Success |
| --- | --- | --- |
| `GET /api/resources/{id}` | Resource ID | `200` with `id`, `capacity`, `available` from one consistent read. |
| `POST /api/resources/{id}/reservations` | Resource ID, `Idempotency-Key` header and JSON body such as `{"quantity": 2}` | `201` on creation or `200` on replay with `id`, `resource_id`, `quantity`, `status`, `expires_at`. |
| `POST /api/reservations/{id}/confirm` | Reservation ID | `200` with the confirmed reservation. |
| `DELETE /api/reservations/{id}` | Reservation ID | `204` with no body. Keep the cancelled row for retries. |

Route IDs use canonical decimal digits in the range `1` through
`9223372036854775807`. Reject signs, whitespace, leading zeros and out-of-range
values with `422`. Return `404` when a valid ID has no matching row.

Require a positive JSON integer for `quantity` with no numeric upper bound.
Missing or invalid input, including strings, fractions and exponent notation,
returns `422`. Any positive integer above available capacity returns `409`,
even when it exceeds `PHP_INT_MAX`. The idempotency key is non-empty,
case-sensitive and limited to 255 printable ASCII characters after trimming.

### Creation and retries

1. Look up the key within the locked resource **before** checking capacity.
   The same key may be used independently on a different resource.
2. For a known key and equal quantity, return the same ID and current state,
   even after confirmation, cancellation or expiry. Never extend the deadline.
   A different valid quantity returns `409` regardless of state.
3. For a new key, reject quantities above availability with `409`. Otherwise
   create one reservation. Only a committed creation consumes the key.

### State transitions

| Current state | Confirm | Cancel |
| --- | --- | --- |
| Active `pending` | `200`, becomes `confirmed` | `204`, becomes `cancelled` |
| `confirmed` | `200`, unchanged | `409` |
| `cancelled` | `409` | `204`, unchanged |
| `expired` (derived) | `409` | `409` |

Conflicts leave the reservation unchanged. The first successful transition wins.

## Transaction boundary

Each write executes `SET TRANSACTION ISOLATION LEVEL READ COMMITTED` as the
first statement after `BEGIN`, before any lookup. This leaves the connection
default intact for subsequent requests. All three writes follow the same order.

1. Identify the resource and lock its row with `SELECT … FOR UPDATE`. For confirm
   and cancel, a preliminary reservation lookup may supply only the resource ID.
2. Once the lock is held, sample `clock_timestamp()` once in a **new statement**.
   Use this instant for all expiry checks and any new deadline. PostgreSQL
   [time functions](https://www.postgresql.org/docs/18/functions-datetime.html#FUNCTIONS-DATETIME-CURRENT)
   such as `now()` and `CURRENT_TIMESTAMP` would retain the transaction start time.
3. Re-read the relevant reservation or key and compute availability as needed
   using [fresh snapshots](https://www.postgresql.org/docs/18/transaction-iso.html#XACT-READ-COMMITTED)
   after the wait. Apply the decision while holding the lock through commit.
   Roll back all changes on failure.

## Required acceptance tests

Run races against the same committed fixtures in PostgreSQL 18. Release parallel
clients together and verify overlapping work on independent database connections.
For example, hold the resource lock from a control connection until at least two
distinct request backends are waiting, then release it. HTTP workers may process
the 100 requests in batches. Never wait for 100 simultaneous database sessions.
Check responses and committed rows from a separate connection.

Use a fixed deadline and explicit decision times one microsecond before, exactly
at and one microsecond after it. Avoid sleeps and wall-clock timing assertions.
For the lock-wait test, start with an active reservation. Once confirmation is
blocked, have the lock holder set `expires_at` to the current database time and
commit. The deadline must fall after the waiting transaction started and before
it acquires the lock. This catches accidental use of the transaction start time.

| Scenario | Expected result |
| --- | --- |
| 100 concurrent HTTP creates, 10 units, distinct keys, quantity 1 | Exactly 10 responses with `201`, 90 with `409`, 10 rows and zero available units. |
| Concurrent creates with one key and identical quantity, enough capacity for one | One `201`, all other responses `200`, one ID, one deadline and one deduction. |
| Same key, quantities 2 and 3 racing for 10 units | One `201` and one `409` despite sufficient capacity for both. Only the winning quantity counts. The same key works independently on another resource. |
| Concurrent confirm and cancel of one active reservation | Exactly one succeeds. The other returns `409`. The final row and available units agree with the winner. |
| Expiry and lock wait | Check just before, at and after the deadline. A confirm blocked until expiry fails with `409`. Capacity returns without a write. A confirmed reservation still counts after its deadline. |
| Transaction rollback | Force an exception after insert and before commit. No row or deduction survives. A retry on another connection can claim the same key and capacity. |
| Octane request isolation | Send successive HTTP requests to the same long-lived Swoole worker. Vary resources, keys and quantities, including a failed request and a missing key. Verify each response against committed data and check that no request input or open transaction carries over. |

## Exclusions

Redis, message brokers, frontend, authentication and authorization, payments,
Kubernetes, full DDD and CQRS are outside the MVP.
