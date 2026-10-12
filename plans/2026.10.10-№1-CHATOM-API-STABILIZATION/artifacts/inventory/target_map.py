#!/usr/bin/env python3
"""Generate the chatom per-type target map from the AST baseline (read-only on code).

Usage: python3 -I target_map.py baseline.json target-map.json [target-map.md]

Input is artifacts/inventory/baseline.json (scan.php output at 1f3dd861). The script applies
the normative rules of knowledge/target-structure: PSR-4 roots after P3, FQCN-preserving
relocation of whole packages, and the explicit EXPLICIT/NEW tables below (the only FQCN or
publication changes). Every baseline type receives exactly one record. Changing a rule here is
a plan amendment: regenerate, re-hash and update knowledge/target-structure and type-map.
"""
import hashlib
import json
import sys
from collections import defaultdict

ROOTS = [  # longest prefix first; target PSR-4 roots of axiomasoft/chatom and the testkit
    ("Chatom\\Attachments\\", "packages/core/modules/attachments/src/", "attachments"),
    ("Chatom\\VoiceMessage\\", "packages/core/modules/voice-message/src/", "voice-message"),
    ("Chatom\\Poll\\", "packages/core/modules/poll/src/", "poll"),
    ("Chatom\\Webhooks\\", "packages/core/modules/webhooks/src/", "webhooks"),
    ("Chatom\\Forum\\", "packages/core/modules/forum/src/", "forum"),
    ("Chatom\\Testkit\\", "packages/testkit/src/", "testkit"),
    ("Chatom\\", "packages/core/src/", "core"),
]

MARK = {"api": "Api", "spi:call": "SpiC", "spi:implement": "SpiI", "internal": "internal"}

