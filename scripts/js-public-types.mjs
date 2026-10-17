import { existsSync, readdirSync, readFileSync } from "node:fs";
import { resolve, relative, join } from "node:path";
import ts from "typescript";

function files(directory) {
  return readdirSync(directory, { withFileTypes: true }).flatMap((entry) => {
    if (["node_modules", "dist", "coverage"].includes(entry.name)) return [];
    const path = join(directory, entry.name);
    return entry.isDirectory() ? files(path) : [path];
  });
}

/** Runtime assertions through unknown erase the compiler's compatibility check. */
export function checkRuntimeAssertions(paths) {
  const errors = [];
  for (const path of paths) {
    const source = readFileSync(path, "utf8");
    let script = source;
    if (path.endsWith(".vue")) {
      script = source.replace(/[^\r\n]/g, " ");
      for (const match of source.matchAll(/<script\b[^>]*>([\s\S]*?)<\/script>/g)) {
        const start = match.index + match[0].indexOf(">") + 1;
        script = script.slice(0, start) + match[1] + script.slice(start + match[1].length);
      }
    }
    const ast = ts.createSourceFile(path, script, ts.ScriptTarget.Latest, true, path.endsWith(".tsx") ? ts.ScriptKind.TSX : ts.ScriptKind.TS);
    const unwrap = (node) => ts.isParenthesizedExpression(node) ? unwrap(node.expression) : node;
    const unknown = (node) => ts.isParenthesizedTypeNode(node) ? unknown(node.type) : node.kind === ts.SyntaxKind.UnknownKeyword;
    const visit = (node) => {
      if (ts.isAsExpression(node) || ts.isTypeAssertionExpression(node)) {
        const inner = unwrap(node.expression);
        if ((ts.isAsExpression(inner) || ts.isTypeAssertionExpression(inner)) && unknown(inner.type)) {
          const { line, character } = ast.getLineAndCharacterOfPosition(node.getStart(ast));
          errors.push(`${path}:${line + 1}:${character + 1}: runtime double assertion through unknown`);
        }
      }
      ts.forEachChild(node, visit);
    };
    visit(ast);
  }
  if (errors.length) throw new Error(errors.join("\n"));
  return { files: paths.length };
}

function typeExports(value) {
  if (!value || typeof value !== "object") return [];
  return Object.entries(value).flatMap(([key, target]) => key === "types" && typeof target === "string" ? [target] : typeExports(target));
}

