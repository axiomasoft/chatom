# P06.5 realtime recovery

Authoritative snapshot recovery for best-effort realtime. Public HTTP spelling and
TypeScript stay with P07. The checkpoint is not a history cursor and not a read mark.

## Operation

`RecoveryService::snapshot(OperationContext, RecoveryRequest)` reads the panel
connection named by the context. An empty capability map is core-only and still
returns a snapshot. No delivery companion is required.

`disposition=replace` means the client deletes local entities in `replacement`
for that channel and installs the snapshot. `disposition=clear` means the same
deletion with an empty projection: the viewer is not a current member, the
channel is gone, the panel does not own the id, or the context connection is
not the panel connection.

## Distinct fields

| Field | Meaning |
|:--|:--|
| `checkpoint` | Opaque `chatom-recovery.v1.{panel}.{channel}.{unix}`. Schema 1. Fresh for 900 seconds. Identifies this snapshot only. |
| `history_continuation` | Oldest position not included in the bounded message window. Ordinary history paging. |
| `viewer.last_read_position` | Private read mark. Never a sync cursor. |

A presented checkpoint with another schema, panel, or channel yields
`checkpoint_verdict=version_mismatch`. One older than 900 seconds yields
`expired`. Both still return a full replacement. They do not replay a log.

## Race

Subscribe and confirm, buffer durable mutation notices, fetch this snapshot,
apply the snapshot as a replacement, then apply a buffered notice only when its
revision or channel position is newer than the snapshot entity. Drop duplicates
and older revisions. Ignore `presence.*` and `typing.*`. A delete tombstone
omits body and content; a later older edit must not restore them.

## P07 obligations

P07 may add a route and a wire encoding. It must not treat a socket event as
this snapshot, must not put revoked bodies back, and must keep the three fields
above distinct. Fixture families covered here: create, edit, delete, member
revocation, reaction revision, two viewers, foreign panel id, checkpoint
expiry, checkpoint schema mismatch.
