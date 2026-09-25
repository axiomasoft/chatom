# P09.4 Reactions pilot

Measured on 2026-09-24 against the engine tree after the NAME-REACTIONS move. No numeric superiority threshold.

## Before

A behaviour-preserving reaction change (add/remove, summary, event, HTTP) required opening technical folders across the engine:

| Role | Path |
|:--|:--|
| Contract | `src/Contracts/Reactions/` |
| Model | `src/Models/Reactions/` |
| Repository | `src/Repositories/Reactions/` |
| Service | `src/Services/Reactions/` |
| Events | `src/Events/Reactions/` |
| Exceptions | `src/Exceptions/Reactions/` |
| Operations | `src/Operations/ReactionTransition*` |
| Enum | `src/Enums/Reactions/` |
| HTTP | `src/Http/{Controllers,Requests,Resources}/` |
| Wiring | `ChatomServiceProvider.php`, `routes/api.php` |

Navigation: ten technical roots for one glossary term. A reviewer had to grep the term rather than open one directory. Dependency direction was implicit (HTTP → service → repository → model).

## After

Implementation colocates under `packages/core/src/Reactions/` (`Reaction`, `ReactionService`, `EloquentReactionRepository`, events, `Http/*`). Caller-public FQCNs remain real subclasses at the old paths (ADR-0003). The published contract, enum, and exception FQCNs stay in their technical folders so the P02 snapshot identity does not change.

Observed costs: dual FQCN for each bridged type; Eloquent/config still name `Chatom\Models\Reactions\Reaction`; HTTP routes import `Chatom\Reactions\Http\ReactionController`.

Observed benefits: the files that change together for a reaction transition now sit in one directory plus stable bridges. HTTP remains one extra folder because the route file must keep a single obvious controller import.

## Recommendation

**Retain.** Keep the Reactions colocation. Do not expand to Memberships or Messages on this evidence. The bridge tax is acceptable for one pilot and would multiply if applied repository-wide, which D24 already rejected. Revisit only with a later measured item.
