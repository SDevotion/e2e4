# Миграция FileDB → SQLite

Состояние: схема БД user_version = 19, Installer::BOOT_VERSION = 19.
Прогон тестов: php tests/run.php — 377 passed, 0 failed.

Файл БД: storage/database.sqlite (WAL, busy_timeout = 10000, synchronous = NORMAL,
foreign_keys = ON). Живой файл БД в бэкап не копируется — только консистентный
снапшот VACUUM INTO (запись database.sqlite внутри архива).

## Что уже в SQLite

| Версия | Этап | Таблицы | Файлы, которые больше не создаются и не читаются |
|---|---|---|---|
| v1 | 0 | meta, versions, settings, locks | installed.lock, migrated.lock, boot_*.lock, initial-admin.txt, content_version.json, settings/*.json |
| v2 | 1A | queue, rate_limits, cpu_log | queue.jsonl, queue/meta, ratelimit/*, профайлер |
| v3 | 1B | cron_jobs | cron/*.lock, cron/stats.json, queue/worker.lock |
| v4 | 2A | users, roles | users/{id}.json, users/index*, шарды name/email, users/ids, roles.json |
| v5 | 2B | sessions, auth_tokens | файлы сессий PHP, activations/*, resets/* |
| v6 | 3A | categories, sections | categories.json, sections.json |
| v7 | 3B | reads, read_baseline, views | reads/user_*.json, views/topic_*.json |
| v8 | 3C-1 | topics | topics/{id}.json, topics/section_{id}.jsonl, topics/meta.json |
| v9 | 3C-2 | posts (+ topics.post_seq) | posts/topic_{id}.jsonl, posts/bodies_{id}[_{chunk}].jsonl, posts/meta_{id}.json |
| v10 | 3C-3 | post_revisions, render_cache | revisions/post_{t}_{p}.jsonl, cache/render_{id}.v2.ser |
| v11 | 3D | polls, poll_votes, poll_snapshots | polls/topic_{id}.json, polls/votes_{id}.json, revisions/poll_{id}/*.json |
| v12 | 3E | scheduled | scheduled/{id}.json, scheduled/index.jsonl, scheduled/meta.json, scheduled/tick.lock |
| v13 | 4A | attachments | attachments/{id}.json, attachments/meta.json, attachments/*.jsonl |
| v14 | 4B-1 | trash_posts | trash/post_{t}_{p}/body.md, meta.json, trash/post_index.jsonl, trash/.index_migrated |
| v15 | 4B-2 | trash_topics | trash/topic_{id}_{hex}/bodies.jsonl (и legacy-чанки в корзине) |
| v16 | 5A | reports | reports.jsonl, reports/meta.json |
| v17 | 5C | stats_sections, stats_recent, authors | stats.json, stats/authors.json |
| v18 | 5B-2 | moderation_log | moderation.jsonl, moderation/meta.json |
| v19 | 5D | cache | cache/b/*, cache/lb/*, cache/ls/*, cache/http/*, cache/agg/* |

Ключевые решения по данным:

- id сообщений остаются per-topic и выдаются счётчиком topics.post_seq под
  BEGIN IMMEDIATE — id удалённого сообщения не переиспользуется.
- Вложения: метаданные в таблице attachments, бинарники остались файлами
  attachments/files/{id}.{ext} (+ {id}_thumb). Решение про BLOB отменено.
- Корзина обратима и полностью в БД: trash_posts (тело + снапшот метаданных)
  и trash_topics (тела удалённой темы). Бинарники вложений и манифест
  attachments.json остаются файлами в trash/post_{t}_{p}/ — их убирает
  Files::gcTrash. Если каталог уже вычищен, восстановление сообщения с
  вложениями возвращает null (данные не воскресают наполовину).
- Retention корзины гарантирован TTL 7 дней и не зависит от очереди:
  Post::trashed() убирает просроченные trash_posts, Topic::gcTrash() —
  просроченные trash_topics (редкий проход из Topic::delete плюс прямой вызов).
  Это страховка на случай задачи topic.purge, ушедшей в dead.
- Ревизии правок: post_revisions, до 20 версий на сообщение; публичный токен
  версии (file) сохранён в прежнем формате — ссылки истории и откат не менялись.
- Опросы: счётчики counts/voters денормализованы в строке polls; снапшоты
  голосов — poll_snapshots (до 20 на тему).
- Отложенные публикации: запись и индекс — одна строка scheduled; TTL-маркер
  планировщика и защита от двойной публикации — advisory-локи scheduled_tick
  и scheduled_item_{id}.
- Жалобы: одна строка reports на жалобу вместо append-only журнала. Решение —
  UPDATE ... WHERE status = 'open' (повторное решение невозможно даже при
  параллельных запросах), снятие жалоб вместе с контентом — DELETE одной
  транзакцией; forgetFor*() возвращают те же id для лога модерации.
  AUTOINCREMENT продолжает legacy-счётчик reports/meta.json: id снятых жалоб
  не переиспользуется, ссылки из лога модерации остаются валидными.
- Агрегаты: stats_sections (счётчики раздела + строка «последней» темы) и
  stats_recent (лента последних тем, потолок 10). Инкременты — UPSERT в одной
  транзакции с лентой; totals считаются SUM по разделам. При равных отметках
  времени лента сохраняет порядок касания (столбец touched) — ровно как прежний
  стабильный usort в stats.json. Агрегат восстановимый: rebuildAll() пересчитывает
  его по topics/users, поэтому импорт legacy-файлов = пересчёт, а не перенос чисел.
- Топ авторов: таблица authors (абсолютный счётчик тем из User::adjustCounters),
  список — JOIN с users, поэтому удалённый аккаунт не показывается. Ключ кэша
  строится на versions('authors'), а не на mtime файла.
- Лог модерации: строка moderation_log на действие (снапшоты актора и объекта
  остаются в строке, контекст — JSON). Запись — один INSERT вместо счётчика +
  append; уборка — DELETE по сроку (90 дней) и потолку (10000 записей) вместо
  tombstone-строк и компакции; страница — запрос с LIMIT/OFFSET. Чтение только
  через контракт rows()/actions()/find()/last(): rows() — порядок записи,
  find()/last() — первое/последнее совпадение по действию. AUTOINCREMENT
  продолжает legacy-счётчик moderation/meta.json — id записей не переиспользуется.
- Кэш: одна строка cache на ключ (key, grp, value, expires_at), значение —
  serialize() в BLOB. Запись — UPSERT одной строки (O(размер значения), без
  flock и без перезаписи чужих данных), дедупликация идентичного живого значения
  сохранена. TTL 600 с; gc() снимает протухшее и держит потолок 20000 строк;
  forgetGroup() удаляет группу одним DELETE по индексу grp. Драйверы: apcu →
  sqlite (файловый и OPcache-драйверы удалены вместе с файловым хранилищем).
  Кэш восстановимый: вне бэкапа, ContentVersion не бампит, импорта не требует —
  поэтому BOOT_VERSION на этапе 5D не поднимался.
- Бинарники (этап 5E-1): файловые примитивы вынесены в App\Core\Files —
  атомарная запись tmp+rename с проверкой I/O, валидация путей, O(1)-rename,
  рекурсивное удаление каталога. Attachment/Post/Topic больше не вызывают
  FileDB для файловых операций.
- Уборка файловой части (этап 5E-2): gcTmp, walkIncremental и gcTrash живут
  в Files; Cron (обслуживание) и StorageGC (осиротевшие сайдкары) вызывают
  Files. Курсоры обходов прежние (cron/gc_tmp_state, cron/gc_side_state),
  бюджеты времени и TTL (сутки для .tmp, 7 суток для корзины) не менялись.
- Legacy-слой (этап 5E-3b): чтение старых журналов и JSON вынесено в
  App\Core\Legacy — им пользуется только импортёр (Installer::importLegacy*),
  задача очереди log.compact (Cron и bin/worker.php) и тесты, которые сеют
  legacy-фикстуры. Семантика чтения прежняя (fail-closed, .corrupt, оборванный
  хвост игнорируется, tombstone/last-wins), но без per-request снапшотов и
  кэша: импорт разовый, читаем с диска свежо. Запись идёт через Files
  (logAppend/mutate/compactLog/recordPut/recordCreate). Защита хранилища
  (.htaccess) в установщике — тоже Files.
- FileDB удалён (этап 5E-3c): реестр замков переехал в Files (withLock /
  isPooledLock / acquireLock / releaseLock), правило «пул или сайдкар» и пути
  замков сохранены. Контрактный тест filedb.php удалён — его свойства покрыты
  files.php (I/O, замки, уборка) и legacy.php (журналы/JSON). Все фикстуры и
  тесты конкурентности переведены на Files/Legacy/Db.
- Рендер-кэш восстановимый: вне бэкапа, ContentVersion не бампит, сироты и
  строки старше 7 суток убирает RenderCache::gc().
- Инвалидация кэшей — ревизии БД вместо mtime:size:inode: versions('topics:live'),
  ('topic:{id}'), ('section:{id}'), ('poll:{id}'), ('attachments:topic:{id}'),
  ('authors'). Голоса и вложения бампают только посущностную ревизию.
- Инкрементальные GC хранят курсоры в таблице meta (gc_attachments_cursor).

## Что остаётся файлами

| Домен | Файлы | Примечание |
|---|---|---|
| Бинарники вложений | attachments/files/* | не переезжают (решение зафиксировано); I/O — Files |
| Бинарники корзины | trash/post_*/attachments/*, attachments.json | не переезжают; I/O — Files |
| Служебное | .htaccess, сайдкары *..lock, пул locks/* | замки вокруг файловых операций; I/O — Files |

Сайдкары topics/{id}.json.lock (мьютекс темы) и scheduled/{id}.json.lock —
блокировки, не данные: они держатся вокруг файловых частей операций и
остаются (теперь берутся через Files::withLock). Сайдкары legacy-журналов
reports.jsonl.lock и moderation.jsonl.lock больше не создаются — эти журналы
в БД. Пустые каталоги reports/, stats/ и moderation/ после импорта остаются
с .bak-копиями — удалять их вручную не нужно. Legacy-каталог cache/ вычищается
разово под маркером legacy_cache_cleaned (StorageGC).

## Путь обновления и откат

Импорт выполняется один раз, под маркерами в таблице meta:

| Маркер | Что делает |
|---|---|
| storage_migrated | общий проход migrateStorage() |
| structure_imported | категории/разделы из legacy-коллекций |
| users_imported | пользователи из users/* |
| topics_imported | темы из topics/*.json + индексы разделов + legacy-просмотры |
| posts_imported | метаданные и тела сообщений, счётчик id с legacy next_id |
| revisions_imported | история правок с применением retention |
| polls_imported | опросы, голоса и снапшоты (allow_change → allow_revoke) |
| scheduled_imported | отложенные публикации: записи, индекс, статусы, id |
| attachments_imported | метаданные вложений с сохранением id |
| trash_imported | файловая корзина: trash_posts (deleted_at и att_count сохраняются) и trash_topics (ключ корзины прежний) |
| reports_imported | жалобы из reports.jsonl (last-wins/tombstone применены), счётчик id с legacy next_id |
| stats_imported | агрегаты: stats.json и stats/authors.json в .bak, пересчёт по topics/users |
| moderation_imported | лог из moderation.jsonl (last-wins/tombstone применены), счётчик id с legacy next_id |
| user_counters_ready, last_post_id_ready | одноразовые пересчёты |

Кэш не импортируется: он восстановимый, после обновления просто прогревается
заново (первый запрос к странице считает её сам).

Импортированные legacy-файлы не удаляются, а переименовываются в
<имя>.<Ymd_His>.bak (каталоги снапшотов опросов — тоже). Каталоги корзины с
бинарниками остаются на месте: восстановление берёт тело из БД, файлы из
каталога. Откат возможен: вернуть прежнюю версию кода и снять суффикс .bak;
строки в БД останутся, но старый код их не читает. Исключения — агрегаты и кэш:
они восстановимые, старый код после отката просто пересоберёт их заново.

Повторный вызов импортёров безопасен (INSERT OR IGNORE + маркер). Тесты пути
обновления — tests/cases/import.php, tests/cases/postbodies.php (корзина),
tests/cases/attachments.php (вложения), tests/cases/reports.php (жалобы),
tests/cases/stats.php (агрегаты), tests/cases/moderationloggc.php (лог);
контракт SQLite-слоя — tests/cases/db.php, кэш — tests/cases/cacheshard.php,
файловый слой и уборка — tests/cases/files.php, legacy-чтение — tests/cases/legacy.php.

## Эксплуатация

Псевдо-cron удалён: веб-запросы фоновой работы не делают. Нужен настоящий cron:

    * * * * *    php /path/to/bin/worker.php >> /dev/null 2>&1
    */15 * * * * php /path/to/bin/cron.php   >> /dev/null 2>&1