# fqcn -> (target fqcn | None for retire | same, action, phase, target marker | None = unchanged, reason)
EXPLICIT = {
    # ---- core: leaf and ownership corrections (F15)
    "Chatom\\Storage\\Contracts\\DriverFactory": ("Chatom\\Plugins\\Contracts\\DriverFactory", "move+change", "P2", None,
        "F15: Storage does not know push/search/presence/broadcast; make(Container, string) -> make(Container, DriverKind, string)"),
    "Chatom\\Support\\Models\\Concerns\\HasChatomKey": ("Chatom\\Spaces\\Models\\Concerns\\HasChatomKey", "move", "P2", None,
        "F15: runtime-aware model concern (SpaceRegistry/Configuration) leaves the Support leaf"),
    "Chatom\\Support\\Models\\Concerns\\ResolvesConfiguredModel": ("Chatom\\Spaces\\Models\\Concerns\\ResolvesConfiguredModel", "move", "P2", None,
        "F15: reads StorageSettings; same zone as HasChatomSpace"),
    # ---- core: dead or unsafe supported members (F06, F07, F09)
    "Chatom\\Messages\\Contracts\\MessageContributor": (None, "change", "P2", None,
        "F06/F04: resourceFields() and eagerLoads() removed; batch hydrate(Space, list<Message>) replaces relation magic"),
    "Chatom\\Messages\\Contracts\\SearchDriver": (None, "change", "P2", None,
        "F07/P2: indexMessage/deleteMessage removed; search(SearchQuery): SearchResult with SpaceId"),
    "Chatom\\Configuration\\Data\\CompileContext": (None, "change", "P2", None,
        "F09: unsafePipelineReplacements leaves the supported shape (internal compile input)"),
    "Chatom\\Outbox\\OutboxWriter": (None, "change", "P2", None,
        "F09: completeLocked() becomes @internal; append/intent API stays SpiC (used by webhooks dispatcher)"),
    "Chatom\\Outbox\\OutboxRelay": ("Chatom\\Outbox\\Internal\\OutboxRelay", "close+move", "P2", "internal",
        "F22: the relay command moves to core; no module calls the relay any more"),
    # ---- core: identity/space correctness (F08, F19, F23, F24)
    "Chatom\\Realtime\\Contracts\\BroadcastDriver": (None, "change", "P2", None,
        "F23: toChannel/toPresence(SpaceId, ...) and toUser(ActorRef, ...); non-default space channel names carry the space"),
    "Chatom\\Notifications\\Contracts\\PushDriver": (None, "change", "P2", None,
        "F24: send(ActorRef)/sendBulk(list<ActorRef>) instead of string|int userId"),
    "Chatom\\Documents\\Data\\MessageDocument": (None, "change", "P2", None,
        "F19: mention attrs actorType/actorId; legacy userId read-upgraded as historical user"),
    "Chatom\\Agents\\Triggers\\MentionTrigger": (None, "change", "P2", None,
        "F16: structured mention set instead of body regex"),
    "Chatom\\Messages\\Exceptions\\MessageRejectedException": (None, "change", "P2", None,
        "P3 audit: typed RejectionReason instead of free string; machine reason string kept"),
    # ---- core: event neutrality (F12)
    "Chatom\\Events\\EventFamily": (None, "change", "P2", None,
        "F12: bool $webhook removed; shared/viewer field classification comes from the family schema"),
    "Chatom\\Events\\EventEnvelope": (None, "change", "P2", None,
        "F12: VIEWER_KEYS removed; redaction by schema classification"),
    # ---- core: plugin declaration (F13, D8 parity with AzGuard)
    "Chatom\\Plugins\\PluginManifest": (None, "change", "P2", None,
        "F13/F02/F03: package, requires, optional removed; resourceRoot added; databases kept"),
    "Chatom\\Attributes\\Spi": (None, "change", "P2", None,
        "kind: SpiKind enum instead of string constants CALL/IMPLEMENT"),
    "Chatom\\Plugins\\PluginRegistrar": (None, "change", "P2", None,
        "driver(DriverKind,...), mediaProbe(), messageFiles(); capability() limited to non-core ids"),
    "Chatom\\Plugins\\Plugins": (None, "change", "P2", None,
        "module(Application, class-string<Plugin>): bool for self-gated distribution modules"),
    "Chatom\\Capabilities\\Enums\\Capability": (None, "change", "P2", None,
        "case Attachments = 'attachments': the message-files concept is core vocabulary, provider is a module"),
    "Chatom\\Operations\\Pipeline\\OperationContext": (None, "change", "P2", None,
        "F10: replaceCommand() may not change actor/space/target/channel type; final validators run after the last replacement"),
    # ---- attachments
    "Chatom\\Attachments\\Contracts\\AttachmentProbe": (None, "retire", "P2", None,
        "F02: replaced by Chatom\\Storage\\Contracts\\MediaProbe registered per MediaKind"),
    "Chatom\\Attachments\\Enums\\AttachmentType": (None, "retire", "P2", None,
        "F02: replaced by Chatom\\Storage\\Enums\\MediaKind (same string values; stored column values unchanged)"),
    "Chatom\\Attachments\\Internal\\Services\\NullAttachmentProbe": (None, "retire", "P2", None,
        "no probe registered = no enrichment; no global default binding"),
    "Chatom\\Attachments\\Data\\AttachmentData": (None, "change", "P2", None,
        "type: MediaKind"),
    "Chatom\\Attachments\\AttachmentsServiceProvider": (None, "change", "P2", None,
        "self-gated by chatom.modules; no Message::resolveRelationUsing, no global probe binding"),
    "Chatom\\Attachments\\Internal\\Plugin\\AttachmentsCapabilityEvaluator": (None, "change", "P2", None,
        "evaluates the core Capability::Attachments for its provider; registered through messageFiles()"),
    # ---- voice-message
    "Chatom\\VoiceMessage\\Internal\\Probes\\FfprobeAttachmentProbe": ("Chatom\\VoiceMessage\\Internal\\Probes\\FfprobeMediaProbe", "rename", "P2", None,
        "implements core MediaProbe for MediaKind::Voice"),
    "Chatom\\VoiceMessage\\Testing\\FakeAttachmentProbe": ("Chatom\\VoiceMessage\\Testing\\FakeMediaProbe", "rename", "P2", "api",
        "test double of the owner, implements core MediaProbe; consumers instantiate it (Api)"),
    "Chatom\\VoiceMessage\\VoiceMessagePlugin": (None, "change", "P2", None,
        "no requires: [chatom.attachments]; declares mediaProbe(MediaKind::Voice, ...)"),
    "Chatom\\VoiceMessage\\VoiceMessageServiceProvider": (None, "change", "P2", None,
        "self-gated; no AttachmentProbe binding"),
    "Chatom\\VoiceMessage\\Exceptions\\MediaProbeUnavailableException": (None, "change", "P2", None,
        "message references Chatom\\Storage\\Contracts\\MediaProbe"),
    # ---- forum
    "Chatom\\Forum\\Internal\\Models\\ForumAttachment": (None, "retire", "P2", None,
        "F03: forum does not subclass a sibling model; the forum-space attachment model is host-scaffolded"),
    "Chatom\\Forum\\ForumPlugin": (None, "change", "P2", None,
        "no requires: [chatom.attachments]"),
    "Chatom\\Forum\\ForumSpaceProvider": (None, "change", "P2", None,
        "no 'attachment' model and no 'attachments' feature default; host subclass adds both"),
    "Chatom\\Forum\\ForumServiceProvider": (None, "change", "P2", None, "self-gated by chatom.modules"),
    # ---- poll
    "Chatom\\Poll\\PollServiceProvider": (None, "change", "P2", None, "self-gated by chatom.modules"),
    # ---- webhooks
    "Chatom\\Webhooks\\Contracts\\WebhookSecretStore": (None, "change", "P2", None,
        "F08: current/previous/rotate(SpaceId, WebhookEndpointId, ...)"),
    "Chatom\\Webhooks\\Enums\\WebhookEvent": (None, "change", "P2", None,
        "classified as open enum of subscribable shared core families; plugin families by validated key"),
    "Chatom\\Webhooks\\Internal\\Console\\RelayCommand": ("Chatom\\Webhooks\\Internal\\Console\\RetryDeliveriesCommand", "rename", "P2", None,
        "F22: outbox drain moves to core chatom:relay; module keeps chatom:webhooks:retry for due deliveries"),
    "Chatom\\Webhooks\\Internal\\Console\\RedriveCommand": (None, "change", "P2", None,
        "command name chatom:redrive -> chatom:webhooks:redrive (owner prefix)"),
    "Chatom\\Webhooks\\WebhooksServiceProvider": (None, "change", "P2", None, "self-gated; 'enabled' key retired"),
    # ---- broadcasting/presence/search become core adapters (P3, F20)
    "Chatom\\Broadcasting\\BroadcastingServiceProvider": (None, "retire", "P3", None,
        "F20: ChatomServiceProvider registers core adapters; remove from bootstrap/providers.php"),
    "Chatom\\Presence\\PresenceServiceProvider": (None, "retire", "P3", None, "F20: as above"),
    "Chatom\\Search\\SearchServiceProvider": (None, "retire", "P3", None, "F20: as above"),
    "Chatom\\Broadcasting\\BroadcastingPlugin": ("Chatom\\Broadcasting\\Internal\\BroadcastingPlugin", "close+move", "P3", "internal",
        "F20: core-owned adapter declaration"),
    "Chatom\\Presence\\PresencePlugin": ("Chatom\\Presence\\Internal\\PresencePlugin", "close+move", "P3", "internal",
        "F20: core-owned adapter declaration; routes gated by chatom.route.endpoints"),
    "Chatom\\Search\\SearchPlugin": ("Chatom\\Search\\Internal\\SearchPlugin", "close+move", "P3", "internal",
        "F20: core-owned adapter declaration; route gated by chatom.route.endpoints"),
    "Chatom\\Search\\Internal\\Drivers\\DatabaseSearchDriver": (None, "change", "P2", None,
        "P2 audit: explicit SpaceId, ids only, no attachments capability lookup"),
    # ---- testkit (F17)
    "Chatom\\Testkit\\StagedAttachment": ("Chatom\\Attachments\\Testing\\StagedAttachment", "move", "P2", None,
        "F17: domain fixture belongs to its owner; testkit keeps core-only harness"),
}

