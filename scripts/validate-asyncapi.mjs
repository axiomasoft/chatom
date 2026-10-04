import { readFileSync } from "node:fs";
import { Parser } from "@asyncapi/parser";

const { document, diagnostics } = await new Parser().parse(readFileSync(process.argv[2] ?? "docs/reference/contracts/asyncapi.json", "utf8"));
const errors = diagnostics.filter((diagnostic) => diagnostic.severity === 0);
for (const diagnostic of errors) console.error(`${diagnostic.path.join(".")}: ${diagnostic.message}`);
if (!document || errors.length) process.exitCode = 1;
else console.log("AsyncAPI: 0 errors");
