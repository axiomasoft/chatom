Continue the SAME independent read-only review. Previous run was cancelled by max-turns before your final verdict, so no acceptance was inferred. You already have the original item/code/tests/validation packet. Below are additional sources for the uncertainties you mentioned. Product byte digests are unchanged. Finish the review using the provided evidence and return the actual final verdict GREEN or findings:N, with severity/path/line/scenario. Do not request tools or invent source observations. The commit/dispatch loss window is explicitly accepted/documented for this item (no durable inbox); handlers bypassing the AgentReply port are host code outside this SPI reply guarantee; do not relabel those accepted scope exclusions as new blocking requirements. Review factual implementations of the included behavior. You may note real Minor documentation issues if demonstrated. Output final review now, no progress update.

### SUPPLEMENTAL SOURCE packages/core/src/Channels/Internal/Contracts/ChannelRepository.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Chatom\Channels\Internal\Contracts;
6: 
7: use Chatom\Actors\Data\ActorRef;
8: use Chatom\Channels\Internal\Data\ChannelTransitionResult;
9: use Chatom\Channels\Models\Channel;
10: use Chatom\Members\Enums\MemberRole;
11: use Chatom\Members\Internal\Data\MembershipTransitionContext;
12: use Chatom\Members\Internal\Data\MembershipTransitionResult;
13: use Chatom\Members\Models\ChannelMember;
14: use Chatom\Messages\Models\Message;
15: use Chatom\ReadState\Internal\Data\ReadWatermarkAdvanceResult;
16: use DateTimeInterface;
17: use Illuminate\Contracts\Pagination\CursorPaginator;
18: use Illuminate\Support\Collection;
19: 
20: /**
21:  * Read/store access to channels and the membership lookups the send pipeline
22:  * needs, resolved space-aware (D3/D13): models and physical tables come from the
23:  * space map. The optional $space argument selects the space; null resolves the
24:  * default space through the central SpaceRegistry.
25:  */
26: interface ChannelRepository
27: {
28:     /**
29:      * Persist a new channel from already-validated attributes. Stays inside the
30:      * caller's transaction and dispatches no events.
31:      *
32:      * @param  array<string, mixed>  $attributes
33:      */
34:     public function create(array $attributes, ?string $space = null): Channel;
35: 
36:     /**
37:      * Apply a partial update to a channel and return it refreshed. Stays inside
38:      * the caller's transaction and dispatches no events.
39:      *
40:      * @param  array<string, mixed>  $attributes
41:      */
42:     public function update(Channel $channel, array $attributes): Channel;
43: 
44:     /**
45:      * Soft-delete a channel: the default space's Channel model uses SoftDeletes,
46:      * so delete() stamps deleted_at and keeps the row recoverable (consistent with
47:      * messages). Stays inside the caller's transaction and dispatches no events.
48:      */
49:     public function delete(Channel $channel): void;
50: 
51:     /** Lock a channel, including a tombstone, for an intent-changing mutation. */
52:     public function lockChannelTransition(string $channelId, ?string $space = null): Channel;
53: 
54:     /**
55:      * Compare-and-swap mutable columns on an already locked channel.
56:      *
57:      * @param  array<string, mixed>  $attributes
58:      */
59:     public function transitionChannelUpdate(Channel $channel, array $attributes, int $expectedRevision): ChannelTransitionResult;
60: 
61:     /** Compare-and-swap a soft deletion on an already locked channel. */
62:     public function transitionChannelDelete(Channel $channel, int $expectedRevision): ChannelTransitionResult;
63: 
64:     /**
65:      * Look up a channel by its key within a space, or null when absent.
66:      */
67:     public function find(string $id, ?string $space = null): ?Channel;
68: 
69:     /**
70:      * Look up a channel including a soft-deleted tombstone. Authorization of a
71:      * repeated delete must still see the row the first delete already hid.
72:      */
73:     public function findIncludingTrashed(string $id, ?string $space = null): ?Channel;
74: 
75:     /**
76:      * Cursor-paginated active channels an actor belongs to, newest-activity
77:      * first. Archived channels are excluded unless $includeArchived is set.
78:      *
79:      * @return CursorPaginator<int, Channel>
80:      */
81:     public function paginateForUser(
82:         ActorRef $userId,
83:         ?string $type = null,
84:         bool $includeArchived = false,
85:         ?string $cursor = null,
86:         int $limit = 50,
87:         ?string $space = null,
88:     ): CursorPaginator;
89: 
90:     /**
91:      * Cursor-paginated active roster of a channel (CH-107). Never materialises
92:      * the full membership set; the page bound is the pagination limit.
93:      *
94:      * @return CursorPaginator<int, ChannelMember>
95:      */
96:     public function paginateMembers(
97:         string $channelId,
98:         ?string $cursor = null,
99:         int $limit = 50,
100:         ?string $space = null,
101:     ): CursorPaginator;
102: 
103:     /**
104:      * Unread messages across every active membership of an actor, as one
105:      * statement (CH-107 / QRY-UNREAD). Does not pluck memberships then count
106:      * per channel.
107:      */
108:     public function totalUnreadForUser(ActorRef $userId, ?string $space = null): int;
109: 
110:     /**
111:      * Lock the channel row and the target membership row (when present) for update.
112:      * Must run inside the caller's space transaction.
113:      */
114:     public function lockMembershipTransition(
115:         string $channelId,
116:         ActorRef $userId,
117:         ?string $space = null,
118:     ): MembershipTransitionContext;
119: 
120:     /**
121:      * Lock the channel row for a send or message mutation. Must run inside the
122:      * caller's space transaction before the D19 receipt savepoint work.
123:      */
124:     public function lockChannelForSend(string $channelId, ?string $space = null): Channel;
125: 
126:     /**
127:      * Advance last_message_id/at when the candidate has a greater position (D20).
128:      */
129:     public function projectLastMessageIfNewer(Channel $channel, Message $message): void;
130: 
131:     /**
132:      * Add or rejoin a seat at the named role under an already-locked context.
133:      */
134:     public function transitionMembershipAdd(
135:         MembershipTransitionContext $context,
136:         MemberRole $role,
137:         bool $bootstrap = false,
138:     ): MembershipTransitionResult;
139: 
140:     /**
141:      * Soft-remove an active seat under an already-locked context.
142:      */
143:     public function transitionMembershipRemove(
144:         MembershipTransitionContext $context,
145:     ): MembershipTransitionResult;
146: 
147:     /**
148:      * Change role when the expected membership revision matches (D14).
149:      */
150:     public function transitionMembershipRole(
151:         MembershipTransitionContext $context,
152:         MemberRole $role,
153:         int $expectedRevision,
154:     ): MembershipTransitionResult;
155: 
156:     /**
157:      * Set or clear mute under an already-locked context.
158:      */
159:     public function transitionMembershipMute(
160:         MembershipTransitionContext $context,
161:         ?DateTimeInterface $until,
162:     ): MembershipTransitionResult;
163: 
164:     /**
165:      * Add an actor as an active member (or reactivate a previously-left one),
166:      * idempotently. Returns the active membership row.
167:      *
168:      * @deprecated Prefer transitionMembershipAdd inside SpaceTransaction via ChannelService.
169:      */
170:     public function addMember(
171:         string $channelId,
172:         ActorRef $userId,
173:         MemberRole $role,
174:         ?string $space = null,
175:     ): ChannelMember;
176: 
177:     /**
178:      * Soft-remove an actor's active membership (sets left_at). Idempotent: a
179:      * non-member is a no-op.
180:      */
181:     public function removeMember(string $channelId, ActorRef $userId, ?string $space = null): void;
182: 
183:     /**
184:      * Set the role of an active member and return the refreshed row.
185:      */
186:     public function updateMemberRole(
187:         string $channelId,
188:         ActorRef $userId,
189:         MemberRole $role,
190:         ?string $space = null,
191:     ): ChannelMember;
192: 
193:     /**
194:      * Set (or clear, with null) an active member's muted_until and return the
195:      * refreshed row.
196:      */
197:     public function setMemberMute(
198:         string $channelId,
199:         ActorRef $userId,
200:         ?DateTimeInterface $until,
201:         ?string $space = null,
202:     ): ChannelMember;
203: 
204:     /**
205:      * The canonical direct (1:1) channel for an ordered member pair, or
206:      * null (D15: a deterministic id keeps one channel per pair).
207:      */
208:     public function findDirectChannel(string $channelId, ?string $space = null): ?Channel;
209: 
210:     /**
211:      * Active channels an actor belongs to, newest-activity first.
212:      *
213:      * @return Collection<int, Channel>
214:      */
215:     public function getForUser(ActorRef $userId, ?string $space = null): Collection;
216: 
217:     /**
218:      * Mark a channel archived (soft archive via archived_at).
219:      */
220:     public function archive(Channel $channel): void;
221: 
222:     /**
223:      * The active membership of an actor in a channel, or null when they are not
224:      * a current member (left_at is null = active).
225:      */
226:     public function memberOf(string $channelId, ActorRef $userId, ?string $space = null): ?ChannelMember;
227: 
228:     /**
229:      * Every active membership of a channel (left_at is null). Used by presence
230:      * and readBy. Roster pages must use paginateMembers (CH-107).
231:      *
232:      * @return Collection<int, ChannelMember>
233:      */
234:     public function activeMembers(string $channelId, ?string $space = null): Collection;
235: 
236:     /**
237:      * Every active membership held by an actor across channels (left_at is null).
238:      * Total-unread uses totalUnreadForUser; this remains a bounded lookup for
239:      * callers that already have a small actor roster.
240:      *
241:      * @return Collection<int, ChannelMember>
242:      */
243:     public function membershipsOf(ActorRef $userId, ?string $space = null): Collection;
244: 
245:     /**
246:      * Advance a member's watermark to a message and reset their unread counter.
247:      * Stamps last_read_at; stays inside the caller's transaction.
248:      */
249:     public function markMemberRead(
250:         ChannelMember $member,
251:         string $lastReadMessageId,
252:         DateTimeInterface $readAt,
253:     ): ChannelMember;
254: 
255:     /**
256:      * Lock the viewer's active membership row for read.mark (no channel lock).
257:      */
258:     public function lockMemberForReadMark(
259:         string $channelId,
260:         ActorRef $userId,
261:         ?string $space = null,
262:     ): ?ChannelMember;
263: 
264:     /**
265:      * Atomically advance last_read_position only when the candidate is greater.
266:      */
267:     public function advanceReadWatermark(
268:         ChannelMember $member,
269:         int $targetPosition,
270:         string $lastReadMessageId,
271:         DateTimeInterface $readAt,
272:         ?string $space = null,
273:     ): ReadWatermarkAdvanceResult;
274: 
275:     /**
276:      * Whether an actor is an active member of a channel.
277:      */
278:     public function isMember(string $channelId, ActorRef $userId, ?string $space = null): bool;
279: 
280:     /**
281:      * The role an actor holds in a channel, or null when they are not a member.
282:      */
283:     public function roleOf(string $channelId, ActorRef $userId, ?string $space = null): ?MemberRole;
284: 
285:     /**
286:      * Ids of active members of a channel who have notifications enabled,
287:      * excluding the given actor. Drives offline push fan-out.
288:      *
289:      * @return Collection<int, string|int>
290:      */
291:     public function notifiableMemberIds(string $channelId, ActorRef $exceptUserId, ?string $space = null): Collection;
292: }