# new supported or internal types: fqcn -> (marker, phase, reason)
NEW = {
    "Chatom\\Plugins\\Enums\\DriverKind": ("api", "P2", "closed: Storage, Push, Search, Presence, Broadcast"),
    "Chatom\\Attributes\\SpiKind": ("api", "P2", "closed: Call, Implement; #[Spi(kind: SpiKind::...)] replaces string constants (AzGuard D9 parity)"),
    "Chatom\\Realtime\\Contracts\\ChannelNamer": ("spi:implement", "P2", "replaceable channel/user/presence naming; default keeps chatom.channel.{id} (D11, D15)"),
    "Chatom\\Realtime\\Internal\\DefaultChannelNamer": ("internal", "P2", "space/tenant segments, dot-free segment encoding"),
    "Chatom\\Spaces\\Contracts\\TenantContext": ("spi:implement", "P2", "current(): ?TenantKey; host adapter for any tenancy library (D15)"),
    "Chatom\\Spaces\\Data\\TenantKey": ("api", "P2", "opaque readonly tenant identity, canonical segment encoding"),
    "Chatom\\Spaces\\Internal\\NullTenantContext": ("internal", "P2", "default: no tenancy, central context"),
    "Chatom\\Spaces\\Exceptions\\TenantContextMismatchException": ("api", "P2", "queued chatom work executed outside its captured tenant context fails closed"),
    "Chatom\\Spaces\\Contracts\\SpaceSelector": ("spi:implement", "P2", "request -> space id selector; default reads the space input; result still validated"),
    "Chatom\\Spaces\\Internal\\InputSpaceSelector": ("internal", "P2", "default SpaceSelector"),
    "Chatom\\Storage\\Contracts\\MediaProbe": ("spi:implement", "P2", "probe(UploadedFile, MediaKind, MediaProbeResult): MediaProbeResult"),
    "Chatom\\Storage\\Enums\\MediaKind": ("api", "P2", "closed: image, document, voice, video (stored values)"),
    "Chatom\\Storage\\Data\\MediaProbeResult": ("spi:call", "P2", "readonly server-authoritative facts (durationMs, waveform, width, height, extra)"),
    "Chatom\\Storage\\Data\\FileReference": ("api", "P2", "readonly message file view: index, kind, url, sizeBytes, name, meta"),
    "Chatom\\Storage\\Contracts\\MessageFileSource": ("spi:implement", "P2", "batch files(Space, list<string> messageIds): array<string, list<FileReference>>"),
    "Chatom\\Messages\\Data\\SearchQuery": ("spi:call", "P2", "SpaceId, channelId, text, limit, cursor"),
    "Chatom\\Messages\\Data\\SearchResult": ("spi:call", "P2", "list<string> messageIds + nextCursor; core rehydrates and re-authorizes"),
    "Chatom\\Messages\\Contracts\\RejectionReason": ("spi:implement", "P2", "string-backed enum contract: code(): string, category()"),
    "Chatom\\Messages\\Enums\\RejectionCode": ("api", "P2", "closed core reasons: muted, not_allowed, reply/parent/content failures"),
    "Chatom\\Repair\\Contracts\\EnumeratesProjectionTargets": ("spi:implement", "P2", "optional capability of a ProjectionRebuilder for chatom:repair --scan"),
    "Chatom\\Repair\\Data\\ScanPage": ("spi:call", "P2", "bounded ids + cursor + high-water mark"),
    "Chatom\\Agents\\Triggers\\TextMentionTrigger": ("spi:call", "P2", "explicit opt-in @type:id text policy"),
    "Chatom\\Http\\Enums\\EndpointGroup": ("api", "P3", "closed: Presence, Typing, Search; values of chatom.route.endpoints"),
    "Chatom\\Outbox\\Internal\\Console\\RelayCommand": ("internal", "P2", "core chatom:relay --limit (identity kept, owner core)"),
    "Chatom\\Storage\\Internal\\MediaProbes": ("internal", "P2", "unique per-kind probe registry"),
    "Chatom\\Attachments\\Internal\\Plugin\\AttachmentFileSource": ("internal", "P2", "implements MessageFileSource"),
    "Chatom\\Repair\\Internal\\Services\\ThreadRootRebuilder": ("internal", "P1", "chatom:repair thread-root: bounded backfill of messages.thread_root_id (D16, F33)"),
    "Chatom\\Messages\\MessageVisibility": ("spi:call", "P1", "the one message visibility rule: stream()/forViewer()/decided(), constrain(query), shows(message) (D18)"),
    "Chatom\\Forum\\Topics\\Internal\\Services\\ForumTopicWithheldPointers": ("internal", "P1", "masks topic first/accepted pointers of a post the viewer is not shown (D18, retroactive for P1.5 3d3ee909)"),
}


