# pplx-02 — ts-morph rename semantics; .vue support

- Tool: perplexity-web search · Date: 2026-09-26
- Query: "ts-morph rename identifier across project: Node.rename() uses language service findRenameLocations; does it rename occurrences in string literals or object property keys used as wire fields; does ts-morph support .vue single file components?"

## Answer (verbatim)

Node.rename() is a semantic symbol rename, not a project-wide text replacement. It updates references TypeScript recognizes as references to that symbol; string/comment matches are opt-in, and ordinary object keys used as wire fields should not be assumed to follow a variable rename.

## Strings and object keys

- By default, rename does not search strings or comments. You can enable renameInStrings: true and renameInComments: true, but that finds matching text; it does not know whether a string is an API field, a translation key, or an unrelated label. Review those edits carefully.
- A property key such as { userId: value } is a separate property name. Renaming the variable userId does not generally rename that key merely because the spelling matches.
- If the code uses shorthand { userId }, the rename behavior can change the emitted property name depending on TypeScript's prefix/suffix rename setting. By default it becomes { newName }; with usePrefixAndSuffixText: true, it can preserve the old key as { userId: newName }.
- For wire-format fields—JSON keys, form names, database columns, event payload keys—rename the property/key deliberately or use a targeted migration. Don't turn on renameInStrings as a substitute for understanding the contract.

## Vue SFCs

Not directly as first-class .vue files in the standard ts-morph Project / TypeScript source-file workflow. Vue SFCs are a custom format; Vue's official tooling adds SFC support through vue-tsc and the Vue language service, which understand and map embedded script and template code.
A practical approach is to use ts-morph for .ts/.tsx files, and use Vue-aware tooling (or extract and transform SFC blocks with source mapping) for .vue files. Vue's official guidance specifically recommends vue-tsc for SFC type checking; that is not the same as ts-morph gaining native .vue rename support.

Sources:
1. https://ts-morph.com/manipulation/renaming
2. https://vuejs.org/guide/typescript/overview
