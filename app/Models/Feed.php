<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Paginator;
use App\Core\ViewCounter;

/**
 * Карточка темы — единый источник данных для всех списков:
 * главная, раздел, непрочитанные. Разметка одна: partials/feed/item.php.
 *
 * Главная строит список по агрегированному индексу живых тем
 * (Topic::liveIndex(): закреплённые → горячие → остальные по последнему сообщению).
 * Раздел и непрочитанные отдают уже готовые записи тем — forTopics()
 * превращает их в те же карточки без повторного чтения тем.
 *
 * Стоимость: превью — готовый HTML из кэша .html (тела .md не читаются);
 * авторы, разделы и счётчики просмотров — только для текущей страницы
 * (15 записей); индекс живёт в кэше FileDB.
 */
final class Feed
{
    /**
     * Страница ленты главной: items — карточки, остальное как у Paginator.
     * Закреплённые темы — сверху, за ними горячие (между собой по свежести),
     * затем обычные — тот же порядок, что в разделе.
     */
    public static function page(int $page): array
    {
        $now   = time();
        $rules = HotTopics::rules();
        $ids   = [];
        $times = [];
        $ranks = [];

        foreach (Topic::liveIndex() as $topicId => $row) {
            if ((int)$row['last_post_id'] <= 0) continue; // пустые темы в ленте не показываем
            $ids[]   = (int)$topicId;
            $times[] = (int)$row['last_post_at'];
            $ranks[] = HotTopics::rank($row, $now, $rules);
        }

        if ($ids !== []) {
            // Тот же порядок, что в Topic::forSection: закрепление/горячесть → свежесть → id
            array_multisort($ranks, SORT_DESC, $times, SORT_DESC, $ids, SORT_DESC);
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
        $post   = null;
        if ($postId > 0) {
            // Метаданные последнего сообщения без чтения тела .md (превью — из кэша .html)
            foreach (Post::rows($topicId) as $row) {
                if ((int)$row['id'] === $postId) { $post = $row; break; }
            }
        }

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
            'excerpt'       => $post !== null ? Post::rendered($topicId, $postId) : '', // HTML-превью
            'views'         => ViewCounter::get($topicId),
            'replies'       => max(0, (int)$topic['posts_count'] - 1),
            'section_id'    => (int)$topic['section_id'],
            'section_title' => (string)($section['title'] ?? ''),
            'url'           => $url,
            'is_pinned'     => !empty($topic['is_pinned']),
            'is_hot'        => HotTopics::isHot($topic),
            'is_poll'       => Poll::exists($topicId),
            'is_closed'     => !empty($topic['is_closed']),
        ];
    }
}