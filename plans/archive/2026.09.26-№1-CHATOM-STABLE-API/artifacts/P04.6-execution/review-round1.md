I'll review P04.6 against the item spec, the accepted D-X07 amendment, and the candidate diff, using the attached verification evidence and focused reads of the affected callsites.The spec and accepted carriers are loaded. Next I’ll check the 19 event payloads, wire mappers, dispatch points, and the batch/pagination path against the baseline.## Verdict

One blocker. Non-null `extra_data` is dropped on the message and channel wire.

## Blocker — `extra_data` objects become JSON null

`HasExtraData` casts `extra_data` with `AsArrayObject`. A stored object is an `ArrayObject`, and a SQL null stays null (`packages/core/src/Support/Internal/Models/Concerns/HasExtraData.php`, `AsArrayObject::get`).

Both mappers keep the value only when `is_array()` is true:

```98:101:packages/core/src/Messages/Internal/Views/MessageViewMapper.php
    private function array(mixed $value): ?array
    {
        return is_array($value) ? $value : null;
    }
```

The same helper is in `ChannelViewMapper::array`. `MessageResource` and `ChannelResource` then emit `extraData` as `extra_data`.

Trigger: persist a non-empty `extra_data` on a message or channel, then read it through the resource or the view on `MessageSent` / `ChannelCreated` / `ChannelUpdated` / `ChannelArchived`. `DefaultSpaceModelsTest` already shows the attribute is an `ArrayObject` (`$channel->extra_data->toArray()`).

Consequence: the wire field is `null` instead of the stored object. Null columns stay null, so the golden fixtures (all `"extra_data": null`) still pass.

Repair: convert `Arrayable` / `ArrayObject` with `toArray()` / `getArrayCopy()`, and leave a real null as null. Do not treat every non-array as null. `settings` and `reaction_summary` use the `array` cast and are not affected.

## Checked, no further defect

- All 19 events are `#[Api]`, `final readonly`, and model-free. Payloads match the §4 table. `ReactionAdded` adds `reactionId` per accepted D-X07. None implement `ShouldDispatchAfterCommit`. Dispatch still sits at the original service points, after the space transaction for message edit, delete, and read.
- Broadcasting still defers with `connection($space->connectionName())->afterCommit`. `MessagesRead` loads the channel type through public `Channels::find` in the event space. The reaction event id is `reaction.added:{reactionId}`.
- Forum `onSent` and ranking still gate on `event->space->value`. `onEdited` still scopes by topic lookup. `onDeleted` still deletes by message id. That matches the baseline. The new comments overstate those two checks; behavior does not change.
- Pin, mention, and reaction resources keep row ids, key order, and `MissingValue` when the nested message was not loaded. Raw `reaction_summary` is copied through when it is an array. `notifications` still round-trips boolean via `all` / `none`.
- `findMany` is one space-scoped query, caps at 1000, drops duplicates and absent ids, and keeps request order. `includeContributions: false` on forum and nested pin/mention reads leaves attachments off when the relation is not loaded. Search uses the default full load, as D-X08 specifies.
- `ProjectedCursorPaginator` captures the source next and previous cursors before the rows become views. The focused check covers both directions.

review: cursor/grok-4.7/high findings:1
