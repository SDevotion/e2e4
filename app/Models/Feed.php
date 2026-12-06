<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Markdown;
use App\Core\Paginator;
use App\Core\ViewCounter;

/**
 * Лента «Новые сообщения» для главной страницы.
 *
 * Источник — агрегированный индекс живых тем Topic::liveIndex(): из каждой
 * темы берётся её последнее сообщение. Отдельного журнала и миграций не нужно,
 * удаление тем/аккаунтов подхватывается само (индекс уже чистится каскадом).
 *
 * Стоимость: сортировка параллельных массивов (array_multisort, без замыканий)
 * по индексу, который и так живёт в кэше FileDB; тела, авторы, разделы и
 * счётчики просмотров читаются ТОЛЬКО для текущей страницы (15 записей).
 * Гостей сверху накрывает micro-cache HttpCache.
 */
final class Feed
{
    public const EXCERPT = 300;

    /** Страница ленты: items — готовые карточки, остальное как у Paginator. */
    public static function page(int $page): array
    {
        $ids   = [];
        $times = [];

        foreach (Topic::liveIndex() as $topicId => $row) {
            if ((int)$row['last_post_id'] <= 0) continue; // пустые темы в ленте не показываем
            $ids[]   = (int)$topicId;
            $times[] = (int)$row['last_post_at'];
        }

        if ($ids !== []) {
            array_multisort($times, SORT_DESC, $ids, SORT_DESC);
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

    private static function item(int $topicId): ?array
    {
        $topic = Topic::find($topicId);
        if ($topic === null) return null;

        $postId = (int)($topic['last_post_id'] ?? 0);
        $post   = $postId > 0 ? Post::find($topicId, $postId) : null;
        if ($post === null) return null;

        $authorId = (int)$post['author_id'];
        $author   = User::find($authorId);
        $section  = Section::find((int)$topic['section_id']);
        $url      = topic_url($topicId, Post::pageOf($topicId, $postId), 'post-' . $postId);

        return [
            'topic'         => $topic, // для Reads::isUnread в шаблоне
            'topic_id'      => $topicId,
            'post_id'       => $postId,
            'title'         => (string)$topic['title'],
            'author_id'     => $authorId,
            'author_name'   => (string)($author['username'] ?? '—'),
            'created_at'    => (int)$post['created_at'],
            'excerpt'       => self::excerpt((string)($post['body'] ?? '')),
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