import { defineConfig, type DefaultTheme } from 'vitepress'

const GITHUB = 'https://github.com/axioma-studio/chatom'

// ---------------------------------------------------------------------------
// English (root locale) — nav + sidebar
// ---------------------------------------------------------------------------

const enNav: DefaultTheme.NavItem[] = [
  { text: 'Guide', link: '/guide/introduction', activeMatch: '/guide/' },
  { text: 'Concepts', link: '/concepts/channels-and-messages', activeMatch: '/concepts/' },
  { text: 'Features', link: '/features/reactions-pins-mentions', activeMatch: '/features/' },
  { text: 'Architecture', link: '/architecture/philosophy', activeMatch: '/architecture/' },
  { text: 'Reference', link: '/reference/rest-api', activeMatch: '/reference/' },
]

const enSidebar: DefaultTheme.SidebarItem[] = [
  {
    text: 'Guide',
    collapsed: false,
    items: [
      { text: 'Introduction', link: '/guide/introduction' },
      { text: 'Installation', link: '/guide/installation' },
      { text: 'Configuration', link: '/guide/configuration' },
      { text: 'Quick start', link: '/guide/quick-start' },
    ],
  },
  {
    text: 'Concepts',
    collapsed: false,
    items: [
      { text: 'Channels & messages', link: '/concepts/channels-and-messages' },
      { text: 'Members, roles & grants', link: '/concepts/members-and-grants' },
      { text: 'Panels (embeddable modules)', link: '/concepts/panels' },
    ],
  },
  {
    text: 'Features',
    collapsed: false,
    items: [
      { text: 'Reactions, pins & mentions', link: '/features/reactions-pins-mentions' },
      { text: 'Attachments & search', link: '/features/attachments-and-search' },
      { text: 'Read receipts, typing & presence', link: '/features/presence' },
      { text: 'Voice messages', link: '/features/voice' },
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
      { text: 'Webhooks & the outbox', link: '/realtime/webhooks' },
    ],
  },
  {
    text: 'Architecture',
    collapsed: false,
    items: [
      { text: 'Design philosophy', link: '/architecture/philosophy' },
      { text: 'Package structure', link: '/architecture/structure' },
      { text: 'Core boundary', link: '/architecture/core-boundary' },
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
      { text: 'Data model reference', link: '/reference/data-model' },
      { text: 'Config schema', link: '/reference/config-schema' },
      { text: 'Public surface', link: '/reference/public-surface' },
      { text: 'API snapshot', link: '/reference/api-snapshot' },
      { text: 'Events wire contract', link: '/reference/events-wire' },
      { text: 'REST wire contract', link: '/reference/rest-wire' },
      { text: 'Extension points', link: '/reference/extension-points' },
      { text: 'Scale contract', link: '/reference/scale-contract' },
      { text: 'SemVer policy', link: '/reference/semver-policy' },
      { text: 'ADR-0001: Package structure canon', link: '/reference/adr/0001-package-structure-canon' },
      { text: 'ADR-0002: Partitioning & upgrade path', link: '/reference/adr/0002-partitioning-and-upgrade-path' },
    ],
  },
  {
    text: 'Advanced',
    collapsed: false,
    items: [
      { text: 'Extending chatom', link: '/advanced/extending' },
    ],
  },
]

// ---------------------------------------------------------------------------
// Russian (/ru/) — nav + sidebar
// ---------------------------------------------------------------------------

const ruNav: DefaultTheme.NavItem[] = [
  { text: 'Руководство', link: '/ru/guide/introduction', activeMatch: '/ru/guide/' },
  { text: 'Концепции', link: '/ru/concepts/channels-and-messages', activeMatch: '/ru/concepts/' },
  { text: 'Возможности', link: '/ru/features/reactions-pins-mentions', activeMatch: '/ru/features/' },
  { text: 'Справочник', link: '/ru/reference/rest-api', activeMatch: '/ru/reference/' },
]

