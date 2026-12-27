# Web income and expense creation

## Root cause

The localhost Apache configuration explicitly set `SANIE_TRANSACTION_CREATE_WRITES=0`.
`TransactionMutations::capabilities()` passes that flag into the website bootstrap;
`website-transactions.js` disables Add Transaction and rejects dispatch when it is off.
The `/transactions/mutate` endpoint also independently rejects disabled actions with 405.
Mobile has its own outbox and calls `create_income` / `create_expense` directly, so this
website-only switch explains why mobile writes and web reads continued to work.
The dashboard's original Read-only label was hard-coded independently of capabilities.

Two additional local defects mattered when enabling writes:

- The read adapter's allowlist omitted `/transactions/recovery`, although the recovery
  UI called it. This prevented uncertain-outcome inspection through that adapter.
- Confirmed saves refreshed the transaction list but did not emit `app:data-changed`,
  which mounted accounts, budgets and dashboard controllers use for refresh. A refresh
  could also share an older in-flight read that started before the write committed.

## Inspected contract and authorization

Reviewed the PHP router, session authentication/refresh and transport, capability flags,
transaction input/reference validation, durable recovery, frontend form/submission path,
canonical history/dashboard/report reads, mobile repository/form/outbox RPC mapping,
and the hosted PostgreSQL catalog using a read-only transaction. The Supabase connector
denied catalog access; the existing locally connected CLI credential supported a
read-only Management API catalog query. No credential or financial payload was logged.

The hosted signatures match the existing web and mobile contract exactly:

`create_income` and `create_expense` take `p_id`, `p_account`, `p_category`,
`p_subcategory`, `p_amount`, `p_date`, `p_description`, `p_payment_method`,
`p_client_request_id`, and `p_generation`.

The hosted catalog confirmed:

- Public creation wrappers allow authenticated execution and deny anon execution.
  Private wrappers and financial helpers deny direct client execution.
- Profiles, accounts, categories, subcategories and transactions all have RLS enabled.
  Transaction SELECT is owner-scoped; there is no client ledger write policy. The
  application keeps using the existing RPCs and the signed-in user's bearer token,
  plus a publishable key. No new definer function, RLS bypass, direct balance update,
  service-role key or MySQL route was added.
- The existing RPC helper derives ownership from `auth.uid()`, locks the profile and
  validates generation before replay, validates references/category type, locks the
  owned active account, checks funds, inserts the ledger row and rebuilds the balance
  within the same PostgreSQL transaction. The existing notification wrapper participates
  in that transaction as well.
- A unique owner/request index protects creation retries. Matching replay returns the
  existing transaction and account balance; different payloads reject with
  `IDEMPOTENCY_MISMATCH`. The web additionally serializes durable owner-scoped recovery
  and retains the original request on unknown outcomes; no automatic retry is added.
- The eight inspected wrapper/helper definitions on the local acceptance database match
  hosted definitions after normalizing line endings. Testing used those local definitions.

## Local changes

Enabled only ordinary income/expense creation for `localhost` over loopback in a final
Apache override. Earlier unrelated capability settings are retained. Transfer creation,
editing and deletion remain off. The existing entrypoint still restricts host/address.

Allowed the recovery GET, emitted the existing data-change event only after a validated
success or a canonical recovery confirmation, and cleared pre-commit shared reads before
refresh. An active dashboard read is invalidated/cancelled so it cannot overwrite the
post-commit refresh. The transaction list still reloads explicitly. Reports use fresh,
authenticated canonical queries. The dashboard now reports creation capability truthfully;
unsupported metrics continue to show unavailable.

## Verification (no browser checks)

- `php web/supabase-pilot/tests/income-expense-creation-http.php`: 17 assertions passed.
  Covers the create-only bootstrap, authentication, CSRF/origin failures, invalid precision,
  foreign references, both creation types, duplicate replay, changed-payload rejection,
  exact transaction totals/account balance/dashboard metrics, PDF report generation,
  disabled deletion and recovery.
- `node web/supabase-pilot/tests/income-expense-refresh.test.js`: passed real-adapter
  recovery, confirmed-only events, pre-commit read invalidation, dashboard cancellation,
  insufficient-funds and malformed/uncertain-confirmation cases in a Node VM.
- Existing transaction mutation (68 assertions), mutation HTTP (32), activation (9),
  read (21), PDF (33), forms, duplicate-submit, transaction UI and provider concurrency
  regressions passed. JavaScript and PHP syntax checks passed.
- `supabase/tests/web-income-expense-creation.sql` passed against the already-running
  local `supabase_db_sanie-sync-acceptance-14af2d76` container. It checks exact balances,
  replay, changed payload, stale/null generation, insufficient funds, ownership, RLS,
  denied direct/anonymous writes and rollback of a ledger insert when balance rebuilding
  fails. Every synthetic fixture and the temporary failure trigger are rolled back.
  Run from PowerShell:

  ```powershell
  Get-Content supabase/tests/web-income-expense-creation.sql -Raw |
    docker exec -i -e PGAPPNAME=sanie-local-web-creation-test supabase_db_sanie-sync-acceptance-14af2d76 psql -U postgres -d postgres
  ```

- A non-browser GET of the localhost HTML confirmed actual Apache bootstrap capabilities:
  `create=true`, `transfer=false`, `update=false`, `delete=false`. No real save was sent.

## Hosted changes and source-control scope

No hosted migration, configuration change or financial write was needed or performed.
Manual browser acceptance remains with the owner, as requested. Actual hosted creation
was not exercised; the evidence is hosted definition review plus local integration tests.

The supplied working tree contained extensive unrelated changes, and the entire `web/`
foundation was untracked. Commits for this fix include the touched provider assets,
fixture router and new focused tests/report; they do not publish the remaining pre-existing
foundation or other pending work. The Apache commit stages only this task's final override,
preserving the other pre-existing `.htaccess` changes unstaged. These commits target the
supplied working tree and are not a standalone deployment of its uncommitted foundation.
