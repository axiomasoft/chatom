# pplx-16 — perplexity search, 2026-09-26

**Query:** How do chat platforms model bots as conversation participants stored separately from human users (Slack bot users, Matrix application services, Stream Chat, Rocket.Chat, Sendbird): actor identity type+id, loop prevention between bots, bot triggers (mention, direct message), async reply, streaming LLM responses via message edits — design patterns 2026

**Answer (verbatim; инструмент вернул только таблицу):**

"Платформа","Что представляет собой бот","Практический вывод"
"Slack","В сообщениях современных приложений бот определяется полями bot_id и bot_profile; у бота, соответствующего bot user account, также может быть user_id. В некоторых старых типах событий у сообщения бота вообще нет связанного user. slack+1","Не полагайтесь только на user_id: сохраняйте тип актора и платформенный bot ID."
"Matrix","Application Service — это интеграционный сервис, а не само сообщение-участник. Он получает события по зарегистрированным пространствам имён и может отправлять события в комнаты, где участвует. Для действий от лица виртуального пользователя используется Matrix user ID. Повторная доставка транзакции с тем же txnId должна быть безопасна для повторной обработки. spec.matrix","Различайте сервис-получатель событий и виртуального пользователя-отправителя."
"Stream Chat","Документация AI-интеграции описывает AI bot как пользователя — участника канала, от имени которого отправляется сообщение. getstream","Бот может быть обычной платформенной user-идентичностью, но вашей системе полезно хранить отдельную запись конфигурации бота."
"Rocket.Chat","Бот — аккаунт пользователя с ролью bot; документация описывает бот-аккаунты как участников workspace, с отдельными разрешениями. developer.rocket+1","Роль/тип аккаунта — атрибут идентичности, но не замена проверке происхождения конкретного сообщения."
"Sendbird","У Chat API есть отдельная сущность бота с bot_userid, callback URL и отдельными API для создания, участия в каналах и отправки сообщений. В privacy mode события передаются боту только для сообщений с / или упоминанием его ID. sendbird+1","Это близко к модели «бот зарегистрирован отдельно, но виден как участник диалога»."

**Sources:** slack (api.slack.com), spec.matrix.org, getstream.io, developer.rocket.chat, sendbird.com (ссылки инструментом не раскрыты).