const ruSidebar: DefaultTheme.SidebarItem[] = [
  {
    text: 'Руководство',
    collapsed: false,
    items: [
      { text: 'Введение', link: '/ru/guide/introduction' },
      { text: 'Установка', link: '/ru/guide/installation' },
      { text: 'Конфигурация', link: '/ru/guide/configuration' },
      { text: 'Быстрый старт', link: '/ru/guide/quick-start' },
    ],
  },
  {
    text: 'Концепции',
    collapsed: false,
    items: [
      { text: 'Каналы и сообщения', link: '/ru/concepts/channels-and-messages' },
      { text: 'Участники, роли и права', link: '/ru/concepts/members-and-grants' },
      { text: 'Панели (встраиваемые модули)', link: '/ru/concepts/panels' },
    ],
  },
  {
    text: 'Возможности',
    collapsed: false,
    items: [
      { text: 'Реакции, закрепления и упоминания', link: '/ru/features/reactions-pins-mentions' },
      { text: 'Вложения и поиск', link: '/ru/features/attachments-and-search' },
      { text: 'Прочтения, набор текста и присутствие', link: '/ru/features/presence' },
      { text: 'Голосовые сообщения', link: '/ru/features/voice' },
      { text: 'Пер-зрительская проекция', link: '/ru/features/per-viewer-projection' },
      { text: 'Опросы', link: '/ru/features/poll' },
      { text: 'Форум (Q&A)', link: '/ru/features/forum' },
    ],
  },
  {
    text: 'Реальное время',
    collapsed: false,
    items: [
      { text: 'Вещание в реальном времени', link: '/ru/realtime/broadcasting' },
      { text: 'Вебхуки и outbox', link: '/ru/realtime/webhooks' },
    ],
  },
  {
    text: 'Справочник',
    collapsed: false,
    items: [
      { text: 'Справочник по драйверам', link: '/ru/reference/drivers' },
      { text: 'Справочник REST API', link: '/ru/reference/rest-api' },
      { text: 'События и консольные команды', link: '/ru/reference/events-and-commands' },
    ],
  },
  {
    text: 'Продвинутое',
    collapsed: false,
    items: [
      { text: 'Расширение chatom', link: '/ru/advanced/extending' },
    ],
  },
]

// ---------------------------------------------------------------------------
// Site config with i18n (root = English, /ru/ = Russian)
// ---------------------------------------------------------------------------

export default defineConfig({
  title: 'chatom',
  description: 'Embeddable, transport-agnostic Laravel chat domain core.',
  cleanUrls: true,
  lastUpdated: true,

  head: [
    ['link', { rel: 'icon', href: '/favicon.ico' }],
  ],

  themeConfig: {
    socialLinks: [
      { icon: 'github', link: GITHUB },
    ],
    search: {
      provider: 'local',
      options: {
        locales: {
          ru: {
            translations: {
              button: {
                buttonText: 'Поиск',
                buttonAriaLabel: 'Поиск по документации',
              },
              modal: {
                displayDetails: 'Показать подробности',
                resetButtonTitle: 'Сбросить поиск',
                backButtonTitle: 'Закрыть поиск',
                noResultsText: 'Нет результатов по запросу',
                footer: {
                  selectText: 'выбрать',
                  navigateText: 'перейти',
                  closeText: 'закрыть',
                },
              },
            },
          },
        },
      },
    },
  },

  locales: {
    root: {
      label: 'English',
      lang: 'en-US',
      title: 'chatom',
      description: 'Embeddable, transport-agnostic Laravel chat domain core.',
      themeConfig: {
        nav: enNav,
        sidebar: { '/': enSidebar },
        outline: { label: 'On this page', level: [2, 3] },
        docFooter: { prev: 'Previous', next: 'Next' },
        editLink: {
          pattern: `${GITHUB}/edit/main/docs/:path`,
          text: 'Edit this page on GitHub',
        },
        lastUpdated: { text: 'Last updated' },
      },
    },

    ru: {
      label: 'Русский',
      lang: 'ru-RU',
      link: '/ru/',
      title: 'chatom',
      description: 'Встраиваемое транспортно-независимое ядро чата для Laravel.',
      themeConfig: {
        nav: ruNav,
        sidebar: { '/ru/': ruSidebar },
        outline: { label: 'На этой странице', level: [2, 3] },
        docFooter: { prev: 'Назад', next: 'Далее' },
        editLink: {
          pattern: `${GITHUB}/edit/main/docs/:path`,
          text: 'Редактировать эту страницу на GitHub',
        },
        lastUpdated: { text: 'Обновлено' },
        langMenuLabel: 'Сменить язык',
        returnToTopLabel: 'Наверх',
        sidebarMenuLabel: 'Меню',
        darkModeSwitchLabel: 'Оформление',
        lightModeSwitchTitle: 'Переключить на светлую тему',
        darkModeSwitchTitle: 'Переключить на тёмную тему',
      },
    },
  },
})
