<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Blobs;
use App\Core\Db;
use App\Core\Files;

/**
 * Обслуживание вложений: уборка строк (устаревшие черновики, осиротевшие
 * привязки и закрепления) и уборка/сверка хранилища блобов. Вынесено из
 * Attachment — это cron-сторона модели, а не её запросы.
 *
 * Вызывается планировщиком (группы maintenance и dedup) и при загрузке
 * (gcDrafts, вероятностно). Фасад Attachment сохраняет прежние публичные
 * методы-обёртки: вызывающие (Cron, контроллеры, тесты) не меняются.
 *
 * Порядок операций не меняется: строка снимается первой (Attachment::remove
 * отпускает ссылки на блобы), файловая часть — после; курсоры проходов живут
 * в meta, бюджет времени прежний. Сводка для админки (dedupStats) осталась в
 * фасаде — она читает счётчики дедупликации, а не убирает файлы.
 */
final class AttachmentMaintenance
{
    private const DRAFT_TTL = 604800; // 7 дней

    /** Курсоры инкрементальных проходов в таблице meta. */
    private const GC_CURSOR    = 'gc_attachments_cursor';
    private const AUDIT_CURSOR = 'gc_att_audit_cursor';

    /** Итог сверки с диском: его читает и сводка админки (Attachment::dedupStats). */
    public const AUDIT_META = 'att_dedup_audit';

    /** Уборка своих устаревших черновиков (вызывается при загрузке, вероятно 1/20). */
    public static function gcDrafts(int $userId): void
    {
        $cutoff = time() - self::DRAFT_TTL;
        foreach (Attachment::forUser($userId) as $a) {
            if ((int)$a['created_at'] < $cutoff) Attachment::remove((int)$a['id']);
        }
    }

    /**
     * Плановая уборка вложений: осиротевшие привязки и закрепления, устаревшие
     * свободные черновики. Курсор в meta + бюджет времени. Обслуживание
     * хранилища — отдельная cron-группа 'dedup' (dedupGc).
     */
    public static function gc(bool $force = false): int
    {
        if (!$force && random_int(1, 500) !== 1) return 0;
        $cutoff = time() - self::DRAFT_TTL;
        $removed = 0;

        $cursor = (int)(Db::metaGet(self::GC_CURSOR) ?? '0');
        $deadline = microtime(true) + 0.2;
        $done = true;
        $last = $cursor;

        while (true) {
            $rows = Db::rows('SELECT * FROM attachments WHERE id > ? AND deleted_at = 0 ORDER BY id LIMIT 50', [$last]);
            if ($rows === []) break;

            foreach ($rows as $row) {
                $a = Attachment::hydrate($row);
                $last = (int)$a['id'];
                $postId = (int)$a['post_id'];
                if ($postId > 0) {
                    if (Post::find((int)$a['topic_id'], $postId) === null) {
                        Attachment::remove($last);
                        $removed++;
                    }
                } else {
                    $schedId = (int)$a['scheduled_id'];
                    if ($schedId > 0) {
                        $item = ScheduledTopic::find($schedId);
                        if ($item === null || ($item['status'] ?? '') !== 'pending') {
                            Attachment::remove($last);
                            $removed++;
                        }
                    } elseif ((int)$a['created_at'] < $cutoff) {
                        Attachment::remove($last);
                        $removed++;
                    }
                }
                if (microtime(true) >= $deadline) { $done = false; break; }
            }
            if (!$done) break;
        }

        if ($done) {
            Db::run('DELETE FROM meta WHERE key = ?', [self::GC_CURSOR]);
        } else {
            Db::metaSet(self::GC_CURSOR, (string)$last);
        }

        return $removed;
    }

    /**
     * Обслуживание хранилища — cron-группа 'dedup': уборка блобов-сирот и
     * сверка реестра с диском. Возвращает число удалённых объектов.
     */
    public static function dedupGc(bool $force = false): int
    {
        $removed = 0;
        try {
            $removed = Blobs::sweep($force ? 0.5 : 0.1);
        } catch (\Throwable $e) {
            error_log('[Attachment] уборка блобов: ' . $e->getMessage());
        }
        self::dedupAudit($force ? 1000 : 200);
        return $removed;
    }

    /**
     * Сверка реестра блобов с диском (наблюдаемость): бюджетный проход курсором,
     * накопительный итог цикла в meta. Расхождение — сигнал о потере файлов
     * (диск, ручное вмешательство, неполное восстановление бэкапа).
     * @return array{checked:int,missing:int,done:bool,at:int}
     */
    public static function dedupAudit(int $limit = 200): array
    {
        $limit  = max(1, $limit);
        $cursor = (string)(Db::metaGet(self::AUDIT_CURSOR) ?? '');

        $acc = ['checked' => 0, 'missing' => 0, 'done' => false, 'at' => 0];
        if ($cursor !== '') {
            $prev = json_decode((string)(Db::metaGet(self::AUDIT_META) ?? ''), true);
            if (is_array($prev)) $acc = array_merge($acc, $prev);
        }

        $rows = Db::rows(
            'SELECT hash FROM attachment_blobs WHERE hash > ? ORDER BY hash LIMIT ' . $limit,
            [$cursor]
        );
        foreach ($rows as $r) {
            $hash   = (string)$r['hash'];
            $cursor = $hash;
            $acc['checked']++;
            $file = Files::path(Blobs::rel($hash));
            clearstatcache(true, $file);
            if (!is_file($file)) $acc['missing']++;
        }

        $done = count($rows) < $limit;
        if ($done) {
            Db::run('DELETE FROM meta WHERE key = ?', [self::AUDIT_CURSOR]);
        } else {
            Db::metaSet(self::AUDIT_CURSOR, $cursor);
        }

        $acc['done'] = $done;
        $acc['at']   = time();
        Db::metaSet(self::AUDIT_META, json_encode($acc, JSON_UNESCAPED_UNICODE));

        if ($done && $acc['missing'] > 0) {
            error_log('[Attachment] реестр блобов расходится с диском: отсутствует файлов — ' . $acc['missing']);
        }
        return $acc;
    }
}