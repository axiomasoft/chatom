# P01.2 product language

Canonical vocabulary for later APIs. This file defines terms. It does not rename public
symbols, draft PHP signatures, or choose P03 compiler mechanics. Compatibility of public
names stays under P00.3 `migration/deprecation` and is applied by P09, not here.

Evidence: `RAG:—` P01.1 `findings/P01/evidence-matrix.md` Q-P01-001–Q-P01-004 and
Q-P01-025; `foundation.md` F01, F02, F03, F09–F12 and UX01, UX03–UX05; `decisions.md`
D04 row; `docs/architecture/philosophy.md`; `docs/concepts/panels.md`;
`docs/concepts/members-and-grants.md`; `docs/concepts/channels-and-messages.md`;
`docs/features/forum.md`; `packages/core/src/Panels/Panel.php`;
`packages/core/src/Contracts/ChatAgent.php`;
`packages/forum/src/Models/Topics/ForumTopic.php`. No new external source.

Each term has one definition, one owner, one stable identity, one trust level, and
the relationships that are valid. A legacy alias never creates a second concept.

## Glossary

| Term | Definition | Owner | Stable identity | Trust | Valid relationships |
|:--|:--|:--|:--|:--|:--|
| Panel | Named storage and isolation definition for one embedded conversation space. Not a tenant, site, UI panel, or Filament screen. | Core panel mechanism | Registry id (string) | Resolved configuration after registration; a request selector that names a panel is untrusted until that resolution and an access check | Owns the storage boundary of its Channels and Messages. Picks a default Channel type but is not a Channel type. |
| Channel type | Behaviour rules inside a Channel: who may do which action. Orthogonal to Panel. | Core channel-type registry | Type key | Compiled definition | A Panel may allow a set of type keys. A Channel has one type key. |
| Actor | Host-resolved subject that can be named as a sender or system principal: a person, a bot, or an explicit system subject. Chatom does not own login or a user table. | Host supplies the subject through the declared resolver contract; core stores the reference | Pair `(namespace, id)`. A bare number is not an identity when more than one external type exists | Host-resolved after the resolver runs. Client-supplied ids, roles, and sender overrides are untrusted input | May hold Memberships. Is the Sender of a Message. Is not a Membership and not a Viewer. |
| Host identity | The host application's account or principal that the resolver maps into an Actor. "User" in host code is this, not a chatom entity. | Host application | Host's own key, outside chatom tables | Host-owned | Maps to at most one Actor in a given namespace. |
| Membership | The seat of one Actor in one Channel: role and participation state. | Core | Pair `(channel id, actor id)` | Server-owned state | Belongs to one Channel and one Actor. Grants are evaluated from this seat plus the Channel type, not from the Actor alone. |
| Participant | An Actor considered while they hold a Membership. A role word, not a second identity and not a second table. | Core language | Same as the Membership | Same as Membership | Collapses to Actor + Membership. Must not be stored as its own identity model. |
| Viewer | The Actor for whom a projection is built: what that subject is allowed to see now. | Core projection seam | The Actor the projection is for, plus the projection's scope | Projection-time authorization | May differ from the Sender and from any particular Membership role. Not an identity. |
| Sender | The Actor role on a Message: who authored it. | Core | The Message's sender reference | Copied from the resolved Actor at accept time | A Sender is an Actor. Later revocation does not rewrite the Sender. |
| Channel | The conversation container: members, messages, and type. | Core | Panel-scoped channel id | Server-owned | Lives in exactly one Panel storage boundary. Has one Channel type. Has many Memberships and Messages. |
| Message | The durable conversational item in a Channel. | Core | Panel-scoped message id | Server-owned after commit | Belongs to one Channel. Has one Sender. Is the thing a Forum Post projects. |
| Comment | A Message on a Channel that is attached to a host entity, in a core-only install. A scenario word for UX01, not a second entity. | Core | Same as Message | Same as Message | Uses Channel + Message + Panel. Does not require forum, Redis, a queue, or WebSocket. |
| Host entity | The host record a Panel is embedded into (a task, a ticket, a page). Not a chatom entity. | Host | Host primary key | Host-owned | A Panel may name one host model. The host is not a Channel. |
| Forum Topic | The forum companion's 1:1 sidecar of a Channel whose type is the forum topic type. | Forum companion | The Channel id (primary key of the sidecar). No independent topic id | Companion-owned overlay | Exactly one Channel. Dies with that Channel. Does not own posts, members, or the last-message pointer. |
| Forum Post | The public forum name for a Message on a forum topic Channel. A projection, not a second message store. | Core owns the Message; forum owns forum-only overlays (votes, moderation rows, search documents) | The Message id | Message trust, plus forum projection rules | A Forum Post is a Message. Hiding, voting, and search documents refer to that Message id. |
| Vote | A forum companion ballot on one Forum Post by one Membership. | Forum companion | `(message id, member id)` in the forum vote table | Companion-owned | Targets a Message. Does not create a core entity. |
| Accepted answer | A Forum Topic pointer at one Message, plus who accepted it and when. | Forum companion | `accepted_message_id` on the topic sidecar | Companion-owned | The pointer is a Message id. The actor reference is a Membership, not a new identity. |
| Category | Forum taxonomy for a Forum Topic. | Forum companion | Forum category id | Companion-owned | Classifies a Forum Topic. Not a Channel and not a Panel. |
| Moderation | Forum companion actions that change how a Forum Post or Forum Topic is shown (hide, restore, close, pin). | Forum companion | Companion audit row | Trusted moderator Membership, or trusted/system execution | Does not create a second Message. Does not change core ownership. |
| Extension | A namespaced document or behaviour registration supplied by a companion or the consumer. | The package that registers it | Namespaced id | Compiled definition after freeze | Attaches through a declared core seam. Unknown actions fail closed. |
| Capability | An optional behaviour that can be absent, disabled, or enabled. See `domain-boundary.md`. | The package that owns the behaviour | Capability id | Compiled flag plus installation | May be gated by a Panel feature flag. Absence is not a silent default implementation. |
| Core | The conversation engine and its extension mechanisms. It does not know feature-package namespaces. | `packages/core` target boundary | Package `axioma-studio/chatom` | Trusted installed code | Feature packages and the consumer depend on it. It does not depend on them. |
| Companion | An optional package that adds a domain or an infrastructure behaviour and depends only on core's public surface. | That package | Composer package name | Trusted installed code | May use declared seams. Must not be imported by core and must not write core-owned tables. |
| Adapter | A package that binds an external system (bot runtime, push provider, broadcast backend) to a core contract. | That package | Package name plus contract it implements | Trusted installed code | Core may hold the contract and an infrastructure-free default. The adapter is not a second core entity. |
| Consumer | The host application that installs a subset of packages and supplies host identity. | Host application | Application | Trusted application code | Depends on installed packages. Is not required to install companions it does not use. |
| Driver | A swappable implementation of one declared core axis (broadcast, storage, push, search, presence). | Core owns the contract; a companion or the consumer owns a real implementation | Driver name on that axis | Compiled binding | Selected by configuration. A null or in-memory default exists so core boots without the companion. |
| Policy | The authorization rule set for an action on a Channel or Message. | Core, overridable per Panel through the declared policy map | Policy binding | Server-evaluated | Reads Membership and Channel type. A client-supplied role is not a Policy. |
| Model | The concrete class a Panel binds to one core entity for its storage boundary. | Core entity; the class may be a Panel-specific subclass | Entity key → class | Server-owned | A Forum Message model is still a Message, not a new entity. |
| Implementer API | The documented public surface a consumer or companion is allowed to use: contracts, facade, config, and declared extension points. | Core public surface | The public inventory, not an internal class list | Trusted caller | UX05 replacements (identity, model, policy, driver, extension) go through this surface only. |
| Trusted/system execution | An explicit way for a job or moderator action to run with a declared system Actor and a separate policy contract. | Core application contract | The system Actor in its namespace | Trusted only when the call path is the system contract | Not the same as a missing Actor. Not a Viewer. |
| Storage boundary | The set of tables that hold one Panel's conversation rows. | Core schema ownership for core entities; companion schema ownership for companion tables | Table namespace | Server-owned | Dedicated storage, or an explicit alias of one namespace. See D06. |
| Dedicated storage | Tables that hold only one Panel's rows. Isolation is the table boundary. | Core | Prefix or explicit table map | Server-owned | A missing `panel` filter is not a leak, because foreign rows are not in the table. |
| Alias (storage) | Two Panel ids that intentionally name the same storage namespace. They are one boundary, not two isolated Panels. | Core | The shared namespace, named as an alias | Server-owned | Must be declared. Must not be described as isolation. |
| Shared isolation | The claim that one shared table isolates Panels by a discriminator column alone. | Nobody: this mode is unsupported | — | — | Not a valid relationship. Rejected until a later phase specifies comprehensive scoping. See D06. |
| Connection | The database connection that belongs to one storage boundary's consistency scope. | Core configuration | Connection name | Compiled definition | Mutations and their delivery intent commit on this connection. |
| Delivery intent | The durable record that a committed mutation should be handed to a delivery capability. | Delivery companion when that capability is enabled | Intent id on the panel connection | Same transaction as the mutation | Not a global bus. A separate global outbox does not share ACID with the panel database. |
| Isolated space | UX03's name for one Panel that does not share storage with another Panel. | Core | Panel id plus dedicated storage, or an explicit non-isolation alias | Same as Panel | Overlapping extension names across spaces are still namespaced ids, not one global enum. |
| Optional dependency | A companion, driver, queue, Redis, or WebSocket that UX01 does not require. | The optional package | Package or driver name | Absent until installed | Absence must leave core comments working. |
| Bootstrap | Starting core with no companion installed and with only the default Panel. | Core | The L0 install | Trusted code | Must not create companion tables or require a broker. |
| Job | A queued unit of work that re-enters the same application contract with an explicit context. | Core orchestration; the queue is optional infrastructure | Job identity | Trusted when dispatched by core or a companion | Carries Actor, Panel, and connection explicitly. A job is not a Viewer. |
| Cache | Ephemeral coordination or presence state. Not a source of truth for a committed Message. | The capability that owns it | Cache key scoped to the storage boundary | Best-effort | Must not be the only proof that a send completed. |
| Event routing | How a committed change is named and delivered to realtime or webhooks. | Delivery and broadcast capabilities | Event name plus scope | Untrusted on the wire; server-scoped before send | A panel name in an envelope does not replace server-side scoping. |
| Client | A TypeScript or other caller of the public wire. It is not an identity and not a source of truth. | Client package | Client build | Untrusted input | Sends intents. Reads Viewer projections. Reconciles; it does not own history. |
| ChatAgent | A bot Actor. The handler key selects an adapter. The bot's reasoning does not live in core. | Core contract `ChatAgent`; adapter owns the runtime | Actor id plus handler key | Host-resolved Actor | A bot is an Actor in its own table. It is not a host user and not a Membership. |

