# Protocol identity compatibility

The canonical plan ID is `2026.09.22-№1-CHATOM-PRODUCT-FOUNDATION`; the stable work-reference
alias remains `PLAN1`, and `CHATOM-PRODUCT-FOUNDATION-2026-09-22` remains the legacy foundation ID.

The owner authorized the correction during `design-finish`. At that point the plan directory and
all of its journal rows were still wholly untracked, so the ID was normalized before the first
durable baseline. Every in-plan pointer, `plans/ACTIVE.md`, generated carrier and pre-baseline
journal `plan_id` was updated atomically. No tracked historical plan was renamed and no product
history was rewritten.

`plan-lint` now accepts the numbered identity. Future references must use the canonical ID or
`PLAN1`; the unnumbered draft ID is not a supported alias.
