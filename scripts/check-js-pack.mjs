/** Verify the exact npm publication file list, without producing tarballs. */
import { execFileSync } from "node:child_process";
import { globSync, readFileSync } from "node:fs";
import { dirname } from "node:path";

const exportTargets = (value) => typeof value === "string" ? [value] : Object.values(value ?? {}).flatMap(exportTargets);

for (const manifestPath of globSync("packages/*/package.json").sort()) {
  const manifest = JSON.parse(readFileSync(manifestPath, "utf8"));
  if (manifest.private) continue;
  const [pack] = JSON.parse(execFileSync("npm", ["pack", "--dry-run", "--json", "--ignore-scripts"], { cwd: dirname(manifestPath), encoding: "utf8", stdio: ["ignore", "pipe", "pipe"] }));
  const invalid = pack.files.filter(({ path }) =>
    /(?:^|\/)(?:__tests__|tests|src|js)(?:\/|$)/.test(path) ||
    (!path.startsWith("dist/") && !/^(?:package\.json|(?:readme|license|licence|notice|changelog)(?:\.[^/]*)?)$/i.test(path)),
  );
  if (invalid.length) throw new Error(`${manifest.name}: unexpected packed files ${invalid.map(({ path }) => path).join(", ")}`);
  // Every published subpath, including its CSS, must be present in the tarball.
  const packed = new Set(pack.files.map(({ path }) => path));
  const missing = exportTargets(manifest.exports).filter((target) => {
    const path = target.replace(/^\.\//, "");
    if (!path.includes("*")) return !packed.has(path);
    const pattern = new RegExp(`^${path.split("*").map((part) => part.replace(/[.*+?^${}()|[\]\\]/g, "\\$&")).join(".+")}$`);
    return ![...packed].some((file) => pattern.test(file));
  });
  if (missing.length) throw new Error(`${manifest.name}: exports missing from the tarball: ${missing.join(", ")}`);
  console.log(`${manifest.name}: npm pack --dry-run (${pack.files.length} files) OK`);
}