## Forbidden and ambiguous synonyms

These words do not create extra concepts. Use the canonical term.

| Do not use as a second concept | Use instead | Why |
|:--|:--|:--|
| Tenant, site, workspace, UI panel, Filament panel, ChatTenant | Panel | No tenant contract exists. A name collision with UI panels is not a domain split. |
| User, as a chatom entity | Actor, or Host identity when the host account is meant | Core does not own authentication. |
| `user_id` as a person model | Actor id inside the host namespace | Column name is a legacy alias of the Actor reference. |
| Participant table, mixed morph as the default identity | Actor + Membership | A morph is not the default. People and bots stay separately addressable. |
| ChannelMember as a different thing from Membership | Membership | `ChannelMember` is the current PHP alias. See CH-202. |
| Viewer as "the logged-in user" | Viewer | The projection audience can differ from the Sender and from the caller's Membership. |
| Topic id, thread-as-topic | Forum Topic | The sidecar's identity is the Channel id. |
| Post as a stored twin of Message | Forum Post | The post is the Message. Forum tables hang off the Message id. |
| Shared schema isolation, "the panel column isolates" | Dedicated storage, or an explicit storage Alias | A discriminator is not isolation. D06. |
| System send with no actor | Trusted/system execution | Absence of an Actor is not a policy. |

