# pplx-13 — perplexity search_deep, 2026-09-26

**Query:** Best practice 2025-2026 for a PHP/Laravel monorepo where each Composer package also ships its own JavaScript/TypeScript UI components (Vue/React) colocated inside the package directory (e.g. packages/voice/js with its own package.json) instead of a shared clients/ folder. How do Filament plugins, Spatie media-library-pro, Laravel Echo, Inertia, Livewire, Statamic addons, Laravel Nova tools structure colocated frontend code? Options: npm workspaces/pnpm workspaces pointing into Composer packages; publishing each package's JS as separate npm package vs shipping prebuilt dist inside the Composer package (vendor/…/dist) and importing from vendor; peer dependencies on a shared core client; build tooling (tsup/Vite library mode), type declarations, versioning in lockstep between Composer and npm, splitting to read-only repos, testing (Vitest) per package. Pros/cons and a recommended layout.

**Answer (verbatim):**

Recommendation: keep each package’s UI source beside its Laravel package, and use a root pnpm workspace to develop and test those frontends together. For distribution, choose per package: ship compiled assets inside the Composer package for Laravel-hosted integrations, and publish an npm package when consumers need an ordinary framework component library outside Laravel or Composer.

## What the examples show

These projects demonstrate two distinct distribution patterns—not one universal convention:
So colocating UI code in packages/voice/js is not an architectural smell. The key distinction is whether that code is a Laravel-hosted plugin asset or a general-purpose JS library intended to be imported by arbitrary frontend applications.

## Layout and workspace

A practical layout could look like this:
```
repo/ ├── composer.json ├── pnpm-workspace.yaml ├── package.json # scripts and shared tooling only ├── packages/ │ ├── voice/ │ │ ├── composer.json │ │ ├── src/ │ │ ├── resources/ │ │ │ ├── js/ # Vue/React source │ │ │ └── dist/ # generated Composer-served assets, if used │ │ ├── tests/ │ │ ├── package.json # only if independently consumable as npm │ │ └── vite.config.ts │ └── enrollment/ │ └── ... └── apps/ └── demo/
```
Declare the colocated frontend packages in the root pnpm-workspace.yaml, for example with packages/* or a narrower glob. pnpm workspaces support packages in filesystem subdirectories, and the workspace: protocol makes local package resolution explicit instead of silently falling back to a registry version.
Keep one root pnpm-lock.yaml for the workspace. Package-level package.json files can still define each UI package’s dependencies, scripts, and publish metadata; shared versions and lint/build tooling can be managed centrally. Don’t create a separate node_modules tree or lockfile for every Laravel package unless the packages truly need isolated install environments.
A workspace is for local development, not production resolution. When Laravel runs in production, Composer installs the PHP package—not the pnpm workspace. Therefore, the published Composer package must contain the assets or source that its Laravel integration expects, or the consumer must install a corresponding npm package.

## Distribution choices

Don’t treat vendor/ as a generic browser import path. It is a filesystem location made available by Composer, not a JavaScript package-resolution contract. If the app’s Vite build imports from there, declare that setup as part of the integration and test it in a real consumer app. If you need a browser-ready plugin bundle, publish it through the host framework’s asset mechanism instead; Filament’s asset command copies files as-is and does not resolve npm imports, so those files need bundling first.

## Build, types, and testing

For Vue/React libraries, build explicit public entry points and externalize framework runtimes rather than bundling a private copy of Vue or React. Declare those runtimes as peerDependencies when the consuming app should supply them; keep build tools and test runners in devDependencies. Add generated declaration files to the package’s public exports and verify that a clean consumer can import the package’s documented entry points.
For Laravel plugin assets, use Vite or another bundler to produce the output expected by the host integration. If the output is a standalone browser asset, bundle the imports it needs; if it is source consumed by the app’s own Vite build, document the necessary plugins and dependency expectations. Filament specifically distinguishes files it copies as-is from pre-bundled Vite output.
tsup is one possible TypeScript library bundler: its docs describe bundling imported modules by default while excluding dependencies and peerDependencies. That can be convenient, but the important practice is to check the generated formats, declarations, exports, and externals against your actual consumers—not to standardize on a specific bundler by habit.
Test at three levels:
- Run frontend unit tests, such as Vitest, within each package or through root workspace scripts; test both package-local code and shared contracts.
- Run PHP package tests independently, then add integration coverage for the Laravel host’s asset registration or Vite build.
- Add a consumer fixture or demo app that installs the Composer package and builds the frontend from a clean state. This catches missing dist files, incorrect paths, undeclared peer dependencies, and workspace-only assumptions.
If packages have different consumers or release cadences, independently version the Composer and npm artifacts. If a JS UI and PHP backend must always change together, lockstep releases can be simpler, but document which Composer versions are compatible with which npm versions. Avoid implying that one shared Git tag automatically guarantees compatible package-manager artifacts.
Splitting packages into read-only repositories is a publication/distribution decision, not a prerequisite for colocated development. Keep the monorepo as the source of truth; split only if independent repositories materially improve access control, ownership, or release operations.

## Suggested default

For your described Laravel product ecosystem, I’d use colocated source + pnpm workspace as the development default, and separate packages only at the distribution boundary:
- Put each feature’s Vue/React source and its package.json inside its Composer package directory; include it in the root pnpm workspace.
- For Filament/Nova/Statamic/Livewire-style integrations, publish the needed built asset or source with the Composer package and register/publish it through that host’s conventions.
- For a UI library meant for independent React/Vue consumers, publish an npm package—possibly from the same colocated directory—and define its public API, peer dependencies, and PHP/npm compatibility explicitly.
- Keep shared frontend runtime or utilities in a separate workspace package only when multiple UIs genuinely reuse them. Prefer contracts and small shared primitives over a large “core client” peer dependency that couples every plugin’s release.
- Do not force all Composer and npm versions into lockstep unless backend and UI compatibility truly requires it.
This preserves the package boundary in the source tree without conflating Composer installation with JavaScript installation. It also matches the Laravel ecosystem’s demonstrated split: framework plugins commonly ship/register assets through Composer, while reusable client libraries such as Inertia’s adapters are installed through npm.

Sources:
1. filamentphp.com/docs/5.x/advanced/assets
2. statamic.dev/addons/building-an-addon
3. nova.laravel.com/docs/v5/customization/tools
4. inertiajs.com/docs/v2/installation/client-side-setup
5. laravel.com/framework/docs/12.x/broadcasting
6. spatie.be/docs/laravel-medialibrary-pro/v6/advanced/usage-in-a-frontend-repository
7. spatie.be/docs/laravel-medialibrary-pro/v6/vue/installation
8. tsup.egoist.dev

Примечание автора плана: ответ рекомендует **не** форсировать lockstep; план всё же рекомендует
lockstep (Q-JS/Q-RELEASE), т.к. UI-узлы и PHP-плагины меняются вместе (wire payload узла) —
это осознанное расхождение, владелец решает в P00.4.