Без cron не выполняются очередь удалений, публикация отложенных тем и бэкапы.
Ручной запуск групп — админка → «Диспетчер задач».

Бенчи (изолированное хранилище, живое storage не трогается):

    php bin/seed-bench.php --storage=/tmp/e2e4-bench --users=2000 --topics=5000 --posts=50000
    php bin/bench.php --storage=/tmp/e2e4-bench --iterations=30

seed-bench сеет прямо в таблицы (bulk-вставка пачками в транзакции, один bcrypt
на всех), проставляет счётчики авторов и пересчитывает агрегаты; bench меряет
p95 горячих путей и падает с exit 1 при регрессии относительно порогов
(--max-section / --max-topic / --max-unread / --max-live / --max-rows / --max-markall).

## Известные ограничения

- Бенчи (этап 6a) больше не сеют файлы: seed-bench пишет прямо в таблицы
  users/topics/posts/reads/reports, bench меряет пути SQLite-версии. Сценарий
  log_read_big заменён на post_rows_big (чтение метаданных темы запросом);
  прежний ключ --max-logread принимается как алиас --max-rows.
- Backup::categoryOf() относит reports*/moderation* к своим категориям, а
  stats.json — к service: эти ветки ловят только legacy-.bak (данные — в
  снапшоте БД). Снапшот БД включается при любой включённой категории
  (DB_CATEGORIES охватывает все девять). Legacy-каталог scheduled/ отнесён
  к content.
- Приветственный пост новых установок описывает форум как SQLite-форум; пост,
  созданный прежними версиями, установщик не переписывает (чужой контент).

## Осталось по плану

Ничего: миграция FileDB → SQLite завершена (этапы 0…6b). Весь форум на SQLite;
файлами остались только бинарники вложений/корзины и замки (I/O — Files).