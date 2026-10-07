**FINDINGS.** One important defect in dependent PR selection.

**Major.** Confidence: high. `scripts/quality/MutationPlan.php:234`

Trigger: a pull request changes source in a package and in one of its dependencies. For example, an existing `packages/forum/src/*.php` file together with `packages/core/src/*.php`. Forum requires `axiomasoft/chatom`.

The closure adds a downstream package only when `!isset($affected[$package])`. Forum is already stored as file scope, so it stays `{full: false}`. `plan()` then keeps only that changed file (`scripts/quality/MutationPlan.php:264`). Untouched dependents of core, such as attachments, webhooks, and testkit, still become full-package scopes.

Consequence: the changed dependent’s other zone files are omitted. A single well-tested file can meet that zone’s floor (security 95/95, consistency 90/90, general 75/90) while the rest of the dependent zone is not mutated for the dependency change. The workflow stays green because those zones never enter the matrix.

Owning correction: if a required package is affected, set the dependent’s `full` flag to true even when that dependent already has a file-level selection.