## CH-201 — canonical rows

These four words are frozen. Each row is the only meaning later surfaces may use.

| ID | Term | Canonical row |
|:--|:--|:--|
| CH-201-Actor | Actor | Host-resolved subject identified by `(namespace, id)`. Owner: host resolver contract plus core reference. Not a Membership and not a Viewer. |
| CH-201-Participant | Participant | The Actor while a Membership exists. Not an identity model and not a table. |
| CH-201-Membership | Membership | One Actor's seat in one Channel, identified by `(channel id, actor id)`, including role and participation state. Owner: core. |
| CH-201-Viewer | Viewer | The Actor a projection is rendered for. Owner: core projection seam. Authorization at read time, not a stored identity. |

## Actor, Membership, and Viewer

They may all refer to the same person and still be different facts.

| Question | Actor | Membership | Viewer |
|:--|:--|:--|:--|
| Who is this subject? | Yes | No | No |
| What may they do in this Channel? | No, not without a seat | Yes: role and grants | No |
| What may they see right now? | No | No | Yes |
| Survives leaving the Channel? | Yes | The seat remains as history; active participation ends | Only while a projection is built |
| Can two Panels share one? | The same host Actor id can appear in two namespaces or twice; it is still one concept | No: a seat is per Channel, and Channels are per Panel storage boundary | A projection is built per request scope |

