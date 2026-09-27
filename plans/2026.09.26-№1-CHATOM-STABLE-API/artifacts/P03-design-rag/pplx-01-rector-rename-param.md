# pplx-01 — Rector: rename method/property/param and named arguments

- Tool: perplexity-web search · Date: 2026-09-26
- Query: "Rector PHP 2.x RenameMethodRector RenamePropertyRector configuration: does renaming a method parameter also rename named arguments at call sites? Is there a configurable rule to rename a parameter (RenameParam) and update named arguments `name:` in calls?"

## Answer (verbatim)

No—RenameMethodRector renames method calls, not parameters in a method signature, and RenamePropertyRector is for property accesses. Their documented configurations do not rename parameter names or named arguments at call sites.
I couldn't find a built-in configurable RenameParam rule for renaming a method parameter and updating matching named arguments such as oldName: $value. Rector's RenameParamToMatchTypeRector is a different rule: it derives a parameter name from its type; it isn't a general old-name → new-name mapping.

## Practical approach

For a controlled codebase, write a custom Rector rule that matches the target method declaration and changes the parameter name, then updates Arg::$name on calls that resolve to that method. Rector's custom-rule documentation shows how to implement and register AST transformations.
Be careful to update only calls that actually resolve to the renamed method—matching on the argument label alone could change unrelated calls. Also account for overrides, interfaces, trait methods, and calls through aliases or dynamic dispatch if they occur in your codebase. PHP treats named argument labels as parameter names, so a renamed declaration with unchanged named-argument call sites can cause runtime errors.
You can verify the exact rules available in your installed Rector 2.x version with vendor/bin/rector list-rules or by searching its rules/ source; Rector's repository documents running the tool against your codebase with --dry-run to inspect proposed changes.

Sources:
1. https://getrector.com/documentation/custom-rule
2. https://wiki.php.net/rfc/named_params
3. https://github.com/rectorphp/rector
