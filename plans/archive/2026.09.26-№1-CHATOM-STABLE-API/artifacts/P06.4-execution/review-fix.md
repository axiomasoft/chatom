# P06.4 review finding correction

Initial full independent review found a real concurrency defect: ApplyNodeAction used a fresh child but its pre-lock message document. Regression node-edit-race-red3-pgsql.log proves a worker blocked behind the real message.edit transaction then observed the stale label Votes. Earlier red/red2 logs capture the fixture connection setup failures and are not regression proof.

NodeActions::resolve now owns complete resolution. Preflight records ResolvedNode; LockMessageChannel takes the channel lock and records a separate LockedMessageChannel containing the entire current node snapshot. This preserves the operation context's immutable-fact rule. Handler execution and receipt intent/replay consume that locked snapshot, including the current type and version. Public APIs, catalog stage IDs and wire fields remain unchanged.

Regression node-edit-race-fixed-pgsql.log passes all three node races: receipt contention, membership removal, and message edit. It proves actual blocking with pg_blocking_pids and checks the committed document, one state mutation and committed receipt. Full PostgreSQL Evidence after the correction: 34 passed, 1 profile sentinel skipped, 175 assertions. All Composer checks after the correction exited 0.
