import { test } from "node:test";
import assert from "node:assert/strict";
import { mkdtempSync, mkdirSync, writeFileSync, rmSync } from "node:fs";
import { join } from "node:path";
import { tmpdir } from "node:os";
import { checkPublicTypes, checkRuntimeAssertions } from "../../scripts/js-public-types.mjs";
import { finalizeVueDeclaration } from "../../scripts/finalize-js-types.mjs";

function fixture(t, declarations, runtime = "export const version = 1;") {
  const root = mkdtempSync(join(tmpdir(), "chatom-public-types-"));
  t.after(() => rmSync(root, { recursive: true, force: true }));
  const pkg = join(root, "packages", "fixture");
  mkdirSync(join(pkg, "dist"), { recursive: true });
  mkdirSync(join(pkg, "js"));
  writeFileSync(join(pkg, "package.json"), JSON.stringify({ name: "fixture", type: "module", exports: { ".": { types: "./dist/index.d.ts" } } }));
  for (const [name, source] of Object.entries(declarations)) writeFileSync(join(pkg, "dist", name), source);
  writeFileSync(join(pkg, "js", "index.ts"), runtime);
  return root;
}

test("checks public roots and reachable private declaration types", (t) => {
  const root = fixture(t, { "index.d.ts": 'export { Api } from "./internal.js";', "internal.d.ts": "interface Nested { value: unknown; } export interface Api { nested: Nested; } interface Unreachable { value: any; }" });
  assert.deepEqual(checkPublicTypes(root).packages, ["fixture"]);
});

for (const [name, source] of Object.entries({
  nested: "interface Nested { values: Array<{ value: any }>; } export interface Api { nested: Nested; }",
  alias: "type Hidden = any; export interface Api { callback: () => Hidden; }",
  callback: "export declare function api(callback: (input: { value: any }) => void): void;",
  generic: "export interface Api<T = any> { value: T; }",
  inferred: "export declare const api: { (value: string): any; };",
  mapped: "type Hidden = { bad: any }; export type Api = { [K in keyof Hidden]: Hidden[K] };",
})) test(`rejects ${name} public any`, (t) => assert.throws(() => checkPublicTypes(fixture(t, { "index.d.ts": source })), /public any/));

test("follows public re-exported files for nested any", (t) => {
  assert.throws(() => checkPublicTypes(fixture(t, { "index.d.ts": 'export { Api } from "./internal.js";', "internal.d.ts": "export interface Api { value: Promise<any>; }" })), /public any/);
});

test("runtime checker parses assertions rather than comments and string literals", (t) => {
  const root = fixture(t, { "index.d.ts": "export declare const version: number;" }, 'const text = "as unknown as"; // value as unknown as Api\n export const value: unknown = text;');
  assert.doesNotThrow(() => checkPublicTypes(root));
  const path = join(root, "packages/fixture/js/index.ts");
  writeFileSync(path, "export const bad = ({} as unknown) as { value: string };");
  assert.throws(() => checkRuntimeAssertions([path]), /runtime double assertion/);
});

test("runtime checker rejects assertions in Vue scripts", (t) => {
  const root = fixture(t, { "index.d.ts": "export declare const version: number;" });
  const path = join(root, "packages/fixture/js/component.vue");
  writeFileSync(path, '<script setup lang="ts">const bad = {} as unknown as string;</script><template>as unknown as</template>');
  assert.throws(() => checkRuntimeAssertions([path]), /runtime double assertion/);
});

test("normalizes only Vue compiler slots, emits and opaque DOM root", () => {
  const source = 'type __VLS_Slots = { default?: (props: { name: string }) => any };\ndeclare const component: import("vue").DefineComponent<{}, {}, {}, {}, {}, Mix, Mix, { select: (id: string) => any }, string, Props, Readonly<{ onSelect?: (id: string) => any }>, {}, {}, {}, {}, string, Provide, false, {}, any>;\ntype Consumer = (input: any) => any;';
  const normalized = finalizeVueDeclaration(source);
  assert.match(normalized, /default\?: \(props: \{ name: string \}\) => import\("vue"\).VNode\[\]/);
  assert.match(normalized, /select: \(id: string\) => void/);
  assert.match(normalized, /onSelect\?: \(id: string\) => void/);
  assert.match(normalized, /false, \{\}, unknown>/);
  assert.match(normalized, /type Consumer = \(input: any\) => any/);
  assert.equal(finalizeVueDeclaration(normalized), normalized);
});

