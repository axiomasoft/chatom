# Reviewer probes (throwaway tests, removed from the tree; code in the review document)

## PROBE 1: lock statement order (pgsql 17 and mysql 8.4)
edit:      chatom_channels FOR UPDATE -> chatom_messages FOR UPDATE -> chatom_members FOR UPDATE
read.mark: chatom_members FOR UPDATE  -> chatom_messages FOR SHARE / LOCK IN SHARE MODE   (before the fix)

## PROBE 2: same member, same message, edit vs read.mark, two sessions (before the fix)
pgsql:  SQLSTATE[40P01] Deadlock detected (Process 113 waits for ShareLock on transaction 841; blocked by process 112 ...)
mysql:  SQLSTATE[40001] 1213 Deadlock found when trying to get lock; try restarting transaction

## PROBE 3: D20 survives a scope reset (mysql 8.4)
send; forgetScopedInstances(); send; forgetScopedInstances(); host transaction + revoke committed by another session;
send -> NotAMemberException. PASS (no singleton holds a stale SenderAuthorization).

## MUTATION 1: OperationRunner without currentReads (mysql 8.4, EnclosingSnapshotReauthorizeTest)
3 failed (edit, mute, send), 1 passed (replay). Restored with git checkout; tree clean.

## MUTATION 2: StoreReceiptGate without currentReads (mysql 8.4)
EnclosingSnapshotReauthorizeTest 4 passed; tests/Integration/Pipelines 31 passed; tests/Integration/Security 1504 passed -> the mutant SURVIVES (finding F4).

## BYPASS of the stage-persistence arch rule (before the fix)
ArchitectureGateScanner::stagePersistence() returned [] for: $class::query()->lock(true), Message::where()->lock(),
->lock('for update'), $db->select('... for update'), static::query().
