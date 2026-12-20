<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Db;
use App\Core\Paginator;
use App\Core\RenderCache;
use App\Core\ViewCounter;

/**
 * Карточка темы — единый источник данных для всех списков (главная, раздел,
 * непрочитанные). Разметка одна: partials/feed/item.php.
 *
 * ЕДИНОЕ ПРАВИЛО ССЫЛКИ: любая карточка ведёт на корень темы ('/topic/id' без
 * ?page). Переход решает логика непрочитанного TopicController: вошедший —
 * первое непрочитанное сообщение (если всё прочитано — последнее), гость —
 * 1-я страница. Так пользователь видит весь новый контент, а не только
 * последнее сообщение, даже когда новых сообщений больше страницы.
 *
 * v5 (perf): контент карточки последнего сообщения строится по денормализованным
 * полям записи темы (last_post_author_id/created_at) — БЕЗ чтения журнала
 * posts/topic_{id}. Превью — ограниченный по длине HTML (Post::excerpt),
 * а не полный HTML сообщения. Темы без денормализации обслуживаются запасным
 * путём (чтение журнала) — без миграции.
 *
 * v5.1: карточка несёт данные опроса (Poll::panel) — лента рисует секцию опроса
 * тем же партиалом poll/panel, что и страница темы.
 *
 * v6 (perf): страница главной берётся SQL-запросом ORDER BY … LIMIT/OFFSET.
 * Записи тем страницы добираются одним запросом (Topic::findMany), карточки
 * строятся на общем контексте: имена авторов, разделы, просмотры, тела+рендер
 * последних сообщений, вложения и определения опросов — по одному запросу на
 * страницу. Персональные данные (мой голос в опросе, права на вложения) не
 * батчатся.
 *
 * v6.2 (perf, F5/F6): внутренний slice-кэш убран — он ключевался глобальной
 * liveVersion и сбрасывался любым постом в любой теме, то есть на живом форуме
 * почти всегда был холодным, но стоил write-транзакции на каждом промахе.
 * Гостей уже закрывает HttpCache с мгновенной инвалидацией; срез-запрос дешёвый
 * (покрывающий индекс + LIMIT). Время горячести (now/cutoff) передаётся binds —
 * текст SQL стабилен по секундам и не вымывает LRU кэш prepared statements.
 * Тумблер enabled (0/1) остаётся interpolated: это два варианта текста, а
 * сравнение bound-строки с целым в SQLite не сработало бы (разные affinity).
 *
 * Новостные темы (is_news): карточка ВСЕГДА строится по стартовому сообщению
 * (автор, дата, превью, вложения) — новые ответы не обновляют её контент.
 * Ссылка — та же единая landing-ссылка, что и у всех карточек. Счётчики
 * ответов/просмотров, бейдж «Непрочитанное», горячесть и сортировка по
 * last_post_at остаются живыми. Стартовые сообщения новостных тем страницы
 * берутся одним запросом (firstPosts) и прогревают тот же батч
 * primeExcerpts/primeForPosts — без N+1.
 */
final class Feed
{
    /** Страница ленты главной: закреплённые → горячие → остальные по свежести. */
    public static function page(int $page): array
    {
        $now   = time();
        $rules = HotTopics::rules();
        $page  = max(1, $page);

        $slice = self::slice($page, $now, $rules);

        return [
            'items' => self::forTopics(Topic::findMany((array)$slice['ids'])),
            'total' => (int)$slice['total'],
            'page'  => (int)$slice['page'],
            'pages' => (int)$slice['pages'],
        ];
    }

