# pplx-04-editor-node-versioning

- **Tool:** perplexity-web (search)
- **Date:** 2026-10-01
- **Session:** task:plan-design 2026.09.27-№1-CHATOM-RC1 P08 (claude-opus-5-5/high)
- **Query:** ProseMirror Tiptap Lexical how to version custom node schema and migrate stored JSON documents, handling unknown node types without data loss, upgrade node attributes on load
- **Status:** provenance only; contract-changing claims verified in `http-01-registry-probes.md` or marked in `research/P08-design-rag.md`.

## Answer (as received; long code samples and repeated prose condensed)

Treat editor JSON as a versioned application format, not as something the current editor schema can safely "fix" on load. Keep the stored source untouched until you've migrated and validated it; if the current schema can't represent part of a document, don't save a normalized editor snapshot over the original.

Version and migrate explicitly: store an application-level envelope { "format": "tiptap-json", "schemaVersion": 4, "document": {...} }. Keep schemaVersion separate from business revision. Define deterministic, one-version-at-a-time migrations (v2 → v3 → v4) over plain JSON, before parsing into the editor. Make each migration pure and test it against fixtures from every supported old version.
For custom node changes: prefer additive changes (attributes with defaults); for an incompatible representation change, migrate to a new node type or explicitly transform; keep readers for old formats as long as old records must open.
Lexical's serialization guidance recommends additive evolution, warns against changing/removing meaning of existing properties, advises registering a new node type for incompatible representations. Its built-in version field is deprecated and is not a substitute for an application-managed document version.

Preserve unknown nodes: ProseMirror/Tiptap schemas are strict; Tiptap's default handling may strip unknown content; enableContentCheck emits contentError.
Lossless options: (1) keep a compatibility extension registered for the old type, rendered as placeholder/read-only; (2) migrate unknown node JSON into a generic "opaque/unsupported node" storing the original payload (type, attributes, marks, children), restore when a compatible editor is available; (3) preserve original JSON separately, open read-only, require explicit recovery. Don't initialize an editor that may silently discard data and then persist its output. A flat atom placeholder cannot losslessly retain nested editable content unless stored in an opaque payload.

Upgrade attributes on load: do attribute upgrades in the migration/normalization layer before constructing the editor document; distinguish "absent" from stored null, validate types/enums, record whether a migration changed the document; if validation fails, retain the original, report, avoid autosave.
Collaborative (Yjs): JSON doesn't preserve history; avoid mixed-version clients editing one live document; stop collaboration on content errors. Release flow: migrate a copy, validate, deploy compatible readers, then permit editing; keep pre-migration state for rollback.

Sources: 1. https://lexical.dev/docs/serialization/ 2. https://tiptap.dev/docs/guides/invalid-schema 3. https://tiptap.dev/docs/editor/core-concepts/introduction 4. https://prosemirror.net/docs/ref/version/0.24.0.html