### SUPPLEMENTAL SOURCE packages/core/src/Channels/Internal/Persistence/EloquentChannelRepository.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Chatom\Channels\Internal\Persistence;
6: 
7: use Chatom\Actors\Data\ActorRef;
8: use Chatom\Channels\Exceptions\ChannelNotFoundException;
9: use Chatom\Channels\Internal\Contracts\ChannelRepository;
10: use Chatom\Channels\Internal\Data\ChannelTransitionResult;
11: use Chatom\Channels\Internal\Enums\ChannelTransitionCode;
12: use Chatom\Channels\Models\Channel;
13: use Chatom\Configuration\Data\PaginationLimits;
14: use Chatom\Members\Enums\MemberRole;
15: use Chatom\Members\Exceptions\NotAMemberException;
16: use Chatom\Members\Internal\Data\MembershipTransitionContext;
17: use Chatom\Members\Internal\Data\MembershipTransitionResult;
18: use Chatom\Members\Internal\Enums\MembershipTransitionCode;
19: use Chatom\Members\Models\ChannelMember;
20: use Chatom\Messages\Enums\MessageStatus;
21: use Chatom\Messages\Internal\Enums\PositionSource;
22: use Chatom\Messages\Models\Message;
23: use Chatom\ReadState\Internal\Data\ReadWatermarkAdvanceResult;
24: use Chatom\Spaces\Contracts\SpaceTransactions;
25: use Chatom\Spaces\Internal\SpaceRegistry;
26: use DateTimeInterface;
27: use Illuminate\Contracts\Pagination\CursorPaginator;
28: use Illuminate\Database\Eloquent\Builder;
29: use Illuminate\Pagination\Cursor;
30: use Illuminate\Support\Carbon;
31: use Illuminate\Support\Collection;
32: 
33: /**
34:  * Eloquent-backed channel store/read plus the membership lookups the send
35:  * pipeline relies on (AuthorizeSender). Resolved space-aware (D3/D13): channel
36:  * and member model classes come from the space's model map. Opens no
37:  * transactions and dispatches no events.
38:  */
39: final readonly class EloquentChannelRepository implements ChannelRepository
40: {
41:     public function __construct(
42:         private SpaceTransactions $transactions,
43:         private PaginationLimits $pagination,
44:         private SpaceRegistry $spaces,
45:     ) {}
46: 
47:     public function create(array $attributes, ?string $space = null): Channel
48:     {
49:         $channel = $this->channel(space: $space);
50:         $channel->fill([...$attributes, 'revision' => 1]);
51: 
52:         // The list orders by (last_message_at desc, id desc) — both must be
53:         // non-null for cursor pagination to be stable on SQLite and PG. A fresh
54:         // channel has no messages yet, so seed last_message_at from the creation
55:         // time; the first message advances it. This keeps message-less channels
56:         // (e.g. direct rooms) addressable by the cursor.
57:         if ($channel->getAttribute('last_message_at') === null) {
58:             $channel->setAttribute('last_message_at', $channel->freshTimestamp());
59:         }
60: 
61:         $channel->save();
62: 
63:         return $channel;
64:     }
65: 
66:     public function update(Channel $channel, array $attributes): Channel
67:     {
68:         $channel->fill($attributes);
69:         $channel->save();
70: 
71:         return $channel;
72:     }
73: 
74:     public function delete(Channel $channel): void
75:     {
76:         $channel->delete();
77:     }
78: 
79:     public function lockChannelTransition(string $channelId, ?string $space = null): Channel
80:     {
81:         return $this->channel(space: $space)->newQuery()
82:             ->withTrashed()
83:             ->whereKey($channelId)
84:             ->lockForUpdate()
85:             ->first()
86:             ?? throw ChannelNotFoundException::forMessage("Unknown chatom channel [{$channelId}].");
87:     }
88: 
89:     /** @param array<string, mixed> $attributes */
90:     public function transitionChannelUpdate(Channel $channel, array $attributes, int $expectedRevision): ChannelTransitionResult
91:     {
92:         if ($channel->trashed()) {
93:             return ChannelTransitionResult::rejected(ChannelTransitionCode::InvalidIntent);
94:         }
95: 
96:         if ((int) $channel->revision !== $expectedRevision) {
97:             return ChannelTransitionResult::rejected(ChannelTransitionCode::StaleRevision);
98:         }
99: 
100:         $channel->fill($attributes);
101: 
102:         if (! $channel->isDirty()) {
103:             return ChannelTransitionResult::unchanged($channel);
104:         }
105: 
106:         $updated = $channel->newQuery()
107:             ->whereKey($channel->getKey())
108:             ->where('revision', $expectedRevision)
109:             ->whereNull('deleted_at')
110:             ->toBase()->update([
111:                 ...$channel->getDirty(),
112:                 'revision' => $expectedRevision + 1,
113:                 'updated_at' => now(),
114:             ]);
115: 
116:         if ($updated !== 1) {
117:             return ChannelTransitionResult::rejected(ChannelTransitionCode::StaleRevision);
118:         }
119: 
120:         return ChannelTransitionResult::created($channel->fresh() ?? $channel);
121:     }
122: 
123:     public function transitionChannelDelete(Channel $channel, int $expectedRevision): ChannelTransitionResult
124:     {
125:         if ($channel->trashed()) {
126:             return ChannelTransitionResult::unchanged($channel);
127:         }
128: 
129:         if ((int) $channel->revision !== $expectedRevision) {
130:             return ChannelTransitionResult::rejected(ChannelTransitionCode::StaleRevision);
131:         }
132: 
133:         $updated = $channel->newQuery()
134:             ->whereKey($channel->getKey())
135:             ->where('revision', $expectedRevision)
136:             ->whereNull('deleted_at')
137:             ->update([
138:                 'deleted_at' => now(),
139:                 'revision' => $expectedRevision + 1,
140:                 'updated_at' => now(),
141:             ]);
142: 
143:         if ($updated !== 1) {
144:             return ChannelTransitionResult::rejected(ChannelTransitionCode::StaleRevision);
145:         }
146: 
147:         return ChannelTransitionResult::created($channel->newQuery()->withTrashed()->find($channel->getKey()) ?? $channel);
148:     }
149: 
150:     public function find(string $id, ?string $space = null): ?Channel
151:     {
152:         return $this->channel(space: $space)->newQuery()->find($id);
153:     }
154: 
155:     public function findIncludingTrashed(string $id, ?string $space = null): ?Channel
156:     {
157:         return $this->channel(space: $space)->newQuery()->withTrashed()->find($id);
158:     }
159: 
160:     public function paginateForUser(
161:         ActorRef $userId,
162:         ?string $type = null,
163:         bool $includeArchived = false,
164:         ?string $cursor = null,
165:         int $limit = 50,
166:         ?string $space = null,
167:     ): CursorPaginator {
168:         $limit = min($limit, $this->pagination->maxLimit);
169: 
170:         $channel = $this->channel(space: $space);
171: 
172:         $query = $channel->newQuery();
173:         $this->restrictToMemberChannels(query: $query, userId: $userId, space: $space);
174:         $query
175:             ->when($type !== null, fn ($q) => $q->where('type', $type))
176:             ->when(! $includeArchived, fn ($q) => $q->whereNull('archived_at'))
177:             ->orderByDesc('last_message_at')
178:             ->orderByDesc($channel->getKeyName());
179: 
180:         return $query->cursorPaginate(
181:             perPage: $limit,
182:             cursor: $cursor !== null ? Cursor::fromEncoded($cursor) : null,
183:         );
184:     }
185: 
186:     public function paginateMembers(
187:         string $channelId,
188:         ?string $cursor = null,
189:         int $limit = 50,
190:         ?string $space = null,
191:     ): CursorPaginator {
192:         $limit = min($limit, $this->pagination->maxLimit);
193:         $model = $this->member(space: $space);
194: 
195:         return $model->newQuery()
196:             ->where('channel_id', $channelId)
197:             ->whereNull('left_at')
198:             ->orderBy($model->getKeyName())
199:             ->cursorPaginate(
200:                 perPage: $limit,
201:                 cursor: $cursor !== null ? Cursor::fromEncoded($cursor) : null,
202:             );
203:     }
204: 
205:     public function totalUnreadForUser(ActorRef $userId, ?string $space = null): int
206:     {
207:         $member = $this->member(space: $space);
208:         $message = $this->message(space: $space);
209:         $membersTable = $member->getTable();
210:         $messagesTable = $message->getTable();
211: 
212:         return (int) $message->getConnection()->table($messagesTable)
213:             ->join($membersTable, function ($join) use ($membersTable, $messagesTable, $userId): void {
214:                 $join->on("{$membersTable}.channel_id", '=', "{$messagesTable}.channel_id")
215:                     ->where("{$membersTable}.user_type", '=', $userId->type)->where("{$membersTable}.user_id", '=', $userId->id)
216:                     ->whereNull("{$membersTable}.left_at");
217:             })
218:             ->where(fn ($query) => $query->where("{$messagesTable}.sender_type", '!=', $userId->type)->orWhere("{$messagesTable}.sender_id", '!=', $userId->id))
219:             ->where("{$messagesTable}.silent", false)
220:             ->whereNotIn("{$messagesTable}.status", [MessageStatus::Pending->value, MessageStatus::Hidden->value])
221:             ->where("{$messagesTable}.position_source", PositionSource::Commit->value)
222:             ->whereNull("{$messagesTable}.deleted_at")
223:             ->where(function ($query) use ($membersTable, $messagesTable): void {
224:                 $query->whereNull("{$membersTable}.last_read_position")
225:                     ->orWhereColumn("{$messagesTable}.position", '>', "{$membersTable}.last_read_position");
226:             })
227:             ->count();
228:     }
229: 
230:     public function findDirectChannel(string $channelId, ?string $space = null): ?Channel
231:     {
232:         return $this->channel(space: $space)->newQuery()
233:             ->whereKey($channelId)
234:             ->where('type', 'direct')
235:             ->first();
236:     }
237: 
238:     public function getForUser(ActorRef $userId, ?string $space = null): Collection
239:     {
240:         $channel = $this->channel(space: $space);
241:         $query = $channel->newQuery();
242:         $this->restrictToMemberChannels(query: $query, userId: $userId, space: $space);
243: 
244:         return $query
245:             ->orderByDesc('last_message_at')
246:             ->get();
247:     }
248: 
249:     public function archive(Channel $channel): void
250:     {
251:         $channel->forceFill(['archived_at' => now()])->save();
252:     }
253: 
254:     public function memberOf(string $channelId, ActorRef $userId, ?string $space = null): ?ChannelMember
255:     {
256:         return $this->member(space: $space)->newQuery()
257:             ->where('channel_id', $channelId)
258:             ->where('user_type', $userId->type)->where('user_id', $userId->id)
259:             ->whereNull('left_at')
260:             ->first();
261:     }
262: 
263:     public function activeMembers(string $channelId, ?string $space = null): Collection
264:     {
265:         return $this->member(space: $space)->newQuery()
266:             ->where('channel_id', $channelId)
267:             ->whereNull('left_at')
268:             ->get();
269:     }
270: 
271:     public function membershipsOf(ActorRef $userId, ?string $space = null): Collection
272:     {
273:         return $this->member(space: $space)->newQuery()
274:             ->where('user_type', $userId->type)->where('user_id', $userId->id)
275:             ->whereNull('left_at')
276:             ->get();
277:     }
278: 
279:     public function markMemberRead(
280:         ChannelMember $member,
281:         string $lastReadMessageId,
282:         DateTimeInterface $readAt,
283:     ): ChannelMember {
284:         $member->forceFill([
285:             'last_read_message_id' => $lastReadMessageId,
286:             'last_read_at' => $readAt,
287:             'unread_count' => 0,
288:         ])->save();
289: 
290:         return $member;
291:     }
292: 
293:     public function lockMemberForReadMark(
294:         string $channelId,
295:         ActorRef $userId,
296:         ?string $space = null,
297:     ): ?ChannelMember {
298:         return $this->member(space: $space)->newQuery()
299:             ->where('channel_id', $channelId)
300:             ->where('user_type', $userId->type)->where('user_id', $userId->id)
301:             ->whereNull('left_at')
302:             ->lockForUpdate()
303:             ->first();
304:     }
305: 
306:     public function advanceReadWatermark(
307:         ChannelMember $member,
308:         int $targetPosition,
309:         string $lastReadMessageId,
310:         DateTimeInterface $readAt,
311:         ?string $space = null,
312:     ): ReadWatermarkAdvanceResult {
313:         $stored = $member->getAttribute('last_read_position');
314:         $storedPosition = $stored === null ? null : (int) $stored;
315: 
316:         if ($storedPosition !== null && $targetPosition <= $storedPosition) {
317:             return ReadWatermarkAdvanceResult::unchanged($member);
318:         }
319: 
320:         $updated = $this->member(space: $space)->newQuery()
321:             ->whereKey($member->getKey())
322:             ->whereNull('left_at')
323:             ->where(function ($query) use ($targetPosition): void {
324:                 $query->whereNull('last_read_position')
325:                     ->orWhere('last_read_position', '<', $targetPosition);
326:             })
327:             ->update([
328:                 'last_read_position' => $targetPosition,
329:                 'last_read_message_id' => $lastReadMessageId,
330:                 'last_read_at' => $readAt,
331:                 'unread_count' => 0,
332:                 'updated_at' => now(),
333:             ]);
334: 
335:         if ($updated !== 1) {
336:             $member->refresh();
337: 
338:             return ReadWatermarkAdvanceResult::unchanged($member);
339:         }
340: 
341:         $member->refresh();
342: 
343:         return ReadWatermarkAdvanceResult::created($member, $lastReadMessageId);
344:     }
345: 
346:     public function lockMembershipTransition(
347:         string $channelId,
348:         ActorRef $userId,
349:         ?string $space = null,
350:     ): MembershipTransitionContext {
351:         $channel = $this->channel(space: $space)->newQuery()
352:             ->whereKey($channelId)
353:             ->lockForUpdate()
354:             ->first();
355: 
356:         if ($channel === null) {
357:             throw ChannelNotFoundException::forMessage("Unknown chatom channel [{$channelId}].");
358:         }
359: 
360:         $member = $this->member(space: $space)->newQuery()
361:             ->where('channel_id', $channelId)
362:             ->where('user_type', $userId->type)->where('user_id', $userId->id)
363:             ->lockForUpdate()
364:             ->first();
365: 
366:         return new MembershipTransitionContext(
367:             channel: $channel,
368:             userId: $userId,
369:             member: $member,
370:             space: $space,
371:         );
372:     }
373: 
374:     public function lockChannelForSend(string $channelId, ?string $space = null): Channel
375:     {
376:         $channel = $this->channel(space: $space)->newQuery()
377:             ->whereKey($channelId)
378:             ->lockForUpdate()
379:             ->first();
380: 
381:         if ($channel === null) {
382:             throw ChannelNotFoundException::forMessage("Unknown chatom channel [{$channelId}].");
383:         }
384: 
385:         return $channel;
386:     }
387: 
388:     public function projectLastMessageIfNewer(Channel $channel, Message $message): void
389:     {
390:         $position = (int) $message->getAttribute('position');
391:         $space = $channel->chatomSpaceId();
392:         $spaceId = $space;
393:         $lastId = $channel->getAttribute('last_message_id');
394: 
395:         if ($lastId !== null) {
396:             $resolved = $this->spaces->get($spaceId);
397:             /** @var class-string<Message> $class */
398:             $class = $resolved->model('message');
399:             $last = (new $class)->newQuery()->find($lastId);
400: 
401:             if ($last !== null && (int) $last->getAttribute('position') >= $position) {
402:                 return;
403:             }
404:         }
405: 
406:         $channel->forceFill([
407:             'last_message_id' => $message->getKey(),
408:             'last_message_at' => $message->getAttribute('created_at') ?? now(),
409:         ])->save();
410:     }
411: 
412:     public function transitionMembershipAdd(
413:         MembershipTransitionContext $context,
414:         MemberRole $role,
415:         bool $bootstrap = false,
416:     ): MembershipTransitionResult {
417:         if (! $bootstrap && (bool) $context->channel->getAttribute('frozen')) {
418:             return MembershipTransitionResult::rejected(MembershipTransitionCode::Frozen);
419:         }
420: 
421:         $member = $context->member;
422:         $channelId = (string) $context->channel->getKey();
423: 
424:         if (! $member instanceof ChannelMember) {
425:             $member = $this->member(space: $context->space)->newQuery()->create([
426:                 'channel_id' => $channelId,
427:                 'user_type' => $context->userId->type, 'user_id' => $context->userId->id,
428:                 'channel_role' => $role,
429:                 'revision' => 1,
430:                 'joined_at' => now(),
431:                 'notifications' => true,
432:             ]);
433:             $this->projectMemberCount(context: $context);
434: 
435:             return MembershipTransitionResult::created($member);
436:         }
437: 
438:         if ($member->left_at === null) {
439:             if ($member->channel_role === $role) {
440:                 return MembershipTransitionResult::unchanged($member);
441:             }
442: 
443:             return MembershipTransitionResult::rejected(MembershipTransitionCode::InvalidIntent);
444:         }
445: 
446:         $member->forceFill([
447:             'channel_role' => $role,
448:             'left_at' => null,
449:             'joined_at' => now(),
450:         ])->save();
451:         $this->projectMemberCount(context: $context);
452: 
453:         return MembershipTransitionResult::created($member);
454:     }
455: 
456:     public function transitionMembershipRemove(
457:         MembershipTransitionContext $context,
458:     ): MembershipTransitionResult {
459:         if ((bool) $context->channel->getAttribute('frozen')) {
460:             return MembershipTransitionResult::rejected(MembershipTransitionCode::Frozen);
461:         }
462: 
463:         $member = $context->member;
464: 
465:         if (! $member instanceof ChannelMember || $member->left_at !== null) {
466:             return MembershipTransitionResult::unchanged($member);
467:         }
468: 
469:         if ($member->channel_role === MemberRole::Owner && $this->activeOwnerCount(context: $context) <= 1) {
470:             return MembershipTransitionResult::rejected(MembershipTransitionCode::InvalidIntent);
471:         }
472: 
473:         $member->forceFill(['left_at' => now()])->save();
474:         $this->projectMemberCount(context: $context);
475: 
476:         return MembershipTransitionResult::created($member);
477:     }
478: 
479:     public function transitionMembershipRole(
480:         MembershipTransitionContext $context,
481:         MemberRole $role,
482:         int $expectedRevision,
483:     ): MembershipTransitionResult {
484:         if ((bool) $context->channel->getAttribute('frozen')) {
485:             return MembershipTransitionResult::rejected(MembershipTransitionCode::Frozen);
486:         }
487: 
488:         $member = $context->member;
489: 
490:         if (! $member instanceof ChannelMember || $member->left_at !== null) {
491:             return MembershipTransitionResult::rejected(MembershipTransitionCode::InvalidIntent);
492:         }
493: 
494:         if ((int) $member->revision !== $expectedRevision) {
495:             return MembershipTransitionResult::rejected(MembershipTransitionCode::StaleRevision);
496:         }
497: 
498:         if ($member->channel_role === $role) {
499:             return MembershipTransitionResult::unchanged($member);
500:         }
501: 
502:         if ($member->channel_role === MemberRole::Owner
503:             && $role !== MemberRole::Owner
504:             && $this->activeOwnerCount(context: $context) <= 1) {
505:             return MembershipTransitionResult::rejected(MembershipTransitionCode::InvalidIntent);
506:         }
507: 
508:         $previous = $member->channel_role;
509:         $member->forceFill([
510:             'channel_role' => $role,
511:             'revision' => $expectedRevision + 1,
512:         ])->save();
513: 
514:         return MembershipTransitionResult::created(member: $member, previousRole: $previous);
515:     }
516: 
517:     public function transitionMembershipMute(
518:         MembershipTransitionContext $context,
519:         ?DateTimeInterface $until,
520:     ): MembershipTransitionResult {
521:         if ((bool) $context->channel->getAttribute('frozen')) {
522:             return MembershipTransitionResult::rejected(MembershipTransitionCode::Frozen);
523:         }
524: 
525:         $member = $context->member;
526: 
527:         if (! $member instanceof ChannelMember || $member->left_at !== null) {
528:             return MembershipTransitionResult::rejected(MembershipTransitionCode::InvalidIntent);
529:         }
530: 
531:         $normalized = $until instanceof DateTimeInterface ? Carbon::instance($until) : null;
532: 
533:         if ($member->muted_until == $normalized) {
534:             return MembershipTransitionResult::unchanged($member);
535:         }
536: 
537:         $member->forceFill(['muted_until' => $normalized])->save();
538: 
539:         return MembershipTransitionResult::created($member);
540:     }
541: 
542:     public function addMember(
543:         string $channelId,
544:         ActorRef $userId,
545:         MemberRole $role,
546:         ?string $space = null,
547:     ): ChannelMember {
548:         $context = $this->lockMembershipTransition(
549:             channelId: $channelId,
550:             userId: $userId,
551:             space: $space,
552:         );
553:         $result = $this->transitionMembershipAdd(context: $context, role: $role);
554: 
555:         if ($result->code === MembershipTransitionCode::InvalidIntent && $context->member instanceof ChannelMember) {
556:             return $context->member->fresh() ?? $context->member;
557:         }
558: 
559:         if (! $result->member instanceof ChannelMember) {
560:             throw NotAMemberException::forMessage(
561:                 "Membership add for [{$userId}] in channel [{$channelId}] was rejected [{$result->code->value}].",
562:             );
563:         }
564: 
565:         return $result->member;
566:     }
567: 
568:     public function removeMember(string $channelId, ActorRef $userId, ?string $space = null): void
569:     {
570:         $context = $this->lockMembershipTransition(
571:             channelId: $channelId,
572:             userId: $userId,
573:             space: $space,
574:         );
575:         $this->transitionMembershipRemove(context: $context);
576:     }
577: 
578:     /**
579:      * Set channels.member_count to the authoritative active roster size under the lock.
580:      */
581:     private function projectMemberCount(MembershipTransitionContext $context): void
582:     {
583:         $channelId = (string) $context->channel->getKey();
584:         $active = $this->member(space: $context->space)->newQuery()
585:             ->where('channel_id', $channelId)
586:             ->whereNull('left_at')
587:             ->count();
588: 
589:         $context->channel->forceFill(['member_count' => $active])->save();
590:     }
591: 
592:     private function activeOwnerCount(MembershipTransitionContext $context): int
593:     {
594:         return $this->member(space: $context->space)->newQuery()
595:             ->where('channel_id', $context->channel->getKey())
596:             ->whereNull('left_at')
597:             ->where('channel_role', MemberRole::Owner)
598:             ->count();
599:     }
600: 
601:     public function updateMemberRole(
602:         string $channelId,
603:         ActorRef $userId,
604:         MemberRole $role,
605:         ?string $space = null,
606:     ): ChannelMember {
607:         $context = $this->lockMembershipTransition(
608:             channelId: $channelId,
609:             userId: $userId,
610:             space: $space,
611:         );
612: 
613:         if (! $context->member instanceof ChannelMember) {
614:             throw NotAMemberException::forMessage(
615:                 "Actor [{$userId}] is not an active member of channel [{$channelId}].",
616:             );
617:         }
618: 
619:         $result = $this->transitionMembershipRole(
620:             context: $context,
621:             role: $role,
622:             expectedRevision: (int) $context->member->revision,
623:         );
624: 
625:         if (! $result->member instanceof ChannelMember) {
626:             throw NotAMemberException::forMessage(
627:                 "Role change for [{$userId}] in channel [{$channelId}] was rejected [{$result->code->value}].",
628:             );
629:         }
630: 
631:         return $result->member;
632:     }
633: 
634:     public function setMemberMute(
635:         string $channelId,
636:         ActorRef $userId,
637:         ?DateTimeInterface $until,
638:         ?string $space = null,
639:     ): ChannelMember {
640:         $context = $this->lockMembershipTransition(
641:             channelId: $channelId,
642:             userId: $userId,
643:             space: $space,
644:         );
645:         $result = $this->transitionMembershipMute(context: $context, until: $until);
646: 
647:         if (! $result->member instanceof ChannelMember) {
648:             throw NotAMemberException::forMessage(
649:                 "Mute for [{$userId}] in channel [{$channelId}] was rejected [{$result->code->value}].",
650:             );
651:         }
652: 
653:         return $result->member;
654:     }
655: 
656:     public function isMember(string $channelId, ActorRef $userId, ?string $space = null): bool
657:     {
658:         return $this->memberOf(channelId: $channelId, userId: $userId, space: $space) instanceof ChannelMember;
659:     }
660: 
661:     public function roleOf(string $channelId, ActorRef $userId, ?string $space = null): ?MemberRole
662:     {
663:         return $this->memberOf(channelId: $channelId, userId: $userId, space: $space)?->channel_role;
664:     }
665: 
666:     public function notifiableMemberIds(string $channelId, ActorRef $exceptUserId, ?string $space = null): Collection
667:     {
668:         return $this->member(space: $space)->newQuery()
669:             ->where('channel_id', $channelId)
670:             ->whereNull('left_at')
671:             ->where('notifications', true)
672:             ->where(fn ($query) => $query->where('user_type', '!=', $exceptUserId->type)->orWhere('user_id', '!=', $exceptUserId->id))
673:             ->pluck('user_id');
674:     }
675: 
676:     /**
677:      * Restrict a channel query to rows the actor currently occupies without
678:      * plucking membership ids into PHP (CH-107).
679:      *
680:      * @param  Builder<Channel>  $query
681:      */
682:     private function restrictToMemberChannels(Builder $query, ActorRef $userId, ?string $space): void
683:     {
684:         $channel = $this->channel(space: $space);
685:         $member = $this->member(space: $space);
686:         $channelsTable = $channel->getTable();
687:         $membersTable = $member->getTable();
688:         $key = $channel->getKeyName();
689: 
690:         $query->whereExists(function ($sub) use ($channelsTable, $membersTable, $key, $userId): void {
691:             $sub->selectRaw('1')
692:                 ->from($membersTable)
693:                 ->whereColumn("{$membersTable}.channel_id", "{$channelsTable}.{$key}")
694:                 ->where("{$membersTable}.user_type", $userId->type)->where("{$membersTable}.user_id", $userId->id)
695:                 ->whereNull("{$membersTable}.left_at");
696:         });
697:     }
698: 
699:     private function channel(?string $space): Channel
700:     {
701:         $resolved = $this->spaces->get($space ?? 'default');
702: 
703:         /** @var class-string<Channel> $class */
704:         $class = $resolved->model('channel');
705:         $channel = new $class;
706:         $this->transactions->assertSame(space: $resolved->spaceId(), model: $channel);
707: 
708:         return $channel;
709:     }
710: 
711:     private function member(?string $space): ChannelMember
712:     {
713:         $resolved = $this->spaces->get($space ?? 'default');
714: 
715:         /** @var class-string<ChannelMember> $class */
716:         $class = $resolved->model('member');
717:         $member = new $class;
718:         $this->transactions->assertSame(space: $resolved->spaceId(), model: $member);
719: 
720:         return $member;
721:     }
722: 
723:     private function message(?string $space): Message
724:     {
725:         $resolved = $this->spaces->get($space ?? 'default');
726: 
727:         /** @var class-string<Message> $class */
728:         $class = $resolved->model('message');
729:         $message = new $class;
730:         $this->transactions->assertSame(space: $resolved->spaceId(), model: $message);
731: 
732:         return $message;
733:     }
734: }

