# P09 naming

D24 closed the naming list. P09.3 does not rename PHP, config, wire, or columns.
This note is a **current** upgrade claim: [Release truth](/reference/release-truth).

| ID | Spelling that stays |
| --- | --- |
| NAME-PANEL | `Panel` |
| NAME-MEMBER | `ChannelMember`, `chatom_members`, config `members` |
| NAME-FORUM-POST | Forum Post is public language for a Message. No second table or class. |
| NAME-ACTOR | `accepted_by_member_id` |
| NAME-SCHEMA | `PanelTablesBuilder` |
| NAME-A14 | current boolean, timestamp, metadata, and state spellings |
| NAME-VENDOR | `chatom/forum`, `chatom/poll`, `chatom/voice` |
| NAME-CORE | `axioma-studio/chatom` |
| NAME-LAYOUT | technical-first tree, except the later Reactions pilot |

There is no forward data migration and no `down()`. Upgrade is a code deploy of the same names. Version-anchored extraction steps: [Packed extraction](./packed-extraction).
