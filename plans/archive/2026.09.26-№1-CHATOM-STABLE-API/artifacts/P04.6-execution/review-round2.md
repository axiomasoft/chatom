I'll verify the round-1 repair against the prior findings and the files you named, without editing or re-running the suite.The round-1 blocker is the `ArrayObject` loss and the mention-load side effect. I’ll read the repaired mappers, the wire test, and the two forum comments.The round-1 blocker and the mention side effect are repaired. No remaining actionable defect.

`extra_data` stays an `AsArrayObject` value (`Illuminate\Database\Eloquent\Casts\ArrayObject` extends `\ArrayObject`). Both mappers copy it with `getArrayCopy()` and leave a real null as null, so a stored object, `[]`, and nested `count` / `[]` / `null` stay distinct on `ChannelView` and `MessageView`. `ChannelCreated` and `MessageSent` are mapped from that copy, and a later write on the model `ArrayObject` does not change the snapshot `ChannelResource` and `MessageResource` emit. `settings` and `reaction_summary` still take the plain `array` path.

An unloaded mention resolves `channel` with `message()->firstOrFail()`, which does not call `setRelation`. `messageView` is set only when `relationLoaded('message')` was already true, so `MentionResource` keeps `MissingValue`. The inbox still eager-loads `message` and `mapMany` still projects one batch per space.

The RED log fails on the live nested payload (`null` versus that array) and on `relationLoaded('message')` becoming true. The GREEN log is 6 passed, 56 assertions. Forum `onEdited` and `onDeleted` comments now match topic-store projection and delete-by-message-id. This delta does not change a public signature.

review: cursor/grok-4.7/high GREEN