### SUPPLEMENTAL SOURCE packages/core/src/Messages/Internal/Services/MessagesApi.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Chatom\Messages\Internal\Services;
6: 
7: use Chatom\Actors\Contracts\ActorDirectory;
8: use Chatom\Channels\Exceptions\ChannelNotFoundException;
9: use Chatom\Channels\Internal\Services\ChannelService;
10: use Chatom\Documents\Internal\Services\PlainTextRenderer;
11: use Chatom\Messages\Contracts\Messages;
12: use Chatom\Messages\Data\DeleteMessage;
13: use Chatom\Messages\Data\EditMessage;
14: use Chatom\Messages\Data\FindMessage;
15: use Chatom\Messages\Data\FindMessages;
16: use Chatom\Messages\Data\MessageHistory;
17: use Chatom\Messages\Data\MessageId;
18: use Chatom\Messages\Data\MessageView;
19: use Chatom\Messages\Data\SendMessage;
20: use Chatom\Messages\Data\SendMessageResult;
21: use Chatom\Messages\Exceptions\MessageNotFoundException;
22: use Chatom\Messages\Internal\Contracts\MessageRepository;
23: use Chatom\Messages\Internal\Data\EditMessageInput;
24: use Chatom\Messages\Internal\Data\SendMessageInput;
25: use Chatom\Messages\Internal\Persistence\MessageBatchReader;
26: use Chatom\Messages\Internal\Views\MessageViewMapper;
27: use Chatom\Messages\Models\Message;
28: use Chatom\Spaces\Internal\SpaceRegistry;
29: use Chatom\Spaces\Space;
30: use Chatom\Support\Data\Page;
31: use Chatom\Support\Internal\Views\PageMapper;
32: 
33: final readonly class MessagesApi implements Messages
34: {
35:     public function __construct(
36:         private MessageService $messages,
37:         private MessageRepository $repository,
38:         private ChannelService $channels,
39:         private ActorDirectory $actors,
40:         private SpaceRegistry $spaces,
41:         private PlainTextRenderer $plainText,
42:         private MessageViewMapper $views,
43:         private MessageBatchReader $batch,
44:     ) {}
45: 
46:     public function send(SendMessage $command): SendMessageResult
47:     {
48:         $space = $this->space($command->space?->value);
49:         $outcome = $this->messages->sendWithReceipt(new SendMessageInput(
50:             channelId: $command->channel->value,
51:             sender: $this->actors->resolve($command->sender),
52:             body: $this->plainText->render($command->content),
53:             content: $command->content,
54:             type: $command->type,
55:             space: $space->getId(),
56:             replyToId: $command->replyTo?->value,
57:             parentId: $command->parent?->value,
58:             contributions: $command->contributions,
59:             extraData: $command->extraData,
60:             clientMessageId: $command->clientMessageId,
61:             silent: $command->silent,
62:         ));
63: 
64:         return new SendMessageResult(
65:             message: $this->views->map($outcome->message, $space),
66:             receipt: $outcome->code,
67:         );
68:     }
69: 
70:     public function edit(EditMessage $command): MessageView
71:     {
72:         $space = $this->space($command->space?->value);
73:         $message = $this->message($command->message->value, $space);
74:         $edited = $this->messages->edit(
75:             message: $message,
76:             data: new EditMessageInput(
77:                 body: $this->plainText->render($command->content),
78:                 content: $command->content,
79:                 extraData: $command->extraData,
80:                 expectedRevision: $command->expectedRevision,
81:             ),
82:             actor: $this->actors->resolve($command->actor),
83:         );
84: 
85:         return $this->views->map($edited, $space);
86:     }
87: 
88:     public function delete(DeleteMessage $command): void
89:     {
90:         $space = $this->space($command->space?->value);
91:         $this->messages->delete(
92:             message: $this->message($command->message->value, $space),
93:             actor: $this->actors->resolve($command->actor),
94:             scope: $command->scope,
95:             expectedRevision: $command->expectedRevision,
96:         );
97:     }
98: 
99:     public function find(FindMessage $query): MessageView
100:     {
101:         $space = $this->space($query->space?->value);
102: 
103:         return $this->views->map($this->message($query->message->value, $space), $space, loadContributions: $query->includeContributions);
104:     }
105: 
106:     public function history(MessageHistory $query): Page
107:     {
108:         $space = $this->space($query->space?->value);
109:         $channel = $this->channels->find($query->channel->value, $space->getId())
110:             ?? throw ChannelNotFoundException::forMessage("Unknown chatom channel [{$query->channel->value}].");
111:         $page = $this->messages->history($channel, $query->cursor, $query->limit);
112:         $views = $this->views->mapMany($page->items(), $space);
113: 
114:         return PageMapper::fromCursor($page, fn (Message $message): MessageView => $views[(string) $message->getKey()]);
115:     }
116: 
117:     public function findMany(FindMessages $query): array
118:     {
119:         $space = $this->space($query->space?->value);
120:         $ids = array_values(array_unique(array_map(static fn (MessageId $id): string => $id->value, $query->messages)));
121:         $views = $this->views->mapMany($this->batch->findMany($ids, $space), $space, $query->includeContributions);
122:         $ordered = [];
123:         foreach ($ids as $id) {
124:             if (isset($views[$id])) {
125:                 $ordered[] = $views[$id];
126:             }
127:         }
128: 
129:         return $ordered;
130:     }
131: 
132:     private function message(string $id, Space $space): Message
133:     {
134:         return $this->repository->find($id, $space->getId())
135:             ?? throw MessageNotFoundException::forMessage("Unknown chatom message [{$id}].");
136:     }
137: 
138:     private function space(?string $id): Space
139:     {
140:         return $this->spaces->get($id ?? 'default');
141:     }
142: }

