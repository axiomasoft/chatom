import { defineConfig, type DefaultTheme } from 'vitepress'
import packages from './packages.generated.json'

// Available at build time (Node) without pulling in @types/node.
declare const process: { env: Record<string, string | undefined> }

// GitHub Pages serves a project site under /<repo>/. CI sets VITEPRESS_BASE from the repository
// name; local builds fall back to /chatom/, and VITEPRESS_BASE=/ serves a custom domain.
const base = process.env.VITEPRESS_BASE || '/chatom/'
const GITHUB = 'https://github.com/axiomasoft/chatom'

const nav: DefaultTheme.NavItem[] = [
  { text: 'Getting started', link: '/getting-started/introduction', activeMatch: '/getting-started/' },
  { text: 'Concepts', link: '/concepts/channels-and-messages', activeMatch: '/(concepts|architecture)/' },
  { text: 'How-to', link: '/how-to/configuration', activeMatch: '/how-to/' },
  { text: 'Packages', link: '/packages/forum/', activeMatch: '/packages/' },
  { text: 'Advanced', link: '/advanced/plugins', activeMatch: '/advanced/' },
  { text: 'Operations', link: '/operations/diagnosis', activeMatch: '/operations/' },
  { text: 'Reference', link: '/reference/rest-api', activeMatch: '/reference/' },
]

