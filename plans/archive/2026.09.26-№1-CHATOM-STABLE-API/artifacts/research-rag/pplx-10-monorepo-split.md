# pplx-10 — perplexity search, 2026-09-26

**Query:** PHP monorepo split to read-only repositories for Packagist 2026: symplify/monorepo-builder vs splitsh-lite vs danharrin/monorepo-split-github-action; versioning all packages together; how Laravel framework and Filament do it

**Answer (verbatim):**

```
"Инструмент","Роль","Когда подходит"
"symplify/monorepo-builder","Composer-инструментарий: синхронизация зависимостей и версий между пакетами, проверки конфигурации, релизные операции. Split в отдельные Git-репозитории выполняет отдельная интеграция/Action. Репозиторий проекта прямо направляет для этого к GitHub Action. github","Пакеты в одном монорепо тесно связаны, хочется автоматизировать Composer-метаданные и общий выпуск."
"splitsh-lite","Низкоуровневый CLI, который создаёт subtree split с сохранением релевантной истории. Сам по себе не задаёт политику релизов, не обновляет Composer-зависимости и не управляет Packagist. github","Нужен контроль над CI/release-скриптом или более специализированная схема публикации."
"danharrin/monorepo-split-github-action","Готовая GitHub Actions-обёртка: сопоставляет каталог пакета с целевым репозиторием и пушит split-коммиты/теги. Marketplace показывает v2.4.5; README описывает публикацию при пушах и тегах. github","Простой GitHub-hosted workflow и обычный сценарий «монорепо — источник истины, split-репозитории — read-only»."
```

Примечание: как именно делает Laravel framework/Filament ответ не раскрыл — [VERIFY] в P14
(github.com/laravel/framework `.github/workflows/split*`, github.com/filamentphp/filament workflows).
