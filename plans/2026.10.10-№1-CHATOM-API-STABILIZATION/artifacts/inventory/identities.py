#!/usr/bin/env python3
"""Extract chatom persisted and published identities from the source tree (read-only).

Usage: python3 -I identities.py /absolute/path/to/chatom /absolute/output.json

Lexical extraction over packages/*: console command signatures, config roots and
top-level keys, publish tags, migration wrappers, schema component steps, route
names, plugin ids, capability ids, node slugs, event wire keys, error codes, env
variables, middleware aliases, broadcast channel prefixes and npm exports. It is
evidence for knowledge/identities, not a parser of PHP semantics; P1 turns the
frozen subset into owned snapshot fixtures under tests/.
"""
import hashlib
import json
import re
import subprocess
import sys
from pathlib import Path


def owner_of(path: Path, root: Path) -> str:
    return path.relative_to(root).parts[1]


def php_files(root: Path):
    for package in sorted((root / "packages").iterdir()):
        src = package / "src"
        if src.is_dir():
            yield from sorted(src.rglob("*.php"))


def main() -> int:
    root = Path(sys.argv[1]).resolve()
    out = Path(sys.argv[2])
    result: dict = {
        "baseline": subprocess.run(["git", "-C", str(root), "rev-parse", "HEAD"], capture_output=True, text=True).stdout.strip(),
        "method": "lexical extraction over packages/*; no PHP evaluation",
        "commands": [], "config": [], "publish_tags": [], "migrations": [], "schema_steps": [],
        "routes": [], "plugin_ids": [], "capabilities": [], "nodes": [], "event_wire_keys": [],
        "error_codes": [], "env": [], "middleware_aliases": [], "broadcast_channels": [], "npm_exports": [],
    }

    for file in php_files(root):
        text = file.read_text()
        owner = owner_of(file, root)
        rel = str(file.relative_to(root))
        m = re.search(r"\$signature\s*=\s*'([^']+)'", text, re.S)
        if m:
            sig = " ".join(m.group(1).split())
            name = sig.split(" ")[0]
            options = sorted(set(re.findall(r"\{(--[a-z0-9-]+)", sig)))
            arguments = [a for a in re.findall(r"\{([a-z_]+)[?*]?(?:\s*:|\})", sig)]
            result["commands"].append({"name": name, "owner": owner, "arguments": arguments, "options": options, "class": rel})
        for tag in re.findall(r"publishes\(\s*\[.*?\]\s*,\s*'([a-z0-9-]+)'", text, re.S):
            result["publish_tags"].append({"tag": tag, "owner": owner, "source": rel})
        for alias in re.findall(r"aliasMiddleware\(\s*'([^']+)'", text):
            result["middleware_aliases"].append({"alias": alias, "owner": owner})
        if file.name.endswith("Plugin.php"):
            m = re.search(r"const string ID\s*=\s*'([^']+)'", text)
            if m:
                result["plugin_ids"].append({"id": m.group(1), "owner": owner, "class": rel})
        for cap in re.findall(r"new CapabilityDefinition\(\s*'([a-z_]+)'", text):
            result["capabilities"].append({"id": cap, "owner": owner, "source": rel})
        m = re.search(r"const string SLUG\s*=\s*'([^']+)'", text)
        if m and "NodeDefinition::make(self::SLUG)" in text:
            result["nodes"].append({"slug": m.group(1), "owner": owner, "class": rel})
        for slug in re.findall(r"NodeDefinition::make\('([a-z0-9.-]+)'\)", text):
            if owner != "testkit" and "Contracts" not in rel and "/Documents/NodeDefinition.php" not in rel:
                result["nodes"].append({"slug": slug, "owner": owner, "class": rel})
        if re.search(r"function steps\(\)", text):
            comp = re.search(r"function id\(\)[^{]*\{\s*return '([a-z0-9_-]+)'", text)
            for step in re.findall(r"'(\d{4}_\d{2}_\d{2}_\d{6}_[a-z0-9_]+)'\s*=>\s*[A-Za-z0-9_\\]+::class", text):
                result["schema_steps"].append({"component": comp.group(1) if comp else None, "step": step, "owner": owner, "source": rel})
            for retired, note in re.findall(r"'(\d{4}_\d{2}_\d{2}_\d{6}_[a-z0-9_]+)'\s*=>\s*'([^']+)'", text):
                result["schema_steps"].append({"component": comp.group(1) if comp else None, "step": retired, "retired": note, "owner": owner, "source": rel})
        if re.search(r"enum \w*ErrorCode\b", text):
            for case, value in re.findall(r"case (\w+) = '([^']+)';", text):
                result["error_codes"].append({"code": value, "case": case, "owner": owner, "enum": rel})
        if file.name in ("OutboxEvent.php", "WebhookEvent.php"):
            for case, value in re.findall(r"case (\w+) = '([^']+)';", text):
                result["event_wire_keys"].append({"key": value, "case": case, "owner": owner, "enum": rel})
        for key in re.findall(r"wireKey:\s*'([a-z_.]+)'", text):
            result["event_wire_keys"].append({"key": key, "owner": owner, "source": rel})
        for prefix in re.findall(r"_PREFIX\s*=\s*'(chatom\.[a-z.]+)'", text):
            result["broadcast_channels"].append({"prefix": prefix, "owner": owner, "source": rel})

    for package in sorted((root / "packages").iterdir()):
        owner = package.name
        for cfg in sorted((package / "config").glob("*.php")) if (package / "config").is_dir() else []:
            text = cfg.read_text()
            keys = re.findall(r"^    '([a-z_]+)' =>", text, re.M)
            result["config"].append({"root": cfg.stem, "owner": owner, "keys": keys, "file": str(cfg.relative_to(root))})
            for env in sorted(set(re.findall(r"env\('([A-Z0-9_]+)'", text))):
                result["env"].append({"name": env, "owner": owner, "file": str(cfg.relative_to(root))})
        mig = package / "database" / "migrations"
        if mig.is_dir():
            for wrapper in sorted(mig.glob("*.php")):
                text = wrapper.read_text()
                fields = dict(re.findall(r"protected string \$(space|component|step) = '([^']+)';", text))
                result["migrations"].append({"basename": wrapper.stem, "owner": owner, **fields})
        routes = package / "routes" / "api.php"
        if routes.is_file():
            text = re.sub(r"(?m)^\s*//.*$", "", routes.read_text())
            group = re.search(r"Route::name\('([a-z.]+)'\)", text)
            prefix = "chatom." + (group.group(1) if group else "")
            for method, uri, name in re.findall(r"Route::(get|post|put|patch|delete)\(\s*'([^']+)'[^;]*?->name\('([^']+)'\)", text, re.S):
                result["routes"].append({"name": prefix + name, "method": method.upper(), "uri": uri, "owner": owner})
        manifest = package / "package.json"
        if manifest.is_file():
            data = json.loads(manifest.read_text())
            for subpath in (data.get("exports") or {}):
                result["npm_exports"].append({"package": data["name"], "subpath": subpath, "owner": owner})

    payload = json.dumps(result, ensure_ascii=False, indent=1, sort_keys=False)
    out.write_text(payload + "\n")
    print(hashlib.sha256((payload + "\n").encode()).hexdigest(), {k: len(v) for k, v in result.items() if isinstance(v, list)})
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
