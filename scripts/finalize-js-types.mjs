import { readdirSync, readFileSync, writeFileSync } from "node:fs";
import { join, resolve } from "node:path";
import { pathToFileURL } from "node:url";
import ts from "typescript";

/** Restore the source-level contracts erased by Vue's declaration generator. */
export function finalizeVueDeclaration(source, filename = "component.vue.d.ts") {
  const ast = ts.createSourceFile(filename, source, ts.ScriptTarget.Latest, true, ts.ScriptKind.TS);
  const edits = [];
  const replace = (node, text) => edits.push({ start: node.getStart(ast), end: node.end, text });
  const callbacks = (node, result) => {
    if (ts.isFunctionTypeNode(node) && node.type.kind === ts.SyntaxKind.AnyKeyword) replace(node.type, result);
    ts.forEachChild(node, (child) => callbacks(child, result));
  };
  const visit = (node) => {
    if (ts.isTypeAliasDeclaration(node) && node.name.text === "__VLS_Slots") {
      // A Vue slot returns normalized VNodes, while an emitted event is void.
      callbacks(node.type, 'import("vue").VNode[]');
    }
    if (ts.isImportTypeNode(node) && ts.isLiteralTypeNode(node.argument) && ts.isStringLiteral(node.argument.literal) && node.argument.literal.text === "vue" && node.qualifier?.getText(ast) === "DefineComponent") {
      const args = node.typeArguments ?? [];
      for (const index of [7, 10]) if (args[index]) callbacks(args[index], "void");
      // Vue-tsc's final TypeEl generic is any even when the DOM root is unknown.
      // Keep that root opaque; fragments and text roots need not be Elements.
      if (args.length === 20 && args[19].kind === ts.SyntaxKind.AnyKeyword) replace(args[19], "unknown");
    }
    ts.forEachChild(node, visit);
  };
  visit(ast);
  for (const edit of edits.sort((a, b) => b.start - a.start)) source = source.slice(0, edit.start) + edit.text + source.slice(edit.end);
  return source;
}

// Explicit .vue.js specifiers resolve Vue declarations in Node16 and bundler
// mode. Consumers do not need an ambient *.vue shim.
export function finalize(directory) {
  for (const entry of readdirSync(directory, { withFileTypes: true })) {
    const path = join(directory, entry.name);
    if (entry.isDirectory()) {
      finalize(path);
    } else if (entry.name.endsWith(".d.ts")) {
      let source = readFileSync(path, "utf8");
      if (entry.name.endsWith(".vue.d.ts")) source = finalizeVueDeclaration(source, path);
      writeFileSync(path, source.replace(/(["'])([^"']+\.vue)\1/g, "$1$2.js$1"));
    } else if (entry.name.endsWith(".css")) {
      writeFileSync(`${path}.d.ts`, "export {};\n");
      writeFileSync(path.replace(/\.css$/, ".d.css.ts"), "export {};\n");
    } else if (entry.name === "chatom-widget.js") {
      writeFileSync(join(directory, "chatom-widget.d.ts"), "export {};\n");
    }
  }
}

if (process.argv[1] && import.meta.url === pathToFileURL(resolve(process.argv[1])).href) finalize("dist");