### SUPPLEMENTAL SOURCE packages/core/src/Messages/Internal/Services/MessageService.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Chatom\Messages\Internal\Services;
6: 
7: use Chatom\Actors\Contracts\Actor;
8: use Chatom\Channels\Internal\Contracts\ChannelRepository;
9: use Chatom\Channels\Models\Channel;
10: use Chatom\Configuration\Data\PaginationLimits;
11: use Chatom\Messages\Enums\DeleteScope;
12: use Chatom\Messages\Exceptions\MessageRejectedException;
13: use Chatom\Messages\Exceptions\MessageTransitionException;
14: use Chatom\Messages\Internal\Contracts\MessageRepository;
15: use Chatom\Messages\Internal\Data\DeleteMessageInput;
16: use Chatom\Messages\Internal\Data\EditMessageInput;
17: use Chatom\Messages\Internal\Data\SendMessageInput;
18: use Chatom\Messages\Internal\Enums\MessageTransitionCode;
19: use Chatom\Messages\Models\Message;
20: use Chatom\Messages\Pipeline\SentMessage;
21: use Chatom\Operations\Exceptions\ReceiptConflictException;
22: use Chatom\Operations\Internal\Data\MessageSendResult;
23: use Chatom\Operations\Internal\Data\MessageTransitionResult;
24: use Chatom\Operations\Internal\Pipeline\Facts\TransitionOutcome;
25: use Chatom\Operations\Internal\Pipeline\OperationRunner;
26: use Chatom\Operations\Internal\Pipeline\OperationStarts;
27: use Chatom\Operations\Internal\Pipeline\ReceiptVerdict;
28: use Chatom\Operations\Internal\Services\ReceiptRetention;
29: use Chatom\Plugins\Internal\PluginContributions;
30: use Chatom\Spaces\Contracts\SpaceTransactions;
31: use Chatom\Spaces\Internal\SpaceRegistry;
32: use Chatom\Spaces\Space;
33: use Chatom\Telemetry\Signals;
34: use Illuminate\Contracts\Pagination\CursorPaginator;
35: use Throwable;
36: 
37: /** Runs message commands and returns their domain results. */
38: final readonly class MessageService
39: {
40:     public function __construct(
41:         private SpaceTransactions $transactions,
42:         private PaginationLimits $pagination,
43:         private OperationRunner $runner,
44:         private OperationStarts $starts,
45:         private ChannelRepository $channels,
46:         private MessageRepository $messages,
47:         private SpaceRegistry $spaces,
48:         private ReceiptRetention $retention,
49:         private Signals $signals,
50:     ) {}
51: 
52:     public function send(SendMessageInput $data): Message
53:     {
54:         return $this->sendWithReceipt($data)->message;
55:     }
56: 
57:     public function sendWithReceipt(SendMessageInput $data): MessageSendResult
58:     {
59:         try {
60:             $operation = $this->runner->run($this->starts->for(
61:                 operation: 'message.send',
62:                 space: $this->spaces->get($data->space ?? 'default'),
63:                 actor: $data->sender,
64:                 command: $data,
65:                 channelType: $this->channels->find(id: $data->channelId, space: $data->space)?->type,
66:             ));
67:         } catch (ReceiptConflictException $exception) {
68:             $this->signals->sendOutcome(operation: 'message.send', outcome: 'conflict');
69: 
70:             throw $exception;
71:         } catch (Throwable $exception) {
72:             $this->signals->sendOutcome(operation: 'message.send', outcome: 'rejected');
73: 
74:             throw $exception;
75:         }
76: 
77:         $verdict = $operation->get(ReceiptVerdict::class);
78:         $this->signals->sendOutcome(operation: 'message.send', outcome: $verdict->code->value);
79:         $normalized = $operation->command();
80:         assert($normalized instanceof SendMessageInput);
81: 
82:         return new MessageSendResult(
83:             message: $operation->get(SentMessage::class)->message,
84:             code: $verdict->code,
85:             data: $normalized,
86:         );
87:     }
88: 
89:     /**
90:      * Edit a message: re-validate the canonical `content` document and re-derive
91:      * the plaintext `body` through the SAME DocumentValidator + PlainTextRenderer
92:      * the send path uses, then update BOTH `content` and `body` (and optionally
93:      * extra data) atomically — so the canonical doc never desyncs from the derived
94:      * plaintext that search/notifications read. A plain-string edit is wrapped into
95:      * a single-paragraph document by EditMessageRequest (back-compat). Stamps
96:      * edited_at and fires MessageEdited.
97:      *
98:      * The same size/node bounds the send path applies (FIX 2) hold here, because
99:      * the reused DocumentValidator enforces them inside validate().
100:      *
101:      * Extension child rows are RECONCILED to the edited document inside the same
102:      * transaction (review finding #3): new stateful instanceIds get a child row,
103:      * existing ones are refreshed, and a row whose instanceId no longer appears in
104:      * the document is DELETED — so an edit that removes an extension cleans up its
105:      * row. The per-node write reuses the SAME ExtensionChildWriter the send Project stage
106:      * (AttachNodes) drives, never a duplicate.
107:      *
108:      * TODO(realtime-slice): the message.updated broadcast still carries only the
109:      * derived `body`; add the `content` document to the payload there (DEFER #4 —
110:      * belongs to the realtime/render slice, not this content boundary).
111:      *
112:      * @throws MessageRejectedException
113:      */
114:     public function edit(Message $message, EditMessageInput $data, Actor $actor): Message
115:     {
116:         $space = $this->spaces->get($this->spaceOf($message));
117:         $operation = $this->runner->run($this->starts->for(
118:             operation: 'message.edit', space: $space, actor: $actor,
119:             command: $data->forOperation($message, $actor, $space->getId()),
120:             channelType: $this->channels->find(id: (string) $message->getAttribute('channel_id'), space: $space->getId())?->type,
121:         ));
122:         $result = $operation->get(TransitionOutcome::class)->result;
123:         assert($result instanceof MessageTransitionResult);
124: 
125:         return $this->finishMessageMutation(message: $message, result: $result);
126:     }
127: 
128:     /**
129:      * Soft-delete a message at the given scope (self-only vs everyone) and fire
130:      * MessageDeleted carrying the actor and scope so listeners fan out correctly.
131:      */
132:     public function delete(Message $message, Actor $actor, DeleteScope $scope, int $expectedRevision): void
133:     {
134:         $space = $this->spaces->get($this->spaceOf($message));
135:         $operation = $this->runner->run($this->starts->for(
136:             operation: 'message.delete', space: $space, actor: $actor,
137:             command: new DeleteMessageInput(messageId: (string) $message->getKey(), channelId: (string) $message->getAttribute('channel_id'), space: $space->getId(), actor: $actor, scope: $scope, expectedRevision: $expectedRevision),
138:             channelType: $this->channels->find(id: (string) $message->getAttribute('channel_id'), space: $space->getId())?->type,
139:         ));
140:         $result = $operation->get(TransitionOutcome::class)->result;
141:         assert($result instanceof MessageTransitionResult);
142:         $deleted = $this->finishMessageMutation($message, $result);
143:         $message->setRawAttributes($deleted->getAttributes(), true);
144:     }
145: 
146:     /**
147:      * Remove the message row. The receipt stays so the same key cannot create
148:      * another message. Replay is not_found (D09); the body is not returned.
149:      */
150:     public function purge(Message $message): void
151:     {
152:         $space = $this->spaces->get($this->spaceOf($message));
153: 
154:         $messageId = (string) $message->getKey();
155: 
156:         $this->transactions->run($space->spaceId(), function () use ($message, $space, $messageId): void {
157:             $members = app(PluginContributions::class)->purgeMembers();
158: 
159:             // Every member vetoes before any member removes irreversible data (stored blobs).
160:             foreach ($members as $member) {
161:                 if ($member->blocksPurge($space, $messageId)) {
162:                     throw new MessageRejectedException(reason: 'purge_blocked');
163:                 }
164:             }
165: 
166:             foreach ($members as $member) {
167:                 $member->purge($space, $message);
168:             }
169:             $this->retention->mark(
170:                 space: $space,
171:                 resourceType: 'message',
172:                 resourceId: $messageId,
173:                 retention: 'resource_purged',
174:             );
175:             $message->forceDelete();
176:         });
177:     }
178: 
179:     /**
180:      * Cursor-paginated channel history, newest first (ADR-003). The limit is
181:      * clamped to the configured maximum by the repository.
182:      *
183:      * @return CursorPaginator<int, Message>
184:      */
185:     public function history(Channel $channel, ?string $cursor = null, ?int $limit = null): CursorPaginator
186:     {
187:         return $this->messages->getHistory(
188:             channelId: (string) $channel->getKey(),
189:             cursor: $cursor,
190:             limit: $limit ?? $this->pagination->defaultLimit,
191:             space: $channel->chatomSpaceId(),
192:         );
193:     }
194: 
195:     /**
196:      * The space a message lives on, read from its discriminator column — the
197:      * 'default' space name when the column is null (the child-row write keys on the
198:      * concrete space name, mirroring AttachNodes).
199:      */
200:     private function spaceOf(Message $message): string
201:     {
202:         return $message->chatomSpaceId();
203:     }
204: 
205:     private function finishMessageMutation(Message $message, MessageTransitionResult $result): Message
206:     {
207:         if ($result->code === MessageTransitionCode::StaleRevision
208:             || $result->code === MessageTransitionCode::InvalidIntent) {
209:             throw MessageTransitionException::fromOutcome(
210:                 outcome: $result->code->value,
211:                 message: "Message [{$message->getKey()}] transition was rejected [{$result->code->value}].",
212:             );
213:         }
214: 
215:         if (! $result->message instanceof Message) {
216:             throw MessageTransitionException::fromOutcome(
217:                 outcome: MessageTransitionCode::InvalidIntent->value,
218:                 message: "Message [{$message->getKey()}] transition finished without a row.",
219:             );
220:         }
221: 
222:         return $result->message;
223:     }
224: }