Examples:

1. A person writes a comment. The resolver yields an Actor. The Channel has a Membership for that Actor. The HTTP response is a Viewer projection for that same Actor. Three facts, one person.
2. A moderator and a guest are two Memberships. Both can be Viewers of the same Channel. The moderator's projection includes a hidden Forum Post; the guest's does not. The Message and its Sender stay the same.
3. A bot `ChatAgent` is an Actor with a handler key. It may also have a Membership. Its adapter is not the Actor.
4. A restore job uses Trusted/system execution with an explicit system Actor. It is not "no actor", and it is not a Viewer unless some projection is later built for a person.

## Trust boundaries

1. A panel id in a route, host, header, or body is untrusted input. It becomes a Panel only after registry resolution and an access check. Moving the field from JSON to a URL does not raise trust.
2. A client-supplied user id, role, permission, or sender override is untrusted. The Actor is whatever the host resolver returns.
3. Installed consumer and companion PHP is trusted code and can bypass the HTTP API. Checks on the supported extension paths stop accidental bypass. They are not a sandbox.
4. A Viewer projection is not a copy of the stored Message. Later loss of Membership stops future reads. It does not rewrite the committed Message or promise to unsend bytes.

## CH-204 — forum public language

| ID | Public name | Canonical mapping |
|:--|:--|:--|
| CH-204-Topic | Forum Topic | 1:1 sidecar of a Channel. Identity = Channel id. Owner = forum companion. Conversational state stays on the Channel. |
| CH-204-Post | Forum Post | Public name of a Message on that Channel. Identity = Message id. Owner of the message = core. Forum owns only overlays that point at that id. |

Current code matches this shape: `ForumTopic` uses `channel_id` as its primary key, and forum votes, search documents, and moderation actions refer to forum posts as messages. A new Topic identity is not introduced.

## CH-202 — handed to P09

Not decided as a rename in this item.

| Field | Value |
|:--|:--|
| Claim | CH-202 ChannelMember naming |
| Semantic target | Public language is Membership (CH-201). The current PHP class `ChannelMember` and the column `user_id` are legacy aliases of Membership and Actor id. |
| Compatibility condition | P00.3 mode is `migration/deprecation`. P09.1 may change the public name only with a SemVer-visible deprecation or migration step. Empty tags and an empty local release list are not proof of zero users, so this item does not authorize an unconditional rename or an unconditional alias layer. |
| Owner | P09.1, consuming D02 and this semantic target |
| This item | Does not rename symbols and does not add aliases in code. |

## UX noun index

Every noun in UX01 and UX03–UX05 resolves to one glossary row.

| Scenario | Noun | Glossary term |
|:--|:--|:--|
| UX01 | Comment | Comment |
| UX01 | External / host entity | Host entity |
| UX01 | Core-only | Core |
| UX01 | Redis, queue, WebSocket | Optional dependency |
| UX01 | Bootstrap | Bootstrap |
| UX03 | Isolated space | Isolated space |
| UX03 | Overlapping ids | Actor; Channel; Message — ids are panel-scoped, not global |
| UX03 | Extension name | Extension |
| UX03 | Storage | Storage boundary |
| UX03 | Auth | Policy |
| UX03 | Job | Job |
| UX03 | Cache | Cache |
| UX03 | Event routing | Event routing |
| UX03 | Client | Client |
| UX04 | Forum | Companion (forum package) |
| UX04 | Topic | Forum Topic |
| UX04 | Post | Forum Post |
| UX04 | Vote | Vote |
| UX04 | Moderation | Moderation |
| UX04 | Accepted answer | Accepted answer |
| UX04 | Category | Category |
| UX04 | Extension point | Implementer API |
| UX04 | Companion integrity | Companion |
| UX05 | Consumer | Consumer |
| UX05 | Identity | Actor |
| UX05 | Model | Model |
| UX05 | Policy | Policy |
| UX05 | Driver | Driver |
| UX05 | Extension | Extension |
| UX05 | Implementer API | Implementer API |
