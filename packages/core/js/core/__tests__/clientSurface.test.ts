import { existsSync, globSync, readFileSync } from "node:fs";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import ts from "typescript";
import { beforeAll, describe, expect, it } from "vitest";

const repoRoot = resolve(dirname(fileURLToPath(import.meta.url)), "../../../../..");
const goldenPath = join(repoRoot, "tests/Arch/__snapshots__/client-surface.snapshot.txt");
interface Manifest {
  name: string;
  private?: boolean;
  exports: Record<string, string | { types: string; import?: string; default?: string }>;
}

// Project approved npm owner names while keeping every frozen symbol/kind line in its section.
// Unknown subpaths are never rewritten.
const approvedHeaderNames = new Map([
  ["@axiomasoft/chatom/forum", "@axiomasoft/chatom-forum"],
  ["@axiomasoft/chatom/forum/vue", "@axiomasoft/chatom-forum/vue"],
  ["@axiomasoft/chatom/forum/vue/style.css", "@axiomasoft/chatom-forum/vue/style.css"],
  ["@axiomasoft/chatom/attachments", "@axiomasoft/chatom-attachments"],
  ["@axiomasoft/chatom/attachments/vue", "@axiomasoft/chatom-attachments/vue"],
  ["@axiomasoft/chatom/attachments/vue/style.css", "@axiomasoft/chatom-attachments/vue/style.css"],
  ["@axiomasoft/chatom/attachments/react", "@axiomasoft/chatom-attachments/react"],
  ["@axiomasoft/chatom/attachments/react/style.css", "@axiomasoft/chatom-attachments/react/style.css"],
  ["@axiomasoft/chatom/poll/vue", "@axiomasoft/chatom-poll/vue"],
  ["@axiomasoft/chatom/poll/vue/style.css", "@axiomasoft/chatom-poll/vue/style.css"],
  ["@axiomasoft/chatom/poll/react", "@axiomasoft/chatom-poll/react"],
  ["@axiomasoft/chatom/poll/react/style.css", "@axiomasoft/chatom-poll/react/style.css"],
  ["@axiomasoft/chatom/voice-message/vue", "@axiomasoft/chatom-voice-message/vue"],
  ["@axiomasoft/chatom/voice-message/vue/style.css", "@axiomasoft/chatom-voice-message/vue/style.css"],
  ["@axiomasoft/chatom/voice-message/react", "@axiomasoft/chatom-voice-message/react"],
  ["@axiomasoft/chatom/voice-message/react/style.css", "@axiomasoft/chatom-voice-message/react/style.css"],
]);
const approvedMetadataAssets = [
  "@axiomasoft/chatom-forum/package.json",
  "@axiomasoft/chatom-attachments/package.json",
  "@axiomasoft/chatom-poll/package.json",
  "@axiomasoft/chatom-voice-message/package.json",
];
interface SurfaceSection { name: string; symbols: string[] }

function parseSurface(surface: string): SurfaceSection[] {
  const sections: SurfaceSection[] = [];
  let section: SurfaceSection | undefined;
  for (const line of surface.replace(/\n$/, "").split("\n")) {
    const header = /^\[(.+)\]$/.exec(line);
    if (header?.[1]) {
      section = { name: header[1], symbols: [] };
      sections.push(section);
    } else {
      if (!section) throw new Error(`Surface line outside a section: ${line}`);
      section.symbols.push(line);
    }
  }
  return sections;
}

function sortedSections(sections: SurfaceSection[]): SurfaceSection[] {
  expect(new Set(sections.map((section) => section.name)).size, "unique client surface sections").toBe(sections.length);
  return sections.slice().sort((a, b) => a.name.localeCompare(b.name, "en"));
}

