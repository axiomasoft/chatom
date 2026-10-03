# P08.6 completion

GREEN. Vue createChatom() and registerNodeRenderer() use isolated registries with checked duplicates and explicit replacement. React ChatomProvider preserves the existing chat prop and adds optional plugin factories/standalone document rendering. React ChatomContent walks base nodes, resolves extensions, merges state, threads message context and caps depth at 64. Both frameworks force server-unknown nodes through the fallback with data-node-type.

ImageRenderer, its regression tests and styles moved from core into @axiomasoft/chatom-attachments. Factories ship in attachments/poll/voice-message for Vue+React and forum for Vue; forum declares no nodes because its PHP plugin currently owns operations/UI only. React poll votes use the existing channel action API. React voice playback uses a local audio element with pause/unmount cleanup and safe missing-attachment fallback. Existing Vue helper maps/providers remain compatible.

Validation: checks/clients.log records a successful scripts/check-clients.sh (all builds, typechecks and tests); checks/package-lint.log records green publint/attw for every client package; checks/ownership.log records 10 passing ownership tests. checks/image-residue.log is empty. Focused registry/document tests: Vue 20, React 9. Updated the client API export snapshot for the declared new exports.

Ancillary changes required by publish validation: attachments composer npm ownership declaration and finalize-js-types.mjs arbitrary-extension CSS declarations for relative imports from React .d.ts files. CSS source is shared per companion, with a tiny React import wrapper. No PHP runtime behavior changed. Heavy independent review is deferred per the owner's current instruction.
