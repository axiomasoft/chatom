import { existsSync, globSync, readFileSync, writeFileSync } from "node:fs";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import ts from "typescript";
import { describe, expect, it } from "vitest";

const repoRoot = resolve(dirname(fileURLToPath(import.meta.url)), "../../../../..");
const goldenPath = join(repoRoot, "tests/Arch/__snapshots__/client-surface.snapshot.txt");
interface Manifest {
  name: string;
  private?: boolean;
  exports: Record<string, string | { types: string; import?: string; default?: string }>;
}

function collectExportSurface(): string {
  const entries: { name: string; path: string; asset: boolean }[] = [];
  for (const manifestPath of globSync("packages/*/package.json", { cwd: repoRoot }).sort()) {
    const manifest = JSON.parse(readFileSync(join(repoRoot, manifestPath), "utf8")) as Manifest;
    if (manifest.private) continue;
    const packageRoot = dirname(join(repoRoot, manifestPath));
    for (const [subpath, target] of Object.entries(manifest.exports)) {
      const path = typeof target === "string" ? target : target.types;
      if (subpath.includes("*")) {
        const published = typeof target === "string" ? target : (target.default ?? target.import ?? target.types);
        const files = globSync(published, { cwd: packageRoot }).sort();
        expect(files.length, `${manifest.name}${subpath} wildcard exports`).toBeGreaterThan(0);
        for (const file of files) {
          const prefix = published.slice(0, published.indexOf("*"));
          const suffix = published.slice(published.indexOf("*") + 1);
          const wildcard = `./${file}`.slice(prefix.length, suffix.length ? -suffix.length : undefined);
          entries.push({ name: `${manifest.name}${subpath.slice(1).replace("*", wildcard)}`, path: join(packageRoot, file), asset: true });
        }
      } else {
        const asset = subpath.endsWith(".css") || subpath.endsWith(".json");
        entries.push({ name: `${manifest.name}${subpath === "." ? "" : subpath.slice(1)}`, path: join(packageRoot, path), asset });
      }
    }
  }
  const program = ts.createProgram(entries.filter((entry) => !entry.asset).map((entry) => entry.path), {
    target: ts.ScriptTarget.ES2022, module: ts.ModuleKind.NodeNext, moduleResolution: ts.ModuleResolutionKind.NodeNext, skipLibCheck: true,
  });
  const checker = program.getTypeChecker();
  const lines: string[] = [];
  for (const entry of entries.sort((a, b) => a.name.localeCompare(b.name, "en"))) {
    expect(existsSync(entry.path), `${entry.name} declaration/asset exists`).toBe(true);
    lines.push(`[${entry.name}]`);
    if (entry.asset) { lines.push("asset"); continue; }
    const source = program.getSourceFile(entry.path);
    if (!source) throw new Error(`Missing declaration for ${entry.name}.`);
    const module = checker.getSymbolAtLocation(source);
    const exports = module ? checker.getExportsOfModule(module) : [];
    for (const symbol of exports.sort((a, b) => a.name.localeCompare(b.name, "en"))) {
      const target = symbol.flags & ts.SymbolFlags.Alias ? checker.getAliasedSymbol(symbol) : symbol;
      const typeOnly = symbol.declarations?.some((declaration) => ts.isExportSpecifier(declaration) && (declaration.isTypeOnly || (ts.isExportDeclaration(declaration.parent.parent) && declaration.parent.parent.isTypeOnly)));
      const kind = typeOnly ? "type" : target.flags & ts.SymbolFlags.Class ? "class" : target.flags & ts.SymbolFlags.Function ? "function" : target.flags & ts.SymbolFlags.Value ? "value" : "type";
      lines.push(`${kind} ${symbol.name}`);
    }
    if (!exports.length) lines.push("side-effect");
  }
  return `${lines.join("\n")}\n`;
}

describe("every published client subpath export surface", () => {
  it("matches exported names and kinds, including aliases and export-star declarations", () => {
    const manifest = collectExportSurface();
    if (process.env.CHATOM_UPDATE_CLIENT_SURFACE === "1") writeFileSync(goldenPath, manifest, "utf8");
    expect(manifest).toBe(readFileSync(goldenPath, "utf8"));
  });
});
