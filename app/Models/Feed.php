<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Markdown;
use App\Core\Paginator;
use App\Core\ViewCounter;

/**
 * Карточка темы — единый источник данных для всех списков:
 * главная, раздел, непрочитанные. Разметка одна: partials/feed/item.php.
 *
 * Главная строит список по агрегированному индексу живых тем
 * (Topic::liveIndex(): закреплённые сверху, остальные — по последнему сообщению).
 * Раздел и непрочитанные отдают уже готовые записи тем — forTopics()
 * превращает их в те же карточки без повторного чтения тем.
 *
 * Стоимость: тела, авторы, разделы и счётчики просмотров читаются только
 * для текущей страницы (15 записей); индекс живёт в кэше FileDB.
 */
final class Feed
{
    public const EXCERPT = 300;

    /**
     * Страница ленты главной: items — карточки, остальное как у Paginator.
     * Закреплённые темы — сверху (между собой по свежести), как в разделе.
     */
    public static function page(int $page): array
    {
        $ids    = [];
        $times  = [];
        $pinned = [];

        foreach (Topic::liveIndex() as $topicId => $row) {
            if ((int)$row['last_post_id'] <= 0) continue; // пустые темы в ленте не показываем
            $ids[]    = (int)$topicId;
            $times[]  = (int)$row['last_post_at'];
            $pinned[] = (int)!empty($row['is_pinned']);
        }

        if ($ids !== []) {
            // Тот же порядок, что в Topic::forSection: закрепление → свежесть → id
            array_multisort($pinned, SORT_DESC, $times, SORT_DESC, $ids, SORT_DESC);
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
     * $landing = true — ссылка без ?page и #anchor: сервер сам посадит
     * на первое непрочитанное (используется на /unread).
     *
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

    /**
     * Карточка по записи темы. Тема без сообщений не исчезает из списка:
     * показываем автора темы, дату создания и пустое превью.
     */
    public static function forTopic(array $topic, bool $landing = false): ?array
    {
        $topicId = (int)($topic['id'] ?? 0);
        if ($topicId <= 0) return null;

        $postId = (int)($topic['last_post_id'] ?? 0);
        $post   = $postId > 0 ? Post::find($topicId, $postId) : null;

        $authorId  = $post !== null ? (int)$post['author_id'] : (int)$topic['author_id'];
        $createdAt = $post !== null ? (int)$post['created_at'] : (int)$topic['created_at'];
        $author    = User::find($authorId);
        $section   = Section::find((int)$topic['section_id']);

        $url = '/topic/' . $topicId;
        if (!$landing && $post !== null) {
            $url = topic_url($topicId, Post::pageOf($topicId, $postId), 'post-' . $postId);
        }

        return [
            'topic'         => $topic, // для Reads::isUnread в шаблоне
            'topic_id'      => $topicId,
            'post_id'       => $post !== null ? $postId : 0,
            'title'         => (string)$topic['title'],
            'author_id'     => $authorId,
            'author_name'   => (string)($author['username'] ?? '—'),
            'created_at'    => $createdAt,
            'excerpt'       => $post !== null ? self::excerpt((string)($post['body'] ?? '')) : '',
            'views'         => ViewCounter::get($topicId),
            'replies'       => max(0, (int)$topic['posts_count'] - 1),
            'section_id'    => (int)$topic['section_id'],
            'section_title' => (string)($section['title'] ?? ''),
            'url'           => $url,
            'is_pinned'     => !empty($topic['is_pinned']),
            'is_closed'     => !empty($topic['is_closed']),
        ];
    }

    /** Plain-text превью: рендерим только начало тела, снимаем теги, схлопываем пробелы. */
    public static function excerpt(string $body, int $limit = self::EXCERPT): string
    {
        $html = Markdown::toHtml(mb_substr($body, 0, 1200));
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim((string)preg_replace('/\s+/u', ' ', $text));

        return mb_strlen($text) > $limit ? mb_substr($text, 0, $limit) . '…' : $text;
    }
}