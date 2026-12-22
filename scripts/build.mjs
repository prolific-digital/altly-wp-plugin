// Builds build/index.js and build/index.css. WordPress supplies the libraries.
import { build } from "esbuild";
import { createHash } from "node:crypto";
import { mkdirSync, readFileSync, rmSync, writeFileSync } from "node:fs";

rmSync("build", { recursive: true, force: true });
mkdirSync("build");
await build({
  entryPoints: ["src/index.js", "src/index.css"],
  outdir: "build",
  bundle: true,
  minify: true,
  format: "iife",
  target: "es2020",
  loader: { ".js": "jsx" },
  jsxFactory: "wp.element.createElement",
  jsxFragment: "wp.element.Fragment",
  legalComments: "none",
  // Keep the translation functions recognisable for "wp i18n make-pot".
  minifyIdentifiers: false,
});
const hash = createHash("sha256").update(readFileSync("build/index.js")).update(readFileSync("build/index.css")).digest("hex").slice(0, 12);
writeFileSync(
  "build/index.asset.php",
  `<?php\ndefined( 'ABSPATH' ) || exit;\nreturn array( 'dependencies' => array( 'wp-element', 'wp-i18n', 'wp-api-fetch' ), 'version' => '${hash}' );\n`
);