test("rejects inferred any from a utility type without an any keyword", (t) => {
  const root = fixture(t, { "index.d.ts": 'export declare const api: ReturnType<typeof JSON.parse>;' });
  assert.throws(() => checkPublicTypes(root), /public any/);
});

test("framework implementation any and erased private fields stay opaque", (t) => {
  const root = fixture(t, { "index.d.ts": 'import type { Framework } from "framework"; export interface Api { framework: Framework<string>; } export declare class Client { private state; protected implementation: unknown; public get(): string; }' });
  const library = join(root, "packages/fixture/node_modules/framework");
  mkdirSync(library, { recursive: true });
  writeFileSync(join(library, "package.json"), JSON.stringify({ name: "framework", types: "index.d.ts" }));
  writeFileSync(join(library, "index.d.ts"), 'export interface Framework<T, Internal = any> { value: T; internal: Internal; callback: (...args: any[]) => any; }');
  assert.doesNotThrow(() => checkPublicTypes(root));
});

test("explicit public any in framework arguments is still rejected", (t) => {
  assert.throws(() => checkPublicTypes(fixture(t, { "index.d.ts": 'export declare const api: Map<string, any>;' })), /public any/);
});


test("rejects borrowed inferred callable signatures with any", (t) => {
  assert.throws(() => checkPublicTypes(fixture(t, { "index.d.ts": "export declare const parse: typeof JSON.parse;" })), /public any/);
});

test("component registry retains arbitrary function/class props and its closed keys", async () => {
  const ts = (await import("typescript")).default;
  const filename = new URL("../../packages/core/dist/react/__quality_consumer.tsx", import.meta.url).pathname;
  const source = `
    import { Component, type ComponentType } from "react";
    import { type ComponentOverrides, resolveComponent } from "./components/registry.js";
    function CustomFunction(_props: { customRequired: string }) { return null; }
    class CustomClass extends Component<{ otherRequired: number }> { render() { return null; } }
    const functions: ComponentOverrides = { Avatar: CustomFunction };
    const classes: ComponentOverrides = { Message: CustomClass };
    const fallback: ComponentType<{ id: string }> = () => null;
    const Resolved = resolveComponent(functions, "Avatar", fallback);
    const element = <Resolved id="actor" />;
    // @ts-expect-error Registry keys remain closed.
    const invalid: ComponentOverrides = { UnknownKey: CustomFunction };
    void classes; void element; void invalid;
  `;
  const options = { strict: true, skipLibCheck: true, noEmit: true, target: ts.ScriptTarget.ES2022, module: ts.ModuleKind.NodeNext, moduleResolution: ts.ModuleResolutionKind.NodeNext, jsx: ts.JsxEmit.ReactJSX };
  const host = ts.createCompilerHost(options);
  const getSourceFile = host.getSourceFile.bind(host);
  host.getSourceFile = (path, languageVersion, onError, shouldCreateNewSourceFile) => path === filename ? ts.createSourceFile(filename, source, languageVersion, true, ts.ScriptKind.TSX) : getSourceFile(path, languageVersion, onError, shouldCreateNewSourceFile);
  const diagnostics = ts.getPreEmitDiagnostics(ts.createProgram([filename], options, host));
  assert.equal(diagnostics.length, 0, ts.formatDiagnosticsWithColorAndContext(diagnostics, host));
});


test("checks every Vue script and parenthesized unknown assertions", (t) => {
  const root = fixture(t, { "index.d.ts": "export declare const version: number;" });
  const path = join(root, "packages/fixture/js/component.vue");
  writeFileSync(path, '<script lang="ts">export default {};</script>\n<script setup lang="ts">const bad = ({} as (unknown)) as string;</script>');
  assert.throws(() => checkRuntimeAssertions([path]), /runtime double assertion/);
});


test("protected subclass contracts cannot expose any", (t) => {
  assert.throws(() => checkPublicTypes(fixture(t, { "index.d.ts": "export declare class Api { protected callback: (value: any) => void; }" })), /public any/);
});