function assertClientSurface(actual: SurfaceSection[], golden: string): void {
  const expected = parseSurface(golden).map((section) => ({
    ...section, name: approvedHeaderNames.get(section.name) ?? section.name,
  }));
  expected.push(...approvedMetadataAssets.map((name) => ({ name, symbols: ["asset"] })));
  expect(sortedSections(actual)).toEqual(sortedSections(expected));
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
  const golden = readFileSync(goldenPath, "utf8");
  let actual: SurfaceSection[] = [];
  beforeAll(() => { actual = parseSurface(collectExportSurface()); });

  function changedSection(name: string, change: (section: SurfaceSection) => void): SurfaceSection[] {
    const mutant = actual.map((section) => ({ ...section, symbols: [...section.symbols] }));
    const section = mutant.find((entry) => entry.name === name);
    if (!section) throw new Error(`Missing negative-control section: ${name}`);
    change(section);
    return mutant;
  }

  it("matches exported names and kinds, including aliases and export-star declarations", () => {
    assertClientSurface(actual, golden);
  });

  it("normalizes section order for both actual and frozen expected sections", () => {
    const reversedGolden = parseSurface(golden).slice().reverse().map((section) => `[${section.name}]\n${section.symbols.join("\n")}\n`).join("");
    assertClientSurface(actual.slice().reverse(), reversedGolden);
  });

  it.each([
    ["@axiomasoft/chatom-attachments/vue", "function attachments"],
    ["@axiomasoft/chatom-poll/vue", "function poll"],
    ["@axiomasoft/chatom-voice-message/vue", "function voiceMessage"],
    ["@axiomasoft/chatom", "type FileReference"],
    ["@axiomasoft/chatom-forum", "class ForumClient"],
    ["@axiomasoft/chatom-forum/vue", "function forum"],
  ])("rejects a missing symbol or alias from %s", (name, symbol) => {
    const mutant = changedSection(name, (section) => {
      expect(section.symbols).toContain(symbol);
      section.symbols = section.symbols.filter((entry) => entry !== symbol);
    });
    expect(() => { assertClientSurface(mutant, golden); }).toThrow();
  });

  it("rejects a changed symbol kind", () => {
    const mutant = changedSection("@axiomasoft/chatom-attachments/vue", (section) => {
      expect(section.symbols).toContain("function attachments");
      section.symbols = section.symbols.map((entry) => entry === "function attachments" ? "value attachments" : entry);
    });
    expect(() => { assertClientSurface(mutant, golden); }).toThrow();
  });

  it.each([...approvedHeaderNames.values(), ...approvedMetadataAssets])("rejects the missing section %s", (name) => {
    expect(actual.some((section) => section.name === name)).toBe(true);
    expect(() => { assertClientSurface(actual.filter((section) => section.name !== name), golden); }).toThrow();
  });

  it("rejects an unexpected exported symbol", () => {
    const mutant = changedSection("@axiomasoft/chatom-poll/vue", (section) => { section.symbols.push("function unexpectedExport"); });
    expect(() => { assertClientSurface(mutant, golden); }).toThrow();
  });

  it("rejects an unapproved asset subpath", () => {
    expect(() => { assertClientSurface([...actual, { name: "@axiomasoft/chatom-attachments/extra.json", symbols: ["asset"] }], golden); }).toThrow();
  });

  it.each(approvedMetadataAssets)("requires the exact metadata asset kind for %s", (name) => {
    const mutant = changedSection(name, (section) => { section.symbols = ["value metadata"]; });
    expect(() => { assertClientSurface(mutant, golden); }).toThrow();
  });

  it("rejects duplicate sections", () => {
    expect(() => { assertClientSurface([...actual, { name: "@axiomasoft/chatom-attachments/package.json", symbols: ["asset"] }], golden); }).toThrow();
  });

  it.each([
    ["@axiomasoft/chatom-attachments/vue", "@axiomasoft/chatom/attachments/vue"],
    ["@axiomasoft/chatom-forum", "@axiomasoft/chatom/forum"],
  ])("rejects an unapproved actual header rename from %s", (name, replacement) => {
    const mutant = changedSection(name, (section) => { section.name = replacement; });
    expect(() => { assertClientSurface(mutant, golden); }).toThrow();
  });
});
