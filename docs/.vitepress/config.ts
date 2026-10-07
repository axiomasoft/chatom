import { defineConfig, type DefaultTheme } from 'vitepress'

const GITHUB = 'https://github.com/axiomasoft/chatom'

const nav: DefaultTheme.NavItem[] = [
  { text: 'Guide', link: '/guide/introduction', activeMatch: '/guide/' },
  { text: 'Concepts', link: '/concepts/channels-and-messages', activeMatch: '/concepts/' },
  { text: 'Features', link: '/features/reactions-pins-mentions', activeMatch: '/features/' },
  { text: 'Architecture', link: '/architecture/philosophy', activeMatch: '/architecture/' },
  { text: 'Reference', link: '/reference/rest-api', activeMatch: '/reference/' },
]

const sidebar: DefaultTheme.SidebarItem[] = [
  {
    text: 'Guide',
    collapsed: false,
    items: [
      { text: 'Introduction', link: '/guide/introduction' },
      { text: 'Installation', link: '/guide/installation' },
      { text: 'Glossary', link: '/guide/glossary' },
      { text: 'Configuration', link: '/guide/configuration' },
      { text: 'Quick start', link: '/guide/quick-start' },
      { text: 'Diagnosis', link: '/guide/diagnosis' },
      { text: 'Recovery', link: '/guide/recovery' },
      { text: 'Retry and reconnect', link: '/guide/retry-and-reconnect' },
      { text: 'Privacy', link: '/guide/privacy' },
    ],
  },
  {
    text: 'Concepts',
    collapsed: false,
    items: [
      { text: 'Channels & messages', link: '/concepts/channels-and-messages' },
      { text: 'Members, roles & grants', link: '/concepts/members-and-grants' },
      { text: 'Spaces (embeddable modules)', link: '/concepts/spaces' },
    ],
  },
  {
    text: 'Features',
    collapsed: false,
    items: [
      { text: 'Reactions, pins & mentions', link: '/features/reactions-pins-mentions' },
      { text: 'Attachments & search', link: '/features/attachments-and-search' },
      { text: 'Read receipts, typing & presence', link: '/features/presence' },
      { text: 'Voice messages', link: '/features/voice-message' },
      { text: 'Per-viewer projection', link: '/features/per-viewer-projection' },
      { text: 'Polls', link: '/features/poll' },
      { text: 'Forum (Q&A)', link: '/features/forum' },
    ],
  },
  {
    text: 'Realtime',
    collapsed: false,
    items: [
      { text: 'Realtime broadcasting', link: '/realtime/broadcasting' },
      { text: 'Webhooks & the outbox (historical)', link: '/realtime/webhooks' },
    ],
  },
  {
    text: 'Architecture',
    collapsed: false,
    items: [
      { text: 'Design philosophy', link: '/architecture/philosophy' },
      { text: 'Package topology', link: '/architecture/structure' },
      { text: 'Core boundary & temporary seams', link: '/architecture/core-boundary' },
      { text: 'Layer dependency rules', link: '/architecture/layering-rules' },
    ],
  },
  {
    text: 'Reference',
    collapsed: false,
    items: [
      { text: 'Drivers reference', link: '/reference/drivers' },
      { text: 'REST API reference', link: '/reference/rest-api' },
      { text: 'Events & console commands', link: '/reference/events-and-commands' },
      { text: 'Schema commands', link: '/reference/commands' },
      { text: 'Data model reference', link: '/reference/data-model' },
      { text: 'Config schema', link: '/reference/config-schema' },
      { text: 'Public surface', link: '/reference/public-surface' },
      { text: 'API snapshot', link: '/reference/api-snapshot' },
      { text: 'Events wire contract', link: '/reference/events-wire' },
      { text: 'REST wire contract', link: '/reference/rest-wire' },
      { text: 'Wire versioning', link: '/reference/wire-versioning' },
      { text: 'Extension points', link: '/reference/extension-points' },
      { text: 'Scale contract', link: '/reference/scale-contract' },
      { text: 'Measured performance', link: '/reference/performance' },
      { text: 'SemVer policy', link: '/reference/semver-policy' },
      { text: 'Release truth', link: '/reference/release-truth' },
      { text: 'PHP public exports', link: '/reference/php-exports' },
      { text: 'TypeScript public exports', link: '/reference/ts-exports' },
      { text: 'ADR-0001: Package structure canon', link: '/reference/adr/0001-package-structure-canon' },
      { text: 'ADR-0002: Partitioning & upgrade path', link: '/reference/adr/0002-partitioning-and-upgrade-path' },
    ],
  },
  {
    text: 'Upgrade',
    collapsed: false,
    items: [
      { text: 'P09 naming', link: '/upgrade/p09-naming' },
      { text: 'P08 forum connection', link: '/upgrade/p08-forum-connection' },
      { text: 'P08 attachment staging', link: '/upgrade/p08-attachment-staging' },
    ],
  },
  {
    text: 'Advanced',
    collapsed: false,
    items: [
      { text: 'Extending chatom', link: '/advanced/extending' },
      { text: 'Writing a plugin', link: '/advanced/plugins' },
      { text: 'Building a bot', link: '/advanced/agents' },
      { text: 'Schema lifecycle', link: '/advanced/schema' },
      { text: 'Security', link: '/advanced/security' },
    ],
  },
]

export default defineConfig({
  title: 'chatom',
  description: 'Embeddable, transport-agnostic Laravel chat domain core.',
  cleanUrls: true,
  lastUpdated: true,
  lang: 'en-US',

  head: [
    ['link', { rel: 'icon', href: '/favicon.ico' }],
  ],

  themeConfig: {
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
      pattern: `${GITHUB}/edit/main/docs/:path`,
      text: 'Edit this page on GitHub',
    },
    lastUpdated: { text: 'Last updated' },
  },
})