### SUPPLEMENTAL SOURCE packages/core/src/Messages/Internal/Models/DefaultMessage.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Chatom\Messages\Internal\Models;
6: 
7: use Chatom\Messages\Models\Message;
8: 
9: final class DefaultMessage extends Message {}

### SUPPLEMENTAL SOURCE packages/core/src/Messages/Internal/Pipeline/PersistMessageEdit.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Chatom\Messages\Internal\Pipeline;
6: 
7: use Chatom\Messages\Events\MessageEdited;
8: use Chatom\Messages\Internal\Contracts\MessageRepository;
9: use Chatom\Messages\Internal\Data\EditMessageInput;
10: use Chatom\Messages\Internal\Enums\MessageTransitionCode;
11: use Chatom\Messages\Internal\Views\MessageViewMapper;
12: use Chatom\Messages\Models\Message;
13: use Chatom\Messages\Pipeline\MessageMutation;
14: use Chatom\Operations\Internal\Pipeline\Facts\OutboxIntents;
15: use Chatom\Operations\Internal\Pipeline\Facts\PendingEvents;
16: use Chatom\Operations\Internal\Pipeline\Facts\PendingProjections;
17: use Chatom\Operations\Internal\Pipeline\Facts\TransitionOutcome;
18: use Chatom\Operations\Pipeline\OperationContext;
19: use Chatom\Operations\Pipeline\Stage;
20: use Chatom\Outbox\Enums\OutboxEvent;
21: use Chatom\Spaces\Contracts\SpaceDefinitions;
22: 
23: final readonly class PersistMessageEdit implements Stage
24: {
25:     public function __construct(private MessageRepository $messages, private MessageViewMapper $views, private SpaceDefinitions $spaces) {}
26: 
27:     public function handle(OperationContext $context): void
28:     {
29:         $input = $context->command();
30:         assert($input instanceof EditMessageInput && $input->expectedRevision !== null);
31:         $result = $this->messages->transitionMessageUpdate(context: $context->get(LockedMessage::class)->context, attributes: $input->attributes, expectedRevision: $input->expectedRevision);
32:         $context->put(new TransitionOutcome($result));
33: 
34:         if ($result->code !== MessageTransitionCode::Created || ! $result->message instanceof Message) {
35:             $context->markUnchanged();
36: 
37:             return;
38:         }
39:         $message = $result->message;
40:         PendingProjections::of($context)->add(fn (): MessageMutation => new MessageMutation($this->views->map($message, $this->spaces->get($context->space()))));
41:         OutboxIntents::of($context)->add(event: OutboxEvent::MessageUpdated, eventId: 'message.updated:'.$input->messageId.':'.$message->revision, payload: ['message_id' => $input->messageId, 'channel_id' => $input->channelId], topic: $input->channelId, resourceRevision: (int) $message->revision, channelPosition: (int) $message->position);
42:         PendingEvents::of($context)->add(fn (): MessageEdited => new MessageEdited(space: $context->space(), message: $this->views->map($message, $this->spaces->get($context->space()))));
43:     }
44: }

### SUPPLEMENTAL SOURCE packages/core/src/Messages/Data/SendMessage.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Chatom\Messages\Data;
6: 
7: use Chatom\Actors\Data\ActorRef;
8: use Chatom\Attributes\Api;
9: use Chatom\Channels\Data\ChannelId;
10: use Chatom\Documents\Data\MessageDocument;
11: use Chatom\Errors\Exceptions\InvalidCommandException;
12: use Chatom\Messages\Enums\MessageType;
13: use Chatom\Spaces\Data\SpaceId;
14: 
15: #[Api(since: '1.0')]
16: final readonly class SendMessage
17: {
18:     /**
19:      * @param  array<string, mixed>  $extraData
20:      * @param  array<string, list<object>>  $contributions
21:      */
22:     public function __construct(
23:         public ChannelId $channel,
24:         public ActorRef $sender,
25:         public MessageDocument $content,
26:         public ?SpaceId $space = null,
27:         public ?string $clientMessageId = null,
28:         public bool $silent = false,
29:         public ?MessageId $replyTo = null,
30:         public ?MessageId $parent = null,
31:         public MessageType $type = MessageType::Regular,
32:         public array $extraData = [],
33:         public array $contributions = [],
34:     ) {
35:         if ($clientMessageId !== null && ($clientMessageId === '' || strlen($clientMessageId) > 128)) {
36:             throw InvalidCommandException::field(self::class, 'clientMessageId', 'must be 1..128 bytes');
37:         }
38:     }
39: 
40:     public static function text(ChannelId $channel, ActorRef $sender, string $body, ?SpaceId $space = null): self
41:     {
42:         return new self(
43:             channel: $channel,
44:             sender: $sender,
45:             content: MessageDocument::fromPlainText($body),
46:             space: $space,
47:         );
48:     }
49: 
50:     public function withClientMessageId(string $clientMessageId): self
51:     {
52:         return new self(
53:             channel: $this->channel,
54:             sender: $this->sender,
55:             content: $this->content,
56:             space: $this->space,
57:             clientMessageId: $clientMessageId,
58:             silent: $this->silent,
59:             replyTo: $this->replyTo,
60:             parent: $this->parent,
61:             type: $this->type,
62:             extraData: $this->extraData,
63:             contributions: $this->contributions,
64:         );
65:     }
66: }

