# Perplexity capture

Date: 2026-10-07
Tool: perplexity.search

## Query

Без таблиц, до250слов на русском, с первичными ссылками. Для строгого benchmark regression gate сравнение двух Git commits на одном выделенном Docker host: что подтверждают original Kalibera/Jones 'Quantifying Performance Changes with Effect Size Confidence Intervals' или 'Rigorous Benchmarking in Reasonable Time' о нескольких источниках вариативности, парных/межпроцессных повторениях и границах выводов? Наши policy 7 пар, median ratio>=1.05 FAIL независимо от5ms, MAD>0.10 INCONCLUSIVE сохраняются; исследование не доказывает достаточность числа7 или порога5%. SeaweedFS официальная S3 API поддержка HeadObject/DeleteObject: почему для успешного sweep требуется отрицательная проверка каждого original blob key из inventory, а не только pending rows0 и commandexit0? Не предлагай запускать замеры сейчас.

## Tool response (verbatim)

Исследования обосновывают учёт вариативности, но не валидируют ваши численные policy. Успех sweep требует проверки состояния хранилища, а не только завершения команды.

## Benchmark gate

- Kalibera/Jones: Rigorous Benchmarking in Reasonable Time подтверждает несколько уровней вариативности: между сборками, запусками процессов и итерациями внутри запуска. Повторения нужны прежде всего там, где возникает неопределённость; их количество зависит от дисперсии, стоимости и требуемой точности. Один выделенный Docker host этих источников не устраняет.
- Межпроцессные повторения нельзя заменить множеством итераций одного процесса: объединение вложенных измерений как независимых занижает неопределённость. Парность — отдельный дизайн: в , §2.3.2, авторы прямо говорят, что парные сравнения не рассматривают. Поэтому работа не доказывает корректность именно семи пар.
- Их целевая статистика — доверительный интервал отношения средних, не медиана парных отношений плюс MAD. Ваши правила сохраняются: 7 пар; median ratio >= 1.05 → FAIL независимо от абсолютных 5 ms; MAD > 0.10 → INCONCLUSIVE. Это проектная policy, не доказанная достаточность 7 повторений или порога 5%. Вывод ограничен исследованными условиями; неучтённое систематическое смещение статистика не исправляет.

## Sweep SeaweedFS

подтверждает HeadObject и DeleteObject.
pending rows = 0 характеризует БД, command exit = 0 — выполнение команды; логически ни одно не доказывает отсутствие объектов. Нужен HeadObject каждого исходного (bucket, key) из сохранённого inventory: подтверждённое отсутствие, не 403, timeout или 5xx. HEAD проверяет объект без скачивания содержимого.
При versioning отсутствие текущего объекта не доказывает удаления прежних версий; отрицательная проверка также не доказывает физическое освобождение диска.

Sources:
1. [Kalibera/Jones: Rigorous Benchmarking in Reasonable Time](https://kar.kent.ac.uk/33611/)
2. [Quantifying Performance Changes…](https://arxiv.org/html/2007.10899v1)
3. [Официальная S3 API wiki](https://github.com/seaweedfs/seaweedfs/wiki/Amazon-S3-API)
4. [aws.amazon](https://docs.aws.amazon.com/AmazonS3/latest/API/API_HeadObject.html)

