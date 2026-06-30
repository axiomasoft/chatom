---
layout: home

hero:
  name: chatom
  text: Встраиваемый чат для Laravel
  tagline: Транспортно-независимое ядро чата — каналы, участники и сообщения — на котором строятся другие продукты. MIT, self-hosted, headless.
  actions:
    - theme: brand
      text: Начать
      link: /ru/guide/introduction
    - theme: alt
      text: Быстрый старт
      link: /ru/guide/quick-start
    - theme: alt
      text: GitHub
      link: https://github.com/axioma-studio/chatom

features:
  - icon: 🧩
    title: Панели — изолированные модули чата
    details: Встраивайте несколько независимых чатов в одно приложение. У каждой панели своя карта таблиц, карта моделей, стратегия id, флаги возможностей, тип канала и собственные переопределения политики, пайплайна и драйверов.
    link: /ru/concepts/panels
    linkText: Подробнее о панелях
  - icon: 🔌
    title: Заменяемые драйверы
    details: Broadcast, Storage, Search, Push и Presence — это интерфейсы. Работайте на встроенных реализациях по умолчанию или подключите свою — без правок ядра.
    link: /ru/reference/drivers
    linkText: Справочник по драйверам
  - icon: ⚡
    title: Вещание в реальном времени
    details: Создание сообщения и каждое изменение — правки, удаления, реакции, состав участников и состояние прочтения — вещаются после коммита и с учётом панели через заменяемый BroadcastDriver.
    link: /ru/realtime/broadcasting
    linkText: Руководство по вещанию
  - icon: 📡
    title: Вебхуки и транзакционный outbox
    details: Доставка at-least-once на основе outbox, подпись HMAC-SHA256, экспоненциальные ретраи, dead-letter очередь и авто-отключение эндпоинтов — через команды chatom:relay и chatom:prune.
    link: /ru/realtime/webhooks
    linkText: Вебхуки и outbox
  - icon: 🪪
    title: Headless-идентичность
    details: Без встроенной таблицы пользователей. Подключите свою модель через Chatable и UserResolver, плюс независимый seam для агентов / ботов (ChatAgent, AgentHandler) для автоматических участников.
    link: /ru/concepts/members-and-grants
    linkText: Участники и права
  - icon: 🌐
    title: REST API из коробки
    details: Полный REST-интерфейс — тонкие контроллеры, FormRequest-ы, Resource-ы и чистое сопоставление доменных исключений со статусами HTTP — готов управлять любым фронтендом.
    link: /ru/reference/rest-api
    linkText: Справочник REST API
---
