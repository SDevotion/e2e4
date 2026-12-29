<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Blobs;
use App\Core\Db;

/**
 * Корзина сообщений: снапшот при мягком удалении, листинг, TTL-уборка и
 * возврат отметок реакций. Вынесено из Post — это корзинная сторона модели,
 * отдельно от чтений и живой записи (этап E.2, тот же приём, что
 * Attachment → AttachmentMaintenance).
 *
 * Инварианты порядка сохранены дословно:
 *  - moveToTrash вызывается ДО DELETE FROM posts, пока тело и отметки живы;
 *    снапшот отметок лежит в строке корзины (trash_posts.reactions), иначе
 *    FK-каскад унёс бы их безвозвратно;
 *  - линейные точки delete/restore остались в фасаде Post (DELETE + changes()):
 *    этот класс транзакций не открывает и замков не берёт;
 *  - TTL 7 дней считается по deleted_at; уборка инкрементальная (курсор в
 *    meta, бюджет времени), просроченная запись уносит помеченные вложения
 *    и отпускает блобы через Blobs::release;
 *  - restoreMarks возвращает только отметки с живыми автором и реакцией:
 *    INSERT OR IGNORE чужие FK-нарушения не гасит.
 *
 * Публичные TRASH_TTL/moveToTrash/dropTrashRow/restoreMarks вызываются фасадом
 * Post; trashed()/gcTrash() доступны через прежние обёртки Post — вызывающие
 * (Cron, контроллеры, тесты) не меняются. Per-request мемо тел остаётся в
 * Post (сброс в tests/run.php не меняется); тело читается через Post::bodyGet.
 */
final class PostTrash
{
    /** Срок хранения удалённого сообщения в корзине (7 дней). */
    public const TRASH_TTL = 604800;

    /** Курсор инкрементальной уборки корзины в таблице meta. */
    private const GC_CURSOR = 'gc_trash_posts_cursor';
    private const GC_BATCH  = 100;
    private const GC_BUDGET = 0.2;

    /** @return array<int, array> записи корзины сообщений, свежие сверху */
    public static function trashed(): array
    {
        self::gcTrash();
        $out = [];
        foreach (Db::rows('SELECT * FROM trash_posts ORDER BY deleted_at DESC, topic_id ASC, post_id ASC') as $r) {
            $row = json_decode((string)$r['row'], true);
            $out[] = [
                'row'         => is_array($row) ? $row : [],
                'topic_id'    => (int)$r['topic_id'],
                'post_id'     => (int)$r['post_id'],
                'topic_title' => (string)$r['topic_title'],
                'author_name' => (string)$r['author_name'],
                'deleted_at'  => (int)$r['deleted_at'],
                'actor_id'    => (int)$r['actor_id'],
                'actor_name'  => (string)$r['actor_name'],
                'excerpt'     => (string)$r['excerpt'],
            ];
        }
        return $out;
    }

    /**
     * Уборка корзины: TTL (7 дней от deleted_at). Просроченная запись снимается
     * вместе с помеченными вложениями: строки attachments удаляются жёстко,
     * Blobs::release убирает файл, когда ссылок не осталось. Реконсиляция —
     * запись корзины без живой темы тоже уходит. Возвращает число убранных.
     * Вызывается при листинге корзины и планировщиком; $budget — потолок
     * времени прохода (null — self::GC_BUDGET).
     */
    public static function gcTrash(?float $budget = null): int
    {
        $cutoff   = time() - self::TRASH_TTL;
        $deadline = microtime(true) + ($budget ?? self::GC_BUDGET);
        $purged   = 0;

        while (microtime(true) < $deadline) {
            $expired = Db::rows(
                'SELECT topic_id, post_id FROM trash_posts WHERE deleted_at < ?
                 ORDER BY deleted_at LIMIT ' . self::GC_BATCH,
                [$cutoff]
            );
            if ($expired === []) break;
            foreach ($expired as $r) {
                self::dropTrashRow((int)$r['topic_id'], (int)$r['post_id']);
                $purged++;
                if (microtime(true) >= $deadline) break 2;
            }
        }

        $parts     = explode(':', (string)(Db::metaGet(self::GC_CURSOR) ?? '0:0'));
        $lastTopic = (int)($parts[0] ?? 0);
        $lastPost  = (int)($parts[1] ?? 0);
        $done      = true;

        while (microtime(true) < $deadline) {
            $rows = Db::rows(
                'SELECT topic_id, post_id FROM trash_posts
                 WHERE topic_id > ? OR (topic_id = ? AND post_id > ?)
                 ORDER BY topic_id, post_id LIMIT ' . self::GC_BATCH,
                [$lastTopic, $lastTopic, $lastPost]
            );
            if ($rows === []) break;
            foreach ($rows as $r) {
                $topicId   = (int)$r['topic_id'];
                $postId    = (int)$r['post_id'];
                $lastTopic = $topicId;
                $lastPost  = $postId;
                if (Topic::find($topicId) === null) {
                    self::dropTrashRow($topicId, $postId);
                    $purged++;
                }
                if (microtime(true) >= $deadline) { $done = false; break 2; }
            }
        }
        if (microtime(true) >= $deadline) $done = false;

        if ($done) {
            Db::run('DELETE FROM meta WHERE key = ?', [self::GC_CURSOR]);
        } else {
            Db::metaSet(self::GC_CURSOR, $lastTopic . ':' . $lastPost);
        }

        return $purged;
    }