/** Follow package-owned public declarations, while keeping framework internals opaque. */
export function checkPublicTypes(root) {
  root = resolve(root);
  const packages = readdirSync(join(root, "packages"), { withFileTypes: true }).filter((entry) => entry.isDirectory()).flatMap((entry) => {
    const directory = join(root, "packages", entry.name);
    let manifest;
    try { manifest = JSON.parse(readFileSync(join(directory, "package.json"), "utf8")); } catch (error) { if (error.code === "ENOENT") return []; throw error; }
    if (!manifest.exports) return [];
    const targets = [...new Set(typeExports(manifest.exports))];
    const declarations = filesIncludingDist(directory).filter((path) => /\.d\.(?:ts|mts|cts)$/.test(path));
    const roots = targets.flatMap((target) => {
      if (!target.includes("*")) return [resolve(directory, target)];
      const pattern = new RegExp(`^${resolve(directory, target).split("*").map((part) => part.replace(/[.*+?^${}()|[\]\\]/g, "\\$&")).join(".*")}$`);
      const matches = declarations.filter((path) => pattern.test(path));
      if (!matches.length) throw new Error(`${manifest.name}: no declarations match ${target}`);
      return matches;
    });
    if (!roots.length) throw new Error(`${manifest.name}: no public declaration entrypoints`);
    return [{ name: manifest.name, directory, roots }];
  });
  if (!packages.length) throw new Error("No public JavaScript packages found");
  const rootNames = packages.flatMap((pkg) => pkg.roots);
  for (const path of rootNames) readFileSync(path, "utf8");
  const program = ts.createProgram(rootNames, { strict: true, noEmit: true, skipLibCheck: true, module: ts.ModuleKind.NodeNext, moduleResolution: ts.ModuleResolutionKind.NodeNext, target: ts.ScriptTarget.ES2022 });
  const checker = program.getTypeChecker();
  const owned = (node) => node && packages.some((pkg) => node.getSourceFile().fileName.startsWith(`${pkg.directory}/dist/`));
  const errors = new Set();
  const declarations = new Set();
  const seenTypes = new Set();
  const report = (node, path) => {
    const file = node.getSourceFile();
    const { line, character } = file.getLineAndCharacterOfPosition(node.getStart(file));
    errors.add(`${relative(root, file.fileName)}:${line + 1}:${character + 1}: public any (${path})`);
  };
  // TypeScript erases private member types in declarations. Their apparent
  // inferred any is inaccessible; protected subclass contracts remain checked.
  const hidden = (node) => ts.getModifiers(node)?.some((modifier) => modifier.kind === ts.SyntaxKind.PrivateKeyword);
  const symbolOwned = (symbol) => symbol?.declarations?.some((node) => owned(node) && !hidden(node));
  const inspectType = (type, node, path) => {
    if (!type) return;
    if (type.flags & ts.TypeFlags.Any) { report(node, path); return; }
    if (type.getSymbol() && !symbolOwned(type.getSymbol())) return;
    if (type.aliasSymbol && !symbolOwned(type.aliasSymbol)) return;
    if (seenTypes.has(type)) return;
    seenTypes.add(type);
    if (type.isUnionOrIntersection()) for (const part of type.types) inspectType(part, node, path);
    const symbol = type.getSymbol() ?? type.aliasSymbol;
    for (const argument of type.aliasTypeArguments ?? []) inspectType(argument, node, `${path} type argument`);
    if (type.flags & ts.TypeFlags.Object && type.objectFlags & ts.ObjectFlags.Reference) {
      for (const argument of checker.getTypeArguments(type)) inspectType(argument, node, `${path} type argument`);
    }
    // Framework types deliberately contain implementation any. Their explicit
    // type arguments above are still our public contract and must be checked.
    if (symbol && !symbolOwned(symbol)) return;
    if (!(type.flags & ts.TypeFlags.Object)) return;
    for (const kind of [ts.SignatureKind.Call, ts.SignatureKind.Construct]) {
      for (const signature of checker.getSignaturesOfType(type, kind)) {
        const declaration = signature.getDeclaration();
        if (declaration && !owned(declaration)) continue;
        inspectType(checker.getReturnTypeOfSignature(signature), declaration ?? node, `${path} return`);
        for (const parameter of signature.getParameters()) inspectType(checker.getTypeOfSymbolAtLocation(parameter, declaration ?? node), declaration ?? node, `${path} parameter ${parameter.name}`);
      }
    }
    for (const info of checker.getIndexInfosOfType(type)) inspectType(info.type, node, `${path} index`);
    for (const property of checker.getPropertiesOfType(type)) {
      if (property.declarations?.length && !symbolOwned(property)) continue;
      inspectSymbol(property, `${path}.${property.name}`);
    }
  };
  const inspectDeclaration = (declaration, path) => {
    if (!owned(declaration) || hidden(declaration) || declarations.has(declaration)) return;
    declarations.add(declaration);
    const visit = (node) => {
      if (hidden(node)) return;
      if (node.kind === ts.SyntaxKind.AnyKeyword) report(node, path);
      if (ts.isTypeQueryNode(node)) {
        // Re-exporting the type of a callable exposes its inferred signature,
        // even when the implementation lives in a dependency.
        const type = checker.getTypeAtLocation(node);
        for (const signature of checker.getSignaturesOfType(type, ts.SignatureKind.Call)) {
          inspectType(checker.getReturnTypeOfSignature(signature), node, `${path} inferred return`);
          for (const parameter of signature.getParameters()) inspectType(checker.getTypeOfSymbolAtLocation(parameter, node), node, `${path} inferred parameter ${parameter.name}`);
        }
      }
      if (ts.isIdentifier(node)) {
        const symbol = checker.getSymbolAtLocation(node);
        if (symbol) inspectSymbol(symbol, `${path} -> ${node.text}`);
      }
      ts.forEachChild(node, visit);
    };
    visit(declaration);
    if (declaration.name) inspectType(checker.getTypeAtLocation(declaration.name), declaration, path);
  };
  const symbols = new Set();
  const inspectSymbol = (symbol, path) => {
    if (symbol.flags & ts.SymbolFlags.Alias) symbol = checker.getAliasedSymbol(symbol);
    if (symbols.has(symbol) || !symbolOwned(symbol)) return;
    symbols.add(symbol);
    for (const declaration of symbol.declarations ?? []) inspectDeclaration(declaration, path);
  };
  for (const path of rootNames) {
    const source = program.getSourceFile(path);
    if (!source) throw new Error(`Cannot load public entrypoint ${path}`);
    const module = checker.getSymbolAtLocation(source);
    if (module) for (const symbol of checker.getExportsOfModule(module)) inspectSymbol(symbol, `${relative(root, path)}:${symbol.name}`);
  }
  if (errors.size) throw new Error([...errors].join("\n"));
  // A package's JS sources: its own `js` plus the `js` of every module it hosts.
  const sourceRoots = (pkg) => [join(pkg.directory, "js"), ...moduleDirectories(pkg.directory).map((module) => join(module, "js"))].filter((path) => existsSync(path));
  const runtime = packages.flatMap((pkg) => sourceRoots(pkg).flatMap(files)).filter((path) => /\.(?:ts|tsx|vue)$/.test(path) && !/\.d\.ts$|(?:\.test|\.spec)\./.test(path));
  checkRuntimeAssertions(runtime);
  return { packages: packages.map((pkg) => pkg.name), entrypoints: rootNames.length, declarations: declarations.size, runtimeFiles: runtime.length };
}

function moduleDirectories(directory) {
  const modules = join(directory, "modules");
  return existsSync(modules) ? readdirSync(modules, { withFileTypes: true }).filter((entry) => entry.isDirectory()).map((entry) => join(modules, entry.name)) : [];
}

function filesIncludingDist(directory) {
  return readdirSync(directory, { withFileTypes: true }).flatMap((entry) => {
    if (["node_modules", "coverage", "src", "tests"].includes(entry.name)) return [];
    const path = join(directory, entry.name);
    return entry.isDirectory() ? filesIncludingDist(path) : [path];
  });
}
