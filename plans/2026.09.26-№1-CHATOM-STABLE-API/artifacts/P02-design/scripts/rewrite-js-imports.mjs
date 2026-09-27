// node rewrite-js-imports.mjs <file…>  — rewrites npm specifiers in-place (.ts .tsx .vue .md .mjs .stub .json)
import { readFileSync, writeFileSync } from "node:fs";
const map = [
  ["@chatom/forum/vue", "@axiomasoft/chatom-forum/vue"],
  ["@chatom/vue/style.css", "@axiomasoft/chatom/vue/style.css"],
  ["@chatom/vue/theme.css", "@axiomasoft/chatom/vue/theme.css"],
  ["@chatom/vue/theme/", "@axiomasoft/chatom/vue/theme/"],
  ["@chatom/poll/style.css", "@axiomasoft/chatom-poll/vue/style.css"],
  ["@chatom/voice/style.css", "@axiomasoft/chatom-voice/vue/style.css"],
  ["@chatom/forum", "@axiomasoft/chatom-forum"],
  ["@chatom/client", "@axiomasoft/chatom"],
  ["@chatom/react", "@axiomasoft/chatom/react"],
  ["@chatom/widget", "@axiomasoft/chatom/widget"],
  ["@chatom/vue", "@axiomasoft/chatom/vue"],
  ["@chatom/poll", "@axiomasoft/chatom-poll/vue"],
  ["@chatom/voice", "@axiomasoft/chatom-voice/vue"],
];
for (const file of process.argv.slice(2)) {
  let src = readFileSync(file, "utf8"); const before = src;
  for (const [from, to] of map) src = src.split(from).join(to); // longest-first order above
  if (src !== before) { writeFileSync(file, src); console.log("rewrote", file); }
}
