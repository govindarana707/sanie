# Final regression cleanup — 2026-12-13

Supersedes the broader-suite blocker in clean-reset-live-verification-20261213.md.
The complete Flutter test/ suite passes: 264 passed, 7 pre-existing gated skips,
zero failures (35 seconds). No failing test was skipped or suppressed. Dart MCP
analysis with automatic fixes disabled reports no diagnostics.

## Classification of the original ten failures

| Test | Classification | Correction |
| --- | --- | --- |
| category_mutations: version-two nullable ownership migration | Outdated fixture | Supply the baseline tables and pre-V5/V7 sync-state columns, while leaving later tables absent. All later migration steps run and the legacy row/null-ownership assertions remain. |
| categories_ui: More opens Categories | Outdated assertion | Assert active GoRouter state, not browser URL reflection. |
| categories_ui: rows/details navigation | Outdated assertion | Assert the active pushed route. |
| categories_ui: edit/archive navigation | Outdated assertion | Assert the active pushed route. |
| categories_ui: subcategory navigation | Outdated assertion | Assert the active pushed route. |
| sync_initialization: fresh authenticated bootstrap | Changed application contract | Expect two profile reads: bootstrap plus ownership/generation validation. |
| transaction_history_ui: details amount/navigation | Changed application contract | Assert exact signed decimal money and navigate with the shell Transactions destination. |
| transactions_ui: Add chooser routes | Outdated assertion | Assert active route rather than unchanged browser URL. |
| transaction_history_ui: edit returns to History | Changed application contract | Assert post-save details first, then explicitly navigate to History and verify updated row/amount. |
| transfers_ui: Add chooser routes | Outdated assertion | Assert active route rather than browser URL. |

No original failure was classified as an environment failure. Failed runs left
test engines holding SQLite DLLs; those task-owned test engines were stopped
before reruns. The running phone application was not terminated by that cleanup.

## Actual regression exposed by the corrected tests

Two subsequent assertions (failed expense/transfer replacement banners) exposed
an application defect. The Home outbox-change provider mapped every event to
void/null. Equal AsyncData values did not notify Riverpod listeners reliably,
so completed replacement commands could leave a stale failure banner visible.
The provider now emits a monotonically increasing per-subscription revision.
The existing Home listener refreshes the snapshot for each queue change. Both
original banner-removal assertions now pass without relaxation.

Related navigation assertions consistently inspect router.state.uri.path,
including replacement recovery tests. Amount assertions preserve exact decimals
and the income/expense sign, rather than rounding away information.

## Runtime and scope

Flutter MCP hot restart succeeded on the connected physical app. It was needed
because hot reload retained the prior global provider's void generic type and
reported a type mismatch. Restart cleared that obsolete isolate state without
clearing application data. Runtime error collection after restart reports none.
No database reset, migration, grant change or live financial test was repeated.
The earlier successful hosted physical lifecycle remains the live checkpoint.

Only related cleanup hunks are committed. In particular, Home repository/page
changes are staged selectively to avoid capturing unrelated pre-existing budget,
dashboard and other application work. Existing unrelated working changes and
credentials/private evidence remain outside the commits.

Limitations: the seven existing skipped tests retain their explicit cloud/device
configuration gates; they were not enabled by this local regression run. Physical
network disconnection was not retested. No claim is made that unrelated existing
uncommitted feature work was reviewed or released by these cleanup commits.
