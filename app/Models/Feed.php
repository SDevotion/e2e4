<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Cache;
use App\Core\Paginator;
use App\Core\ViewCounter;

/**
 * Карточка темы — единый источник данных для всех списков (главная, раздел,
 * непрочитанные). Разметка одна: partials/feed/item.php.
 *
 * v5 (perf): карточка последнего сообщения строится по денормализованным полям
 * записи темы (last_post_author_id/created_at/page) — БЕЗ чтения журнала
 * posts/topic_{id}. Превью — ограниченный по длине HTML (Post::excerpt),
 * а не полный HTML сообщения. Список главной кэшируется между
 * запросами по структурной версии индексов + минутный бакет горячести. Темы до
 * денормализации обслуживаются запасным путём (чтение журнала) — без миграции.
 *
 * v5.1: карточка несёт данные опроса (Poll::panel) — лента рисует секцию опроса
 * тем же партиалом poll/panel, что и страница темы. Вложения рисует партиал
 * post/attachments по post_id (данные он берёт сам).
 */
final class Feed
{
    private const HOT_SORT_BUCKET = 60;

    /** Страница ленты главной: закреплённые → горячие → остальные по свежести. */
    public static function page(int $page): array
    {
        $now   = time();
        $rules = HotTopics::rules();

        // Отсортированный список id кэшируется между запросами: запись контента
        // меняет версию индексов → пересчёт; угасание горячести — за минуту.
        // Раньше array_multisort по ВСЕМ живым темам шёл на каждый запрос.
        $key = Cache::prefix() . ':feed:' . Topic::liveVersion()
            . ':' . intdiv($now, self::HOT_SORT_BUCKET)
            . ':' . md5(serialize($rules));

        $ids = Cache::get($key);
        if (!is_array($ids)) {
            $ids = [];
            $times = [];
            $ranks = [];
            foreach (Topic::liveIndex() as $topicId => $row) {
                if ((int)$row['last_post_id'] <= 0) continue;
                $ids[]   = (int)$topicId;
                $times[] = (int)$row['last_post_at'];
                $ranks[] = HotTopics::rank($row, $now, $rules);
            }
            if ($ids !== []) {
                array_multisort($ranks, SORT_DESC, $times, SORT_DESC, $ids, SORT_DESC);
            }
            Cache::set($key, $ids);
        }

        $result = Paginator::paginate($ids, $page);

        $items = [];
        foreach ($result['items'] as $topicId) {
            $item = self::item((int)$topicId);
            if ($item !== null) $items[] = $item;
        }
        $result['items'] = $items;

        return $result;
    }

    /**
     * Записи тем (Topic::forSection / Reads::unreadPage) → карточки.
     * @param array[] $topics
     * @return array[]
     */
    public static function forTopics(array $topics, bool $landing = false): array
    {
        $items = [];
        foreach ($topics as $topic) {
            $item = self::forTopic($topic, $landing);
            if ($item !== null) $items[] = $item;
        }
        return $items;
    }

    public static function item(int $topicId): ?array
    {
        $topic = Topic::find($topicId);
        return $topic === null ? null : self::forTopic($topic);
    }

    /** Карточка по записи темы. Тема без сообщений показывает автора темы и пустое превью. */
    public static function forTopic(array $topic, bool $landing = false): ?array
    {
        $topicId = (int)($topic['id'] ?? 0);
        if ($topicId <= 0) return null;

        $postId = (int)($topic['last_post_id'] ?? 0);

        $authorId  = (int)$topic['author_id'];
        $createdAt = (int)$topic['created_at'];
        $lastPage  = 1;
        $hasLast   = false;

        if ($postId > 0) {
            if (!empty($topic['last_post_author_id'])) {
                // Быстрый путь: денормализованные поля записи темы.
                $authorId  = (int)$topic['last_post_author_id'];
                $createdAt = (int)($topic['last_post_created_at'] ?? $topic['created_at']);
                $lastPage  = max(1, (int)($topic['last_post_page'] ?? 1));
                $hasLast   = true;
            } else {
                // Запасной путь для тем до денормализации.
                foreach (Post::rows($topicId) as $row) {
                    if ((int)$row['id'] === $postId) {
                        $authorId  = (int)$row['author_id'];
                        $createdAt = (int)$row['created_at'];
                        $lastPage  = Post::pageOf($topicId, $postId);
                        $hasLast   = true;
                        break;
                    }
                }
            }
        }

        $author  = User::find($authorId);
        $section = Section::find((int)$topic['section_id']);

        $url = '/topic/' . $topicId;
        if (!$landing && $hasLast) {
            $url = topic_url($topicId, $lastPage, 'post-' . $postId);
        }

        // Превью — ограниченный HTML с форматированием; toHtml экранирует ввод сам.
        $excerpt = $hasLast ? Post::excerpt($topicId, $postId) : '';

        // Секция опроса — те же данные, что на странице темы (Poll::panel);
        // null — опроса нет. Карточка ленты рисует её партиалом poll/panel.
        $pollPanel = Poll::panel($topicId, $topic);

        return [
            'topic'         => $topic,
            'topic_id'      => $topicId,
            'post_id'       => $postId,
            'title'         => (string)$topic['title'],
            'author_id'     => $authorId,
            'author_name'   => (string)($author['username'] ?? '—'),
            'created_at'    => $createdAt,
            'excerpt'       => $excerpt,
            'views'         => ViewCounter::get($topicId),
            'replies'       => max(0, (int)$topic['posts_count'] - 1),
            'section_id'    => (int)$topic['section_id'],
            'section_title' => (string)($section['title'] ?? ''),
            'url'           => $url,
            'is_pinned'     => !empty($topic['is_pinned']),
            'is_hot'        => HotTopics::isHot($topic),
            'is_poll'       => $pollPanel !== null,
            'is_closed'     => !empty($topic['is_closed']),
            'poll'          => $pollPanel,
        ];
    }
}