    /** Снять запись корзины и жёстко удалить её помеченные вложения (файлы — через release). */
    public static function dropTrashRow(int $topicId, int $postId): void
    {
        Db::run('DELETE FROM trash_posts WHERE topic_id = ? AND post_id = ?', [$topicId, $postId]);

        $rows = Db::rows(
            'SELECT hash, thumb_hash FROM attachments WHERE topic_id = ? AND post_id = ? AND deleted_at > 0',
            [$topicId, $postId]
        );
        Db::run('DELETE FROM attachments WHERE topic_id = ? AND post_id = ? AND deleted_at > 0', [$topicId, $postId]);
        foreach ($rows as $r) {
            Blobs::release((string)$r['hash']);
            if ((string)$r['thumb_hash'] !== '') Blobs::release((string)$r['thumb_hash']);
        }
    }

    /**
     * Перенос тела в корзину + снапшот метаданных; вложения помечаются
     * deleted_at, отметки реакций снапшотятся в строку корзины. Вызывается ДО
     * DELETE FROM posts — пока отметки ещё живы и читаются из post_reactions.
     */
    public static function moveToTrash(int $topicId, int $postId, array $row): void
    {
        $body = Post::bodyGet($topicId, $postId) ?? '';
        [$actorId, $actorName] = ModerationLog::actor();
        $topic  = Topic::find($topicId);
        $author = User::find((int)$row['author_id']);
        $attCount = count(Attachment::forPost($topicId, $postId));
        $marks = array_map(static fn (array $m): array => [
            'user_id'     => (int)$m['user_id'],
            'reaction_id' => (int)$m['reaction_id'],
            'created_at'  => (int)$m['created_at'],
        ], Db::rows(
            'SELECT user_id, reaction_id, created_at FROM post_reactions
              WHERE topic_id = ? AND post_id = ? ORDER BY user_id, reaction_id',
            [$topicId, $postId]
        ));

        Db::run(
            'INSERT OR REPLACE INTO trash_posts(topic_id, post_id, row, body, topic_title, author_name,
             excerpt, deleted_at, actor_id, actor_name, att_count, reactions)
             VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $topicId, $postId,
                json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                $body,
                (string)($topic['title'] ?? ''),
                (string)($author['username'] ?? ''),
                mb_substr($body, 0, 200),
                time(), $actorId, $actorName, $attCount,
                json_encode($marks, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]
        );

        Attachment::moveToTrash($topicId, $postId);
    }

    /**
     * Возврат отметок реакций из снапшота корзины. Отметки, чьи автор или
     * реакция удалены за время хранения, пропускаются: FK не даст их вставить,
     * а INSERT OR IGNORE чужие FK-нарушения НЕ гасит (он про UNIQUE/NOT NULL/
     * CHECK/PK) — поэтому живость проверяется запросом заранее.
     *
     * @param array<int, mixed> $marks снапшот trash_posts.reactions
     * @return int число возвращённых отметок
     */
    public static function restoreMarks(int $topicId, int $postId, array $marks): int
    {
        $users = [];
        $reactions = [];
        foreach ($marks as $m) {
            if (!is_array($m)) continue;
            $u = (int)($m['user_id'] ?? 0);
            $r = (int)($m['reaction_id'] ?? 0);
            if ($u > 0 && $r > 0) {
                $users[$u] = true;
                $reactions[$r] = true;
            }
        }
        if ($users === [] || $reactions === []) return 0;

        $aliveUsers     = self::aliveIds('users', array_keys($users));
        $aliveReactions = self::aliveIds('reactions', array_keys($reactions));

        $n = 0;
        foreach ($marks as $m) {
            if (!is_array($m)) continue;
            $u = (int)($m['user_id'] ?? 0);
            $r = (int)($m['reaction_id'] ?? 0);
            if (!isset($aliveUsers[$u], $aliveReactions[$r])) continue;
            $n += Db::run(
                'INSERT OR IGNORE INTO post_reactions(topic_id, post_id, user_id, reaction_id, created_at)
                 VALUES(?, ?, ?, ?, ?)',
                [$topicId, $postId, $u, $r, (int)($m['created_at'] ?? time())]
            );
        }
        return $n;
    }

    /**
     * Живые id из списка. Имя таблицы — только из белого списка: идентификатор
     * нельзя связать параметром, а список вызовов закрыт (users/reactions).
     * Запрос идёт пачками по 500 — не упереться в лимит переменных SQLite.
     *
     * @param int[] $ids
     * @return array<int, bool>
     */
    private static function aliveIds(string $table, array $ids): array
    {
        if (!in_array($table, ['users', 'reactions'], true)) return [];
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === []) return [];
        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            foreach (Db::rows('SELECT id FROM ' . $table . ' WHERE id IN (' . $in . ')', $chunk) as $r) {
                $out[(int)$r['id']] = true;
            }
        }
        return $out;
    }
}