def root_for(fqcn: str):
    for prefix, path, owner in ROOTS:
        if fqcn.startswith(prefix):
            return prefix, path, owner
    raise ValueError(fqcn)


def target_path(fqcn: str) -> str:
    prefix, path, _ = root_for(fqcn)
    return path + fqcn[len(prefix):].replace("\\", "/") + ".php"


def main() -> int:
    baseline = json.load(open(sys.argv[1]))
    records = []
    for fqcn, t in sorted(baseline["types"].items()):
        target, action, phase, marker, reason = EXPLICIT.get(fqcn, (None, None, None, None, None))
        if action == "retire":
            tgt = None
        else:
            tgt = target or fqcn
        relocated = t["owner"] in ("attachments", "voice-message", "poll", "webhooks", "forum", "broadcasting", "presence", "search")
        if action is None:
            action, phase = ("relocate", "P3") if relocated else ("keep", None)
        records.append({
            "fqcn": fqcn, "owner": t["owner"], "path": t["path"], "kind": t["kind"],
            "marker": MARK[t["marker"]],
            "target": tgt,
            "target_owner": root_for(tgt)[2] if tgt else None,
            "target_path": target_path(tgt) if tgt else None,
            "target_marker": MARK[marker] if marker else (MARK[t["marker"]] if tgt else None),
            "action": action, "phase": phase, "reason": reason,
        })
    for fqcn, (marker, phase, reason) in sorted(NEW.items()):
        if fqcn in baseline["types"]:
            raise SystemExit(f"NEW type already exists: {fqcn}")
        records.append({"fqcn": None, "owner": None, "path": None, "kind": None, "marker": None,
                        "target": fqcn, "target_owner": root_for(fqcn)[2], "target_path": target_path(fqcn),
                        "target_marker": MARK[marker], "action": "new", "phase": phase, "reason": reason})
    missing = sorted(set(EXPLICIT) - set(baseline["types"]))
    if missing:
        raise SystemExit("EXPLICIT names unknown types: " + ", ".join(missing))
    targets = [r["target"] for r in records if r["target"]]
    if len(targets) != len(set(targets)):
        raise SystemExit("duplicate target FQCN: " + ", ".join(sorted({t for t in targets if targets.count(t) > 1})))
    for r in records:  # rule 2: publication is the attribute, location follows it
        if r["target"] and (("\\Internal\\" in r["target"]) != (r["target_marker"] == "internal")):
            raise SystemExit(f"location/marker mismatch: {r['target']} {r['target_marker']}")
    doc = {"baseline": baseline["baseline"], "source": "artifacts/inventory/baseline.json",
           "roots": [{"prefix": p, "path": d, "owner": o} for p, d, o in ROOTS], "types": records}
    payload = json.dumps(doc, ensure_ascii=False, indent=1) + "\n"
    open(sys.argv[2], "w").write(payload)
    counts = defaultdict(int)
    for r in records:
        counts[r["action"]] += 1
    print(hashlib.sha256(payload.encode()).hexdigest(), dict(counts), "types", len(records))
    if len(sys.argv) > 3:
        write_markdown(records, sys.argv[3])
    return 0