const sidebar: DefaultTheme.SidebarItem[] = [
  {
    text: 'Getting started',
    collapsed: false,
    items: [
      { text: 'Introduction', link: '/getting-started/introduction' },
      { text: 'Installation', link: '/getting-started/installation' },
      { text: 'Quick start (core)', link: '/getting-started/quick-start' },
      { text: 'Full stack', link: '/getting-started/full-stack' },
      { text: 'With plugins', link: '/getting-started/with-plugins' },
      { text: 'UI and widget', link: '/getting-started/ui' },
    ],
  },
  {
    text: 'Concepts',
    collapsed: false,
    items: [
      { text: 'Glossary', link: '/concepts/glossary' },
      { text: 'Channels & messages', link: '/concepts/channels-and-messages' },
      { text: 'Members, roles & grants', link: '/concepts/members-and-grants' },
      { text: 'Spaces', link: '/concepts/spaces' },
      { text: 'Reactions, pins & mentions', link: '/concepts/reactions-pins-mentions' },
      { text: 'Per-viewer projection', link: '/concepts/per-viewer-projection' },
      { text: 'Documents and nodes', link: '/concepts/documents-and-nodes' },
      { text: 'Operations and idempotency', link: '/concepts/operations-and-idempotency' },
      { text: 'Delivery guarantees', link: '/concepts/delivery-guarantees' },
      { text: 'Realtime vs webhooks', link: '/concepts/realtime-vs-webhooks' },
    ],
  },
  {
    text: 'How-to',
    collapsed: false,
    items: [
      { text: 'Configuration', link: '/how-to/configuration' },
      { text: 'Add a space', link: '/how-to/add-a-space' },
      { text: 'Authorize actors', link: '/how-to/authorize-actors' },
      { text: 'Send and edit messages', link: '/how-to/send-and-edit-messages' },
      { text: 'Paginate history', link: '/how-to/paginate-history' },
      { text: 'Run workers', link: '/how-to/run-workers' },
      { text: 'Retry and reconnect', link: '/how-to/retry-and-reconnect' },
      { text: 'Privacy', link: '/how-to/privacy' },
    ],
  },
  {
    text: 'Packages',
    collapsed: false,
    items: packages as DefaultTheme.SidebarItem[],
  },
  {
    text: 'Advanced',
    collapsed: true,
    items: [
      { text: 'Writing a plugin', link: '/advanced/plugins' },
      { text: 'Testing plugins', link: '/advanced/testing-plugins' },
      { text: 'Building a bot', link: '/advanced/agents' },
      { text: 'Extending chatom', link: '/advanced/extending' },
      { text: 'Operation pipelines', link: '/advanced/pipelines' },
      { text: 'Schema lifecycle', link: '/advanced/schema' },
      { text: 'Security', link: '/advanced/security' },
      { text: 'Multi-space', link: '/advanced/multi-space' },
      { text: 'Octane', link: '/advanced/octane' },
      { text: 'Performance', link: '/advanced/performance' },
    ],
  },
  {
    text: 'Operations',
    collapsed: true,
    items: [
      { text: 'Diagnosis', link: '/operations/diagnosis' },
      { text: 'Monitoring', link: '/operations/monitoring' },
      { text: 'Recovery', link: '/operations/recovery' },
      { text: 'Schema commands', link: '/operations/schema' },
      { text: 'Compile errors', link: '/operations/errors' },
      { text: 'About command', link: '/operations/about' },
    ],
  },
  {
    text: 'Architecture',
    collapsed: true,
    items: [
      { text: 'Design philosophy', link: '/architecture/philosophy' },
      { text: 'Package topology', link: '/architecture/structure' },
      { text: 'Core boundary', link: '/architecture/core-boundary' },
      { text: 'Layer dependency rules', link: '/architecture/layering-rules' },
      { text: 'Lifecycle', link: '/architecture/lifecycle' },
      { text: 'ADR-0001: Package structure canon', link: '/architecture/adr/0001-package-structure-canon' },
      { text: 'ADR-0002: Partitioning & upgrade path', link: '/architecture/adr/0002-partitioning-and-upgrade-path' },
      { text: 'ADR-0003: Reactions feature-first pilot', link: '/architecture/adr/0003-reactions-feature-first-pilot' },
      { text: 'ADR-0004: Architecture gate allowlists', link: '/architecture/adr/0004-architecture-gate-allowlists' },
      { text: 'ADR-0005: Operation facts at package seams', link: '/architecture/adr/0005-operation-facts-at-package-seams' },
    ],
  },
  {
    text: 'Reference',
    collapsed: true,
    items: [
      { text: 'Artisan commands', link: '/reference/artisan-commands' },
      { text: 'Config schema', link: '/reference/config-schema' },
      { text: 'Data model', link: '/reference/data-model' },
      { text: 'Drivers', link: '/reference/drivers' },
      { text: 'REST API', link: '/reference/rest-api' },
      { text: 'REST wire contract', link: '/reference/rest-wire' },
      { text: 'Events & console commands', link: '/reference/events-and-commands' },
      { text: 'Events wire contract', link: '/reference/events-wire' },
      { text: 'Wire versioning', link: '/reference/wire-versioning' },
      { text: 'Extension points', link: '/reference/extension-points' },
      { text: 'Public surface', link: '/reference/public-surface' },
      { text: 'Public API', link: '/reference/public-api' },
      { text: 'API snapshot', link: '/reference/api-snapshot' },
      { text: 'PHP public exports', link: '/reference/php-exports' },
      { text: 'TypeScript public exports', link: '/reference/ts-exports' },
      { text: 'Scale contract', link: '/reference/scale-contract' },
      { text: 'Measured performance', link: '/reference/performance' },
      { text: 'Compatibility', link: '/reference/compatibility' },
      { text: 'SemVer policy', link: '/reference/semver-policy' },
      { text: 'Deprecation policy', link: '/reference/deprecation-policy' },
      { text: 'Release truth', link: '/reference/release-truth' },
    ],
  },
  {
    text: 'Development',
    collapsed: true,
    items: [
      { text: 'Quality gates', link: '/development/quality' },
    ],
  },
]

export default defineConfig({
  base,
  title: 'chatom',
  description: 'Embeddable, transport-agnostic Laravel chat domain core.',
  cleanUrls: true,
  lastUpdated: true,
  lang: 'en-US',

  head: [
    ['link', { rel: 'icon', type: 'image/png', href: `${base}favicon.png` }],
  ],

  themeConfig: {
    logo: '/logo.png',
    nav,
    sidebar,
    socialLinks: [
      { icon: 'github', link: GITHUB },
    ],
    search: {
      provider: 'local',
    },
    outline: { label: 'On this page', level: [2, 3] },
    docFooter: { prev: 'Previous', next: 'Next' },
    editLink: {
      // Serialized to the client: no closure over module constants.
      pattern: ({ filePath }) => {
        const m = filePath.match(/^packages\/([^/]+)\/(.+)$/)
        const path = m ? `packages/${m[1]}/docs/${m[2]}` : `docs/${filePath}`

        return `https://github.com/axiomasoft/chatom/edit/main/${path}`
      },
      text: 'Edit this page on GitHub',
    },
    lastUpdated: { text: 'Last updated' },
  },
})