### SUPPLEMENTAL SOURCE packages/core/src/Operations/Internal/Pipeline/OperationRunner.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Chatom\Operations\Internal\Pipeline;
6: 
7: use Chatom\Operations\Contracts\ReceiptPolicy as PublicReceiptPolicy;
8: use Chatom\Operations\Internal\Contracts\OperationTransactions;
9: use Chatom\Operations\Internal\Pipeline\Contracts\OperationObserver;
10: use Chatom\Operations\Internal\Pipeline\Contracts\ReceiptGate;
11: use Chatom\Operations\Internal\Pipeline\Contracts\StageResolver;
12: use Chatom\Operations\Pipeline\Phase;
13: use Chatom\Operations\Pipeline\Stage;
14: use LogicException;
15: use Throwable;
16: 
17: /**
18:  * Runs one operation through its compiled pipeline:
19:  *
20:  *   Prepare → Authorize → Validate            (no transaction; a throw writes nothing)
21:  *   [transaction] Lock → [receipt] Reauthorize → Persist → Project → Record [/receipt] [/transaction]
22:  *   AfterCommit                                (after the outermost commit; failures are reported, not thrown)
23:  *
24:  * Project and Record are skipped when Persist marked the operation unchanged; AfterCommit is skipped for
25:  * unchanged and replayed operations, so a retry with the same client key has no second side effect.
26:  */
27: final readonly class OperationRunner
28: {
29:     private const array BEFORE_TRANSACTION = [Phase::Prepare, Phase::Authorize, Phase::Validate];
30: 
31:     public function __construct(
32:         private CompiledPipelines $pipelines,
33:         private StageResolver $resolver,
34:         private OperationTransactions $transactions,
35:         private ?ReceiptGate $receipts,
36:         private OperationObserver $observer,
37:     ) {}
38: 
39:     public function run(OperationStart $start): RunningOperation
40:     {
41:         $pipeline = $this->pipelines->get($start->operation);
42:         $operation = new RunningOperation($start);
43: 
44:         foreach (self::BEFORE_TRANSACTION as $phase) {
45:             $this->runPhase($pipeline, $phase, $operation);
46:         }
47: 
48:         $policy = $pipeline->receipts === null ? null : $this->resolver->make($pipeline->receipts);
49: 
50:         if ($policy instanceof PublicReceiptPolicy) {
51:             $policy = new PluginReceiptStrategy($policy);
52:         }
53: 
54:         $outcome = $this->transactions->transaction(
55:             $operation->connection(),
56:             function () use ($pipeline, $operation, $policy): ReceiptOutcome {
57:                 $this->runPhase($pipeline, Phase::Lock, $operation);
58:                 $work = function () use ($pipeline, $operation): void {
59:                     $this->runPhase($pipeline, Phase::Reauthorize, $operation);
60:                     $this->runPhase($pipeline, Phase::Persist, $operation);
61: 
62:                     if ($operation->changed()) {
63:                         $this->runPhase($pipeline, Phase::Project, $operation);
64:                         $this->runPhase($pipeline, Phase::Record, $operation);
65:                     }
66:                 };
67: 
68:                 if ($policy === null) {
69:                     $work();
70: 
71:                     return ReceiptOutcome::ran();
72:                 }
73: 
74:                 return ($this->receipts ?? throw new LogicException('No receipt gate is installed.'))->execute($policy, $operation, $work);
75:             },
76:         );
77: 
78:         $operation->finish();
79: 
80:         if ($outcome->deferred instanceof Throwable) {
81:             throw $outcome->deferred;
82:         }
83: 
84:         if ($outcome->ran && $operation->changed()) {
85:             $this->transactions->afterCommitOnConnection(
86:                 $operation->connection(),
87:                 fn () => $this->afterCommit($pipeline, $operation),
88:             );
89:         }
90: 
91:         try {
92:             $this->observer->completed($operation);
93:         } catch (Throwable) {
94:             // Optional telemetry must not change the result of a committed operation.
95:         }
96: 
97:         return $operation;
98:     }
99: 
100:     private function runPhase(CompiledPipeline $pipeline, Phase $phase, RunningOperation $operation): void
101:     {
102:         foreach ($pipeline->phase($phase) as $stage) {
103:             if (! $this->applies($stage, $operation)) {
104:                 continue;
105:             }
106: 
107:             $this->executeStage($stage, $operation);
108:         }
109:     }
110: 
111:     private function afterCommit(CompiledPipeline $pipeline, RunningOperation $operation): void
112:     {
113:         foreach ($pipeline->phase(Phase::AfterCommit) as $stage) {
114:             if (! $this->applies($stage, $operation)) {
115:                 continue;
116:             }
117: 
118:             try {
119:                 $this->executeStage($stage, $operation);
120:             } catch (Throwable $exception) {
121:                 try {
122:                     $this->observer->afterCommitFailed($operation, $stage->id, $exception);
123:                 } catch (Throwable) {
124:                     // Reporting failures cannot interrupt the remaining after-commit stages.
125:                 }
126:             }
127:         }
128:     }
129: 
130:     private function executeStage(CompiledStage $stage, RunningOperation $operation): void
131:     {
132:         $operation->enter($stage->phase, $stage->id);
133:         $connection = $operation->connection();
134:         $level = $this->transactions->level($connection);
135: 
136:         try {
137:             $this->stage($stage)->handle($operation);
138:             $after = $this->transactions->level($connection);
139: 
140:             if ($after !== $level) {
141:                 throw $operation->violation("left the transaction level at {$after}, expected {$level}");
142:             }
143:         } catch (Throwable $exception) {
144:             if ($this->transactions->level($connection) > $level) {
145:                 $this->transactions->rollBackTo($connection, $level);
146:             }
147: 
148:             throw $exception;
149:         }
150:     }
151: 
152:     private function applies(CompiledStage $stage, RunningOperation $operation): bool
153:     {
154:         if ($stage->spaces !== [] && ! in_array($operation->space()->value, $stage->spaces, true)) {
155:             return false;
156:         }
157: 
158:         if ($stage->channelTypes !== [] && ! in_array($operation->channelType(), $stage->channelTypes, true)) {
159:             return false;
160:         }
161: 
162:         return $stage->requires === null || in_array($stage->requires, $operation->capabilities(), true);
163:     }
164: 
165:     private function stage(CompiledStage $stage): Stage
166:     {
167:         return $this->resolver->make($stage->handler);
168:     }
169: }

### SUPPLEMENTAL SOURCE packages/core/src/Operations/Internal/Pipeline/StoreReceiptGate.php
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Chatom\Operations\Internal\Pipeline;
6: 
7: use Chatom\Operations\Enums\ReceiptCode;
8: use Chatom\Operations\Exceptions\ReceiptConflictException;
9: use Chatom\Operations\Exceptions\ReceiptContentionException;
10: use Chatom\Operations\Exceptions\ReceiptIntentException;
11: use Chatom\Operations\Internal\Contracts\IdempotencyReceiptStore;
12: use Chatom\Operations\Internal\Data\ReceiptCompletion;
13: use Chatom\Operations\Internal\Data\ReceiptIntent;
14: use Chatom\Operations\Internal\Pipeline\Contracts\ReceiptGate;
15: use Chatom\Operations\Internal\Pipeline\Contracts\ReceiptStrategy;
16: use Chatom\Operations\Pipeline\OperationContext;
17: use Chatom\Spaces\Contracts\SpaceDefinitions;
18: use Closure;
19: 
20: /**
21:  * One receipt implementation for every idempotent operation. Runs inside the space transaction, after Lock.
22:  */
23: final readonly class StoreReceiptGate implements ReceiptGate
24: {
25:     public function __construct(
26:         private IdempotencyReceiptStore $store,
27:         private SpaceDefinitions $spaces,
28:     ) {}
29: 
30:     public function execute(ReceiptStrategy $policy, OperationContext $context, Closure $work): ReceiptOutcome
31:     {
32:         $intent = $policy->intent($context);
33: 
34:         if (! $intent instanceof ReceiptIntent) {
35:             $work();
36:             $context->put(new ReceiptVerdict($context->changed() ? ReceiptCode::Created : ReceiptCode::Unchanged, ranNow: true));
37: 
38:             return ReceiptOutcome::ran();
39:         }
40: 
41:         $ran = false;
42:         $result = $this->store->execute(
43:             space: $this->spaces->get($context->space()),
44:             intent: $intent,
45:             work: static function () use ($work, $policy, $context, &$ran): ReceiptCompletion {
46:                 $work();
47:                 $ran = true;
48: 
49:                 return $policy->completion($context);
50:             },
51:         );
52: 
53:         if ($result->code === ReceiptCode::RolledBack) {
54:             return ReceiptOutcome::failed($result->cause ?? ReceiptIntentException::forMessage(match ($context->operation()) {
55:                 'message.send' => 'Rolled-back send receipt has no cause.',
56:                 'node.act' => 'Rolled-back extension receipt has no cause.',
57:                 default => "Rolled-back receipt of [{$context->operation()}] has no cause.",
58:             }));
59:         }
60: 
61:         if ($result->code->conflicts()) {
62:             throw ReceiptConflictException::fromCode($result->code);
63:         }
64: 
65:         if ($result->code === ReceiptCode::InFlight) {
66:             throw new ReceiptContentionException(sqlstate: '40001', message: match ($context->operation()) {
67:                 'message.send' => 'Send receipt is still in flight.',
68:                 'node.act' => 'Extension receipt is still in flight.',
69:                 default => "Receipt of [{$context->operation()}] is still in flight.",
70:             });
71:         }
72: 
73:         if ($ran) {
74:             $context->put(new ReceiptVerdict($result->code, ranNow: true));
75: 
76:             return ReceiptOutcome::ran();
77:         }
78: 
79:         // Replayed, or the unchanged outcome of an earlier run: the work did not run now.
80:         $policy->replay($context, $result);
81:         $context->put(new ReceiptVerdict($result->code, ranNow: false));
82: 
83:         return ReceiptOutcome::replayed();
84:     }
85: }

