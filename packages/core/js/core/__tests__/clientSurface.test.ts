import { readFileSync, writeFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { describe, expect, it } from "vitest";

const repoRoot = join(dirname(fileURLToPath(import.meta.url)), "../../../../..");
const indexPath = join(dirname(fileURLToPath(import.meta.url)), "../index.ts");
const goldenPath = join(
  repoRoot,
  "tests/Arch/__snapshots__/client-surface.snapshot.txt",
);

function collectExportSurface(source: string): string {
  const lines: string[] = [];
  const exportBlock =
    /export\s+(type\s+)?\{([^}]+)\}\s+from\s+['"]([^'"]+)['"];/g;
  let match: RegExpExecArray | null;

  while ((match = exportBlock.exec(source)) !== null) {
    if (match[2] === undefined || match[3] === undefined) {
      throw new Error('Invalid export declaration.');
    }
    const isType = Boolean(match[1]);
    const from = match[3];
    const names = match[2]
      .split(",")
      .map((part) => part.trim())
      .filter(Boolean)
      .map((part) => part.replace(/^type\s+/, ""))
      .map((name) => `${isType ? "type" : "value"} ${name} from ${from}`);

    lines.push(...names);
  }

  if (/export function createChatomClient/.test(source)) {
    lines.push("function createChatomClient");
  }

  lines.sort();

  return `${lines.join("\n")}\n`;
}

describe("client export surface snapshot (P02.4)", () => {
  it("matches the frozen export manifest", () => {
    const source = readFileSync(indexPath, "utf8");
    const manifest = collectExportSurface(source);

    if (process.env.CHATOM_UPDATE_CLIENT_SURFACE === "1") {
      writeFileSync(goldenPath, manifest, "utf8");
    }

    const golden = readFileSync(goldenPath, "utf8");
    expect(manifest).toBe(golden);
  });
});