def write_markdown(records, out):
    """Directory -> types listing per target owner (the body of knowledge/type-map zones)."""
    by_owner = defaultdict(lambda: defaultdict(list))
    for r in records:
        if not r["target"]:
            continue
        prefix, _, owner = root_for(r["target"])
        rel = r["target"][len(prefix):]
        directory = "/".join(rel.split("\\")[:-1]) + "/" if "\\" in rel else "./"
        name = rel.split("\\")[-1]
        tag = "" if r["target_marker"] == "internal" else f" [{r['target_marker']}]"
        note = {"keep": "", "relocate": ""}.get(r["action"], f" «{r['action']} {r['phase']}»")
        by_owner[owner][directory].append(name + tag + note)
    lines = []
    for owner in ["core", "attachments", "voice-message", "poll", "webhooks", "forum", "testkit"]:
        lines.append(f"### {owner}")
        lines.append("```text")
        for directory in sorted(by_owner[owner]):
            lines.append(f"{directory:<46}" + ", ".join(sorted(by_owner[owner][directory])))
        lines.append("```")
    retired = [r for r in records if r["action"] == "retire"]
    lines.append("### retired")
    for r in retired:
        lines.append(f"- `{r['fqcn']}` ({r['phase']}): {r['reason']}")
    open(out, "w").write("\n".join(lines) + "\n")


if __name__ == "__main__":
    raise SystemExit(main())