### SUPPLEMENTAL SOURCE vendor/laravel/framework/src/Illuminate/Foundation/Bus/PendingDispatch.php
1: <?php
2: 
3: namespace Illuminate\Foundation\Bus;
4: 
5: use Illuminate\Bus\DebounceLock;
6: use Illuminate\Bus\UniqueLock;
7: use Illuminate\Container\Container;
8: use Illuminate\Contracts\Bus\Dispatcher;
9: use Illuminate\Contracts\Cache\Repository as Cache;
10: use Illuminate\Contracts\Queue\PreparesForDispatch;
11: use Illuminate\Contracts\Queue\ShouldBeUnique;
12: use Illuminate\Foundation\Queue\InteractsWithUniqueJobs;
13: use Illuminate\Queue\Attributes\DebounceFor;
14: use Illuminate\Queue\Attributes\ReadsQueueAttributes;
15: use Illuminate\Queue\Events\UniqueJobSkipped;
16: use Illuminate\Support\Traits\Conditionable;
17: use LogicException;
18: 
19: class PendingDispatch
20: {
21:     use Conditionable, InteractsWithUniqueJobs, ReadsQueueAttributes;
22: 
23:     /**
24:      * The job.
25:      *
26:      * @var mixed
27:      */
28:     protected $job;
29: 
30:     /**
31:      * Indicates if the job should be dispatched immediately after sending the response.
32:      *
33:      * @var bool
34:      */
35:     protected $afterResponse = false;
36: 
37:     /**
38:      * Create a new pending job dispatch.
39:      *
40:      * @param  mixed  $job
41:      */
42:     public function __construct($job)
43:     {
44:         $this->job = $job;
45:     }
46: 
47:     /**
48:      * Set the desired connection for the job.
49:      *
50:      * @param  \BackedEnum|string|null  $connection
51:      * @return $this
52:      */
53:     public function onConnection($connection)
54:     {
55:         $this->job->onConnection($connection);
56: 
57:         return $this;
58:     }
59: 
60:     /**
61:      * Set the desired queue for the job.
62:      *
63:      * @param  \BackedEnum|string|null  $queue
64:      * @return $this
65:      */
66:     public function onQueue($queue)
67:     {
68:         $this->job->onQueue($queue);
69: 
70:         return $this;
71:     }
72: 
73:     /**
74:      * Set the desired job "group".
75:      *
76:      * This feature is only supported by some queues, such as Amazon SQS.
77:      *
78:      * @param  \UnitEnum|string  $group
79:      * @return $this
80:      */
81:     public function onGroup($group)
82:     {
83:         $this->job->onGroup($group);
84: 
85:         return $this;
86:     }
87: 
88:     /**
89:      * Set the desired job deduplicator callback.
90:      *
91:      * This feature is only supported by some queues, such as Amazon SQS FIFO.
92:      *
93:      * @param  callable|null  $deduplicator
94:      * @return $this
95:      */
96:     public function withDeduplicator($deduplicator)
97:     {
98:         $this->job->withDeduplicator($deduplicator);
99: 
100:         return $this;
101:     }
102: 
103:     /**
104:      * Set the desired connection for the chain.
105:      *
106:      * @param  \BackedEnum|string|null  $connection
107:      * @return $this
108:      */
109:     public function allOnConnection($connection)
110:     {
111:         $this->job->allOnConnection($connection);
112: 
113:         return $this;
114:     }
115: 
116:     /**
117:      * Set the desired queue for the chain.
118:      *
119:      * @param  \BackedEnum|string|null  $queue
120:      * @return $this
121:      */
122:     public function allOnQueue($queue)
123:     {
124:         $this->job->allOnQueue($queue);
125: 
126:         return $this;
127:     }
128: 
129:     /**
130:      * Set the desired delay in seconds for the job.
131:      *
132:      * @param  \DateTimeInterface|\DateInterval|int|null  $delay
133:      * @return $this
134:      */
135:     public function delay($delay)
136:     {
137:         $this->job->delay($delay);
138: 
139:         return $this;
140:     }
141: 
142:     /**
143:      * Set the delay for the job to zero seconds.
144:      *
145:      * @return $this
146:      */
147:     public function withoutDelay()
148:     {
149:         $this->job->withoutDelay();
150: 
151:         return $this;
152:     }
153: 
154:     /**
155:      * Indicate that the job should be dispatched after all database transactions have committed.
156:      *
157:      * @return $this
158:      */
159:     public function afterCommit()
160:     {
161:         $this->job->afterCommit();
162: 
163:         return $this;
164:     }
165: 
166:     /**
167:      * Indicate that the job should not wait until database transactions have been committed before dispatching.
168:      *
169:      * @return $this
170:      */
171:     public function beforeCommit()
172:     {
173:         $this->job->beforeCommit();
174: 
175:         return $this;
176:     }
177: 
178:     /**
179:      * Set the jobs that should run if this job is successful.
180:      *
181:      * @param  array  $chain
182:      * @return $this
183:      */
184:     public function chain($chain)
185:     {
186:         $this->job->chain($chain);
187: 
188:         return $this;
189:     }
190: 
191:     /**
192:      * Indicate that the job should be dispatched after the response is sent to the browser.
193:      *
194:      * @param  bool  $afterResponse
195:      * @return $this
196:      */
197:     public function afterResponse($afterResponse = true)
198:     {
199:         $this->afterResponse = $afterResponse;
200: 
201:         return $this;
202:     }
203: 
204:     /**
205:      * Determine if the job should be dispatched.
206:      *
207:      * @return bool
208:      */
209:     protected function shouldDispatch()
210:     {
211:         if ($this->job instanceof PreparesForDispatch && $this->job->prepareForDispatch() === false) {
212:             return false;
213:         }
214: 
215:         if (! $this->job instanceof ShouldBeUnique) {
216:             return true;
217:         }
218: 
219:         $container = Container::getInstance();
220: 
221:         $lockAcquired = (new UniqueLock($container->make(Cache::class)))->acquire($this->job);
222: 
223:         if ($lockAcquired) {
224:             return true;
225:         }
226: 
227:         if ($container->bound('events')) {
228:             $container->make('events')->dispatch(new UniqueJobSkipped($this->job));
229:         }
230: 
231:         return false;
232:     }
233: 
234:     /**
235:      * Acquire a debounce lock for the job and set its delay.
236:      *
237:      * @return void
238:      *
239:      * @throws LogicException
240:      */
241:     protected function acquireDebounceLock()
242:     {
243:         $debounceFor = $this->getAttributeValue($this->job, DebounceFor::class, 'debounceFor');
244: 
245:         if ($debounceFor === null) {
246:             return;
247:         }
248: 
249:         $lock = new DebounceLock(Container::getInstance()->make(Cache::class));
250: 
251:         if ($this->job instanceof ShouldBeUnique) {
252:             throw new LogicException('A debounced job cannot also implement ShouldBeUnique.');
253:         }
254: 
255:         $result = $lock->acquire(
256:             $this->job, $debounceFor
257:         );
258: 
259:         $this->job->debounceOwner = $result['owner'];
260: 
261:         if (is_null($this->job->delay)) {
262:             $this->job->delay = $result['maxWaitExceeded'] ? 0 : $debounceFor;
263:         }
264:     }
265: 
266:     /**
267:      * Get the underlying job instance.
268:      *
269:      * @return mixed
270:      */
271:     public function getJob()
272:     {
273:         return $this->job;
274:     }
275: 
276:     /**
277:      * Dynamically proxy methods to the underlying job.
278:      *
279:      * @param  string  $method
280:      * @param  array  $parameters
281:      * @return $this
282:      */
283:     public function __call($method, $parameters)
284:     {
285:         $this->job->{$method}(...$parameters);
286: 
287:         return $this;
288:     }
289: 
290:     /**
291:      * Handle the object's destruction.
292:      *
293:      * @return void
294:      */
295:     public function __destruct()
296:     {
297:         if (! $this->shouldDispatch()) {
298:             return;
299:         }
300: 
301:         $this->addUniqueJobInformationToContext($this->job);
302: 
303:         $this->acquireDebounceLock();
304: 
305:         if ($this->afterResponse) {
306:             app(Dispatcher::class)->dispatchAfterResponse($this->job);
307:         } else {
308:             app(Dispatcher::class)->dispatch($this->job);
309:         }
310: 
311:         $this->removeUniqueJobInformationFromContext($this->job);
312:     }
313: }

