# Correction after the second completed Grok pass

Grok returned one minor finding: required-only anyOf branches lost their parent object property context, so MarkTopicReadInput accepted an empty body and arbitrary keys. The correction is in the shared schema transform, not a handwritten replacement type: required-only object alternatives inherit parent property definitions and declared openness, merge branch property constraints and required keys, and then compile normally. This also preserves equivalent request alternatives in core edit-message and forum create-topic schemas.

Generated MarkTopicReadInput is now a closed union requiring post_number or message_id (both are allowed, consistent with anyOf). Compile-time controls reject {}, an arbitrary-key-only body and a valid watermark plus undeclared key; positive controls accept either watermark and both. No stale wire alias literal enters the required scan.

All package builds and all workspace typechecks pass after regeneration, including these negative controls. Forum core and Vue tests pass. generate:wire --check passes. Unchanged runtime checks retain their earlier GREEN evidence; no independent GREEN verdict is claimed for this correction. Two completed Grok rounds are retained, plus one interrupted attempt. No third completed round has been launched.

The owner questioned the review cadence and clarified the intended process: complete the agreed work, one overall independent report, then correct findings without repeated spot audits. This differs from Task's default --reviewer per-item close requirement. The current work is fully saved and the remaining explicit review acceptance policy needs reconciliation before P10.4 can be honestly terminalized under that default.