    /**
     * Срез страницы в SQL: порядок совпадает с прежним array_multisort
     * (ранг ↓, свежесть ↓, id ↓), темы без сообщений не участвуют.
     * @return array{ids: array<int,int>, total: int, page: int, pages: int}
     */
    private static function slice(int $page, int $now, array $rules): array
    {
        $enabled = $rules['enabled'] ? 1 : 0;
        $cutoff  = $now - (int)$rules['window'];

        $total = (int)(Db::scalar('SELECT COUNT(*) FROM topics WHERE last_post_id > 0') ?? 0);
        $pages = max(1, (int)ceil($total / Paginator::PER_PAGE));
        $page  = min(max(1, $page), $pages);
        $limit = Paginator::PER_PAGE;
        $offset = ($page - 1) * Paginator::PER_PAGE;

        $ids = [];
        foreach (Db::rows(
            'SELECT id FROM topics WHERE last_post_id > 0
              ORDER BY (CASE WHEN is_pinned = 1 THEN 2
                             WHEN ' . $enabled . ' = 1 AND hot_until > ? AND last_post_at > ? THEN 1
                             ELSE 0 END) DESC,
                       last_post_at DESC, id DESC
              LIMIT ' . $limit . ' OFFSET ' . $offset,
            [$now, $cutoff]
        ) as $row) {
            $ids[] = (int)$row['id'];
        }

        return ['ids' => $ids, 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    /**
     * Записи тем (Topic::forSection / Reads::unreadPage) → карточки.
     * Контекст страницы строится один раз, рендер сбрасывается один раз.
     *
     * $landing сохранён для совместимости вызовов: ссылка всех карточек теперь
     * единая (корень темы), поэтому на поведение больше не влияет.
     * @param array[] $topics
     * @return array[]
     */
    public static function forTopics(array $topics, bool $landing = false): array
    {
        if ($topics === []) return [];

        $ctx   = self::context($topics);
        $items = [];
        foreach ($topics as $topic) {
            $item = self::forTopic($topic, $landing, $ctx);
            if ($item !== null) $items[] = $item;
        }

        // Один flush на страницу вместо flush на каждую карточку.
        RenderCache::flushAll();

        return $items;
    }

    public static function item(int $topicId): ?array
    {
        $topic = Topic::find($topicId);
        if ($topic === null) return null;

        $items = self::forTopics([$topic]);
        return $items[0] ?? null;
    }

    /**
     * Карточка по записи темы. Тема без сообщений показывает автора темы и пустое превью.
     * Без контекста (одиночный вызов) он строится для одной темы — поведение прежнее.
     *
     * Контент: обычная тема — последнее сообщение, новостная (is_news) — стартовое.
     * Ссылка: единая для всех — корень темы без ?page (переход из логики
     * непрочитанного). $landing сохранён для совместимости, на ссылку не влияет.
     */
    public static function forTopic(array $topic, bool $landing = false, ?array $ctx = null): ?array
    {
        $topicId = (int)($topic['id'] ?? 0);
        if ($topicId <= 0) return null;

        $ctx ??= self::context([$topic]);

        $isNews = !empty($topic['is_news']);
        $postId = (int)($topic['last_post_id'] ?? 0);

        $authorId  = (int)$topic['author_id'];
        $createdAt = (int)$topic['created_at'];
        $hasLast   = false;

        if ($isNews) {
            // Новость: КОНТЕНТ карточки — стартовое сообщение (автор, дата,
            // превью, вложения). Ссылка из него не строится (единая ниже).
            $first = $ctx['first'][$topicId] ?? null;
            if ($first !== null) {
                $postId    = (int)$first['id'];
                $authorId  = (int)$first['author_id'];
                $createdAt = (int)$first['created_at'];
                $hasLast   = true;
            } else {
                // Сообщений нет (или стартовое исчезло) — пустая карточка.
                $postId = 0;
            }
        } elseif ($postId > 0) {
            if (!empty($topic['last_post_author_id'])) {
                // Быстрый путь: денормализованные поля записи темы.
                $authorId  = (int)$topic['last_post_author_id'];
                $createdAt = (int)($topic['last_post_created_at'] ?? $topic['created_at']);
                $hasLast   = true;
            } else {
                // Запасной путь для тем без денормализации.
                foreach (Post::rows($topicId) as $row) {
                    if ((int)$row['id'] === $postId) {
                        $authorId  = (int)$row['author_id'];
                        $createdAt = (int)$row['created_at'];
                        $hasLast   = true;
                        break;
                    }
                }
            }
        }

        $sectionId = (int)$topic['section_id'];

        // Имя автора и заголовок раздела — из контекста; запасной точечный
        // запрос нужен только для автора, найденного запасным путём.
        $authorName = $ctx['users'][$authorId] ?? null;
        if ($authorName === null) {
            $author = User::find($authorId);
            $authorName = (string)($author['username'] ?? '—');
        }

        $sectionTitle = $ctx['sections'][$sectionId] ?? null;
        if ($sectionTitle === null) {
            $section = Section::find($sectionId);
            $sectionTitle = (string)($section['title'] ?? '');
        }

        // ЕДИНАЯ ссылка для всех карточек: корень темы без ?page. TopicController
        // сам посадит вошедшего на первое непрочитанное (всё прочитано — на
        // последнее), гостя — на 1-ю страницу. Видно весь новый контент.
        $url = '/topic/' . $topicId;

        // Тело и строка рендер-кэша уже в памяти (Post::primeExcerpts), поэтому
        // здесь нет ни одного запроса на тёплой ленте; flush — общий на страницу.
        $excerpt = $hasLast ? Post::excerpt($topicId, $postId, null, false) : '';

        // Определение опроса прогрето пакетно; мой голос и права — индивидуально.
        $pollPanel = Poll::panel($topicId, $topic);

        return [
            'topic'         => $topic,
            'topic_id'      => $topicId,
            'post_id'       => $postId,
            'title'         => (string)$topic['title'],
            'author_id'     => $authorId,
            'author_name'   => $authorName,
            'created_at'    => $createdAt,
            'excerpt'       => $excerpt,
            'views'         => ViewCounter::get($topicId),
            'replies'       => max(0, (int)$topic['posts_count'] - 1),
            'section_id'    => $sectionId,
            'section_title' => $sectionTitle,
            'url'           => $url,
            'is_pinned'     => !empty($topic['is_pinned']),
            'is_hot'        => $ctx['rules']['enabled'] && HotTopics::active($topic, $ctx['now'], $ctx['rules']),
            'is_poll'       => $pollPanel !== null,
            'is_closed'     => !empty($topic['is_closed']),
            'is_news'       => $isNews,
            'poll'          => $pollPanel,
        ];
    }

    /**
     * Общие данные страницы: один запрос на сущность вместо запроса на карточку.
     * Для новостных тем пары прогрева — (тема, стартовое сообщение), а не
     * последнее: карточка показывает именно его тело и вложения.
     * @param array[] $topics
     * @return array{users: array<int,string>, sections: array<int,string>, rules: array, now: int, first: array<int,array>}
     */
    private static function context(array $topics): array
    {
        $authorIds = [];
        $topicIds  = [];
        $pairs     = [];
        $news      = [];

        foreach ($topics as $topic) {
            $topicId = (int)($topic['id'] ?? 0);
            if ($topicId <= 0) continue;

            $topicIds[$topicId] = true;

            if (!empty($topic['is_news'])) {
                // Стартовое сообщение доберём одним запросом ниже;
                // автор темы — запасной вариант для темы без сообщений.
                $news[$topicId] = (int)($topic['author_id'] ?? 0);
                continue;
            }

            $postId = (int)($topic['last_post_id'] ?? 0);
            if ($postId > 0 && !empty($topic['last_post_author_id'])) {
                $authorIds[(int)$topic['last_post_author_id']] = true;
                $pairs[] = [$topicId, $postId];
            } else {
                $authorIds[(int)($topic['author_id'] ?? 0)] = true;
            }
        }

        $first = self::firstPosts(array_keys($news));
        foreach ($news as $topicId => $authorId) {
            if (isset($first[$topicId])) {
                $authorIds[(int)$first[$topicId]['author_id']] = true;
                $pairs[] = [$topicId, (int)$first[$topicId]['id']];
            } else {
                $authorIds[$authorId] = true;
            }
        }

        $users = [];
        foreach (self::inRows('SELECT id, username FROM users WHERE id IN (%s)', array_keys($authorIds)) as $row) {
            $users[(int)$row['id']] = (string)$row['username'];
        }

        // Разделы — справочник целиком: один запрос наполняет и карточки,
        // и снапшот Section (шапка/крошки/сайдбар читают уже из памяти).
        $sections = [];
        foreach (Section::all() as $section) {
            $sections[(int)$section['id']] = (string)$section['title'];
        }

        ViewCounter::getMany(array_keys($topicIds));
        Post::primeExcerpts($pairs);
        Attachment::primeForPosts($pairs);
        Poll::primeForTopics(array_keys($topicIds));

        return [
            'users'    => $users,
            'sections' => $sections,
            'rules'    => HotTopics::rules(),
            'now'      => time(),
            'first'    => $first,
        ];
    }

    /**
     * Стартовые сообщения новостных тем одним запросом на страницу:
     * минимальный id на тему (PK posts) + автор/дата. Темы без сообщений
     * в карту не попадают.
     * @param array<int,int> $topicIds
     * @return array<int, array{id:int, author_id:int, created_at:int}>
     */
    private static function firstPosts(array $topicIds): array
    {
        $topicIds = array_values(array_unique(array_filter(
            array_map('intval', $topicIds),
            static fn (int $id): bool => $id > 0
        )));
        if ($topicIds === []) return [];

        $in = implode(',', array_fill(0, count($topicIds), '?'));
        $out = [];
        foreach (Db::rows(
            'SELECT p.topic_id, p.id, p.author_id, p.created_at
               FROM posts p
               JOIN (SELECT topic_id, MIN(id) AS id FROM posts WHERE topic_id IN (' . $in . ') GROUP BY topic_id) f
                 ON f.topic_id = p.topic_id AND f.id = p.id',
            $topicIds
        ) as $r) {
            $out[(int)$r['topic_id']] = [
                'id'         => (int)$r['id'],
                'author_id'  => (int)$r['author_id'],
                'created_at' => (int)$r['created_at'],
            ];
        }
        return $out;
    }

    /**
     * SELECT … IN (…) одним запросом. Проекция только тех полей, что нужны
     * карточке (имя автора) — полные записи не читаются.
     * @param array<int,int> $ids
     * @return array<int,array>
     */
    private static function inRows(string $sql, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        if ($ids === []) return [];

        return Db::rows(sprintf($sql, implode(',', array_fill(0, count($ids), '?'))), $ids);
    }
}