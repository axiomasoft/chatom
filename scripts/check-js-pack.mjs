/** Verify the exact npm publication file list, without producing tarballs. */
import { execFileSync } from "node:child_process";
import { globSync, readFileSync } from "node:fs";
import { dirname } from "node:path";

for (const manifestPath of globSync("packages/*/package.json").sort()) {
  const manifest = JSON.parse(readFileSync(manifestPath, "utf8"));
  if (manifest.private) continue;
  const [pack] = JSON.parse(execFileSync("npm", ["pack", "--dry-run", "--json", "--ignore-scripts"], { cwd: dirname(manifestPath), encoding: "utf8", stdio: ["ignore", "pipe", "pipe"] }));
  const invalid = pack.files.filter(({ path }) =>
    /(?:^|\/)(?:__tests__|tests|src|js)(?:\/|$)/.test(path) ||
    (!path.startsWith("dist/") && !/^(?:package\.json|(?:readme|license|licence|notice|changelog)(?:\.[^/]*)?)$/i.test(path)),
  );
  if (invalid.length) throw new Error(`${manifest.name}: unexpected packed files ${invalid.map(({ path }) => path).join(", ")}`);
  console.log(`${manifest.name}: npm pack --dry-run (${pack.files.length} files) OK`);
}