### SUPPLEMENTAL SOURCE vendor/laravel/framework/src/Illuminate/Queue/Queue.php
1: <?php
2: 
3: namespace Illuminate\Queue;
4: 
5: use Closure;
6: use DateTimeInterface;
7: use Illuminate\Bus\DebounceLock;
8: use Illuminate\Bus\Queueable;
9: use Illuminate\Bus\UniqueLock;
10: use Illuminate\Container\Container;
11: use Illuminate\Contracts\Cache\Repository as Cache;
12: use Illuminate\Contracts\Encryption\Encrypter;
13: use Illuminate\Contracts\Queue\ShouldBeEncrypted;
14: use Illuminate\Contracts\Queue\ShouldBeUnique;
15: use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
16: use Illuminate\Queue\Attributes\Backoff;
17: use Illuminate\Queue\Attributes\DeleteWhenMissingModels;
18: use Illuminate\Queue\Attributes\FailOnTimeout;
19: use Illuminate\Queue\Attributes\MaxExceptions;
20: use Illuminate\Queue\Attributes\ReadsQueueAttributes;
21: use Illuminate\Queue\Attributes\Timeout;
22: use Illuminate\Queue\Attributes\Tries;
23: use Illuminate\Queue\Events\JobQueued;
24: use Illuminate\Queue\Events\JobQueueing;
25: use Illuminate\Support\Carbon;
26: use Illuminate\Support\Collection;
27: use Illuminate\Support\InteractsWithTime;
28: use Illuminate\Support\Queue\Concerns\ResolvesQueueRoutes;
29: use Illuminate\Support\Str;
30: use RuntimeException;
31: use Throwable;
32: 
33: abstract class Queue
34: {
35:     use InteractsWithTime, ReadsQueueAttributes, ResolvesQueueRoutes;
36: 
37:     /**
38:      * The IoC container instance.
39:      *
40:      * @var \Illuminate\Container\Container
41:      */
42:     protected $container;
43: 
44:     /**
45:      * The connection name for the queue.
46:      *
47:      * @var string
48:      */
49:     protected $connectionName;
50: 
51:     /**
52:      * The original configuration for the queue.
53:      *
54:      * @var array
55:      */
56:     protected $config;
57: 
58:     /**
59:      * Indicates that jobs should be dispatched after all database transactions have committed.
60:      *
61:      * @var bool
62:      */
63:     protected $dispatchAfterCommit;
64: 
65:     /**
66:      * The create payload callbacks.
67:      *
68:      * @var callable[]
69:      */
70:     protected static $createPayloadCallbacks = [];
71: 
72:     /**
73:      * Push a new job onto the queue.
74:      *
75:      * @param  string  $queue
76:      * @param  string  $job
77:      * @param  mixed  $data
78:      * @return mixed
79:      */
80:     public function pushOn($queue, $job, $data = '')
81:     {
82:         return $this->push($job, $data, $queue);
83:     }
84: 
85:     /**
86:      * Push a new job onto a specific queue after (n) seconds.
87:      *
88:      * @param  string  $queue
89:      * @param  \DateTimeInterface|\DateInterval|int  $delay
90:      * @param  string  $job
91:      * @param  mixed  $data
92:      * @return mixed
93:      */
94:     public function laterOn($queue, $delay, $job, $data = '')
95:     {
96:         return $this->later($delay, $job, $data, $queue);
97:     }
98: 
99:     /**
100:      * Push an array of jobs onto the queue.
101:      *
102:      * @param  array  $jobs
103:      * @param  mixed  $data
104:      * @param  string|null  $queue
105:      * @return void
106:      */
107:     public function bulk($jobs, $data = '', $queue = null)
108:     {
109:         foreach ((array) $jobs as $job) {
110:             $this->push($job, $data, $queue);
111:         }
112:     }
113: 
114:     /**
115:      * Create a payload string from the given job and data.
116:      *
117:      * @param  \Closure|string|object  $job
118:      * @param  string  $queue
119:      * @param  mixed  $data
120:      * @param  \DateTimeInterface|\DateInterval|int|null  $delay
121:      * @return string
122:      *
123:      * @throws \Illuminate\Queue\InvalidPayloadException
124:      */
125:     protected function createPayload($job, $queue, $data = '', $delay = null)
126:     {
127:         if ($job instanceof Closure) {
128:             $job = CallQueuedClosure::create($job);
129:         }
130: 
131:         $value = $this->createPayloadArray($job, $queue, $data);
132: 
133:         $value['delay'] = isset($delay)
134:             ? $this->secondsUntil($delay)
135:             : null;
136: 
137:         $payload = json_encode($value, \JSON_UNESCAPED_UNICODE);
138: 
139:         if (json_last_error() !== JSON_ERROR_NONE) {
140:             throw new InvalidPayloadException(
141:                 sprintf('Unable to JSON encode payload for job [%s] on queue [%s]. Error (%d): %s',
142:                     $value['displayName'] ?? 'unknown', $queue, json_last_error(), json_last_error_msg()
143:                 ), $value
144:             );
145:         }
146: 
147:         return $payload;
148:     }
149: 
150:     /**
151:      * Create a payload array from the given job and data.
152:      *
153:      * @param  string|object  $job
154:      * @param  string  $queue
155:      * @param  mixed  $data
156:      * @return array
157:      */
158:     protected function createPayloadArray($job, $queue, $data = '')
159:     {
160:         return is_object($job)
161:             ? $this->createObjectPayload($job, $queue)
162:             : $this->createStringPayload($job, $queue, $data);
163:     }
164: 
165:     /**
166:      * Create a payload for an object-based queue handler.
167:      *
168:      * @param  object  $job
169:      * @param  string  $queue
170:      * @return array
171:      *
172:      * @throws \RuntimeException
173:      */
174:     protected function createObjectPayload($job, $queue)
175:     {
176:         $payload = $this->withCreatePayloadHooks($queue, [
177:             'uuid' => (string) Str::uuid(),
178:             'displayName' => $this->getDisplayName($job),
179:             'job' => 'Illuminate\Queue\CallQueuedHandler@call',
180:             'maxTries' => $this->getJobTries($job),
181:             'maxExceptions' => $this->getAttributeValue($job, MaxExceptions::class, 'maxExceptions'),
182:             'failOnTimeout' => $this->getAttributeValue($job, FailOnTimeout::class, 'failOnTimeout') ?? false,
183:             'backoff' => $this->getJobBackoff($job),
184:             'timeout' => $this->getAttributeValue($job, Timeout::class, 'timeout'),
185:             'retryUntil' => $this->getJobExpiration($job),
186:             'deleteWhenMissingModels' => $this->getAttributeValue($job, DeleteWhenMissingModels::class, 'deleteWhenMissingModels') ?? false,
187:             'data' => [
188:                 'commandName' => $job,
189:                 'command' => $job,
190:                 'batchId' => $job->batchId ?? null,
191:             ],
192:             'createdAt' => Carbon::now()->getTimestamp(),
193:         ]);
194: 
195:         try {
196:             $command = $this->jobShouldBeEncrypted($job) && $this->container->bound(Encrypter::class)
197:                 ? $this->container[Encrypter::class]->encrypt(serialize(clone $job))
198:                 : serialize(clone $job);
199:         } catch (Throwable $e) {
200:             throw new RuntimeException(
201:                 sprintf('Failed to serialize job of type [%s]: %s', get_class($job), $e->getMessage()),
202:                 0,
203:                 $e
204:             );
205:         }
206: 
207:         return array_merge($payload, [
208:             'data' => array_merge($payload['data'], [
209:                 'commandName' => get_class($job),
210:                 'command' => $command,
211:             ]),
212:         ]);
213:     }
214: 
215:     /**
216:      * Get the display name for the given job.
217:      *
218:      * @param  object  $job
219:      * @return string
220:      */
221:     protected function getDisplayName($job)
222:     {
223:         return method_exists($job, 'displayName')
224:             ? $job->displayName()
225:             : get_class($job);
226:     }
227: 
228:     /**
229:      * Get the maximum number of attempts for an object-based queue handler.
230:      *
231:      * @param  mixed  $job
232:      * @return mixed
233:      */
234:     public function getJobTries($job)
235:     {
236:         $tries = $this->getAttributeValue($job, Tries::class, 'tries');
237: 
238:         if (method_exists($job, 'tries')) {
239:             $tries = $job->tries();
240:         }
241: 
242:         return $tries;
243:     }
244: 
245:     /**
246:      * Get the backoff for an object-based queue handler.
247:      *
248:      * @param  mixed  $job
249:      * @return mixed
250:      */
251:     public function getJobBackoff($job)
252:     {
253:         $backoff = $this->getAttributeValue($job, Backoff::class, 'backoff');
254: 
255:         if (method_exists($job, 'backoff')) {
256:             $backoff = $job->backoff();
257:         }
258: 
259:         if (is_null($backoff)) {
260:             return;
261:         }
262: 
263:         return Collection::wrap($backoff)
264:             ->map(fn ($backoff) => $backoff instanceof DateTimeInterface ? $this->secondsUntil($backoff) : $backoff)
265:             ->implode(',');
266:     }
267: 
268:     /**
269:      * Get the expiration timestamp for an object-based queue handler.
270:      *
271:      * @param  mixed  $job
272:      * @return mixed
273:      */
274:     public function getJobExpiration($job)
275:     {
276:         if (! method_exists($job, 'retryUntil') && ! isset($job->retryUntil)) {
277:             return;
278:         }
279: 
280:         $expiration = $job->retryUntil ?? $job->retryUntil();
281: 
282:         return $expiration instanceof DateTimeInterface
283:             ? $expiration->getTimestamp()
284:             : $expiration;
285:     }
286: 
287:     /**
288:      * Determine if the job should be encrypted.
289:      *
290:      * @param  object  $job
291:      * @return bool
292:      */
293:     protected function jobShouldBeEncrypted($job)
294:     {
295:         if ($job instanceof ShouldBeEncrypted) {
296:             return true;
297:         }
298: 
299:         return isset($job->shouldBeEncrypted) && $job->shouldBeEncrypted;
300:     }
301: 
302:     /**
303:      * Create a typical, string based queue payload array.
304:      *
305:      * @param  string  $job
306:      * @param  string  $queue
307:      * @param  mixed  $data
308:      * @return array
309:      */
310:     protected function createStringPayload($job, $queue, $data)
311:     {
312:         return $this->withCreatePayloadHooks($queue, [
313:             'uuid' => (string) Str::uuid(),
314:             'displayName' => is_string($job) ? explode('@', $job)[0] : null,
315:             'job' => $job,
316:             'maxTries' => null,
317:             'maxExceptions' => null,
318:             'failOnTimeout' => false,
319:             'backoff' => null,
320:             'timeout' => null,
321:             'data' => $data,
322:             'createdAt' => Carbon::now()->getTimestamp(),
323:         ]);
324:     }
325: 
326:     /**
327:      * Register a callback to be executed when creating job payloads.
328:      *
329:      * @param  callable|null  $callback
330:      * @return void
331:      */
332:     public static function createPayloadUsing($callback)
333:     {
334:         if (is_null($callback)) {
335:             static::$createPayloadCallbacks = [];
336:         } else {
337:             static::$createPayloadCallbacks[] = $callback;
338:         }
339:     }
340: 
341:     /**
342:      * Create the given payload using any registered payload hooks.
343:      *
344:      * @param  string  $queue
345:      * @return array
346:      */
347:     protected function withCreatePayloadHooks($queue, array $payload)
348:     {
349:         if (! empty(static::$createPayloadCallbacks)) {
350:             foreach (static::$createPayloadCallbacks as $callback) {
351:                 $payload = array_merge($payload, $callback($this->getConnectionName(), $queue, $payload));
352:             }
353:         }
354: 
355:         return $payload;
356:     }
357: 
358:     /**
359:      * Enqueue a job using the given callback.
360:      *
361:      * @param  \Closure|string|object  $job
362:      * @param  string  $payload
363:      * @param  string|null  $queue
364:      * @param  \DateTimeInterface|\DateInterval|int|null  $delay
365:      * @param  callable  $callback
366:      * @return mixed
367:      */
368:     protected function enqueueUsing($job, $payload, $queue, $delay, $callback)
369:     {
370:         if ($this->shouldDispatchAfterCommit($job) &&
371:             $this->container->bound('db.transactions')) {
372:             $this->registerRollbackCallbacksForJobsThatDispatchAfterCommit($job);
373: 
374:             return $this->container->make('db.transactions')->addCallback(
375:                 function () use ($queue, $job, $payload, $delay, $callback) {
376:                     $this->raiseJobQueueingEvent($queue, $job, $payload, $delay);
377: 
378:                     return tap($callback($payload, $queue, $delay), function ($jobId) use ($queue, $job, $payload, $delay) {
379:                         $this->raiseJobQueuedEvent($queue, $jobId, $job, $payload, $delay);
380:                     });
381:                 }
382:             );
383:         }
384: 
385:         $this->raiseJobQueueingEvent($queue, $job, $payload, $delay);
386: 
387:         return tap($callback($payload, $queue, $delay), function ($jobId) use ($queue, $job, $payload, $delay) {
388:             $this->raiseJobQueuedEvent($queue, $jobId, $job, $payload, $delay);
389:         });
390:     }
391: 
392:     /**
393:      * Determine if the job should be dispatched after all database transactions have committed.
394:      *
395:      * @param  \Closure|string|object  $job
396:      * @return bool
397:      */
398:     protected function shouldDispatchAfterCommit($job)
399:     {
400:         if ($job instanceof ShouldQueueAfterCommit) {
401:             return ! (isset($job->afterCommit) && $job->afterCommit === false);
402:         }
403: 
404:         if (! $job instanceof Closure && is_object($job) && isset($job->afterCommit)) {
405:             return $job->afterCommit;
406:         }
407: 
408:         return $this->dispatchAfterCommit ?? false;
409:     }
410: 
411:     /**
412:      * Partition the given jobs by whether they should be deferred until the active database transaction commits.
413:      *
414:      * @param  array  $jobs
415:      * @return array{0: array, 1: array}
416:      */
417:     protected function partitionJobsByAfterCommit(array $jobs)
418:     {
419:         if (! isset($this->container) || ! $this->container->bound('db.transactions')) {
420:             return [[], $jobs];
421:         }
422: 
423:         return (new Collection($jobs))
424:             ->partition(fn ($job) => $this->shouldDispatchAfterCommit($job))
425:             ->map(fn ($jobs) => $jobs->values()->all())
426:             ->all();
427:     }
428: 
429:     /**
430:      * Register callbacks to release locks if the current database transaction is rolled back.
431:      *
432:      * @param  \Closure|string|object  $job
433:      * @return void
434:      */
435:     protected function registerRollbackCallbacksForJobsThatDispatchAfterCommit($job)
436:     {
437:         if ($job instanceof ShouldBeUnique) {
438:             $owner = isset(class_uses_recursive($job)[Queueable::class])
439:                 ? ($job->uniqueLockOwner ?? '')
440:                 : null;
441: 
442:             $this->container->make('db.transactions')->addCallbackForRollback(
443:                 function () use ($job, $owner) {
444:                     if ($owner === '') {
445:                         return;
446:                     }
447: 
448:                     (new UniqueLock($this->container->make(Cache::class)))->release($job);
449:                 }
450:             );
451:         }
452: 
453:         if (! empty($job->debounceOwner ?? '')) {
454:             $this->container->make('db.transactions')->addCallbackForRollback(
455:                 function () use ($job) {
456:                     (new DebounceLock($this->container->make(Cache::class)))->release($job, $job->debounceOwner ?? '');
457:                 }
458:             );
459:         }
460:     }
461: 
462:     /**
463:      * Raise the job queueing event.
464:      *
465:      * @param  string  $queue
466:      * @param  \Closure|string|object  $job
467:      * @param  string  $payload
468:      * @param  \DateTimeInterface|\DateInterval|int|null  $delay
469:      * @return void
470:      */
471:     protected function raiseJobQueueingEvent($queue, $job, $payload, $delay)
472:     {
473:         if ($this->container->bound('events')) {
474:             $delay = ! is_null($delay) ? $this->secondsUntil($delay) : $delay;
475: 
476:             $this->container['events']->dispatch(new JobQueueing($this->connectionName, $queue, $job, $payload, $delay));
477:         }
478:     }
479: 
480:     /**
481:      * Raise the job queued event.
482:      *
483:      * @param  string|null  $queue
484:      * @param  string|int|null  $jobId
485:      * @param  \Closure|string|object  $job
486:      * @param  string  $payload
487:      * @param  \DateTimeInterface|\DateInterval|int|null  $delay
488:      * @return void
489:      */
490:     protected function raiseJobQueuedEvent($queue, $jobId, $job, $payload, $delay)
491:     {
492:         if ($this->container->bound('events')) {
493:             $delay = ! is_null($delay) ? $this->secondsUntil($delay) : $delay;
494: 
495:             $this->container['events']->dispatch(new JobQueued($this->connectionName, $queue, $jobId, $job, $payload, $delay));
496:         }
497:     }
498: 
499:     /**
500:      * Get the routed queue name for the given queue.
501:      *
502:      * @param  string  $queue
503:      * @return string
504:      */
505:     protected function resolveQueue($queue)
506:     {
507:         return $this->queueRoutes()->forwardedQueue($queue, $this->connectionName);
508:     }
509: 
510:     /**
511:      * Get the connection name for the queue.
512:      *
513:      * @return string
514:      */
515:     public function getConnectionName()
516:     {
517:         return $this->connectionName;
518:     }
519: 
520:     /**
521:      * Set the connection name for the queue.
522:      *
523:      * @param  string  $name
524:      * @return $this
525:      */
526:     public function setConnectionName($name)
527:     {
528:         $this->connectionName = $name;
529: 
530:         return $this;
531:     }
532: 
533:     /**
534:      * Get the queue configuration array.
535:      *
536:      * @return array
537:      */
538:     public function getConfig()
539:     {
540:         return $this->config;
541:     }
542: 
543:     /**
544:      * Set the queue configuration array.
545:      *
546:      * @return $this
547:      */
548:     public function setConfig(array $config)
549:     {
550:         $this->config = $config;
551: 
552:         return $this;
553:     }
554: 
555:     /**
556:      * Get the container instance being used by the connection.
557:      *
558:      * @return \Illuminate\Container\Container
559:      */
560:     public function getContainer()
561:     {
562:         return $this->container;
563:     }
564: 
565:     /**
566:      * Set the IoC container instance.
567:      *
568:      * @return void
569:      */
570:     public function setContainer(Container $container)
571:     {
572:         $this->container = $container;
573:     }
574: }
