<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Db;
use App\Core\Files;

/**
 * Корзина тем: окончательная уборка удалённых тем — обработчик задачи
 * topic.purge и плановый TTL-проход. Вынесено из Topic — это cron/queue-
 * сторона модели, отдельно от чтений, списков и живой записи (этап E.3,
 * тот же приём, что Post → PostTrash и Attachment → AttachmentMaintenance).
 *
 * Инварианты порядка сохранены дословно:
 *  - снапшот тел пишет сам Topic::delete() под мьютексом темы в общей
 *    транзакции каскада; этот класс транзакций не открывает и замков не берёт;
 *  - ключ корзины валидируется /^[A-Za-z0-9_]+$/ перед DELETE: мусор в
 *    payload/строке не доходит до SQL (gcTrash такой ключ и пропускает);
 *  - legacy-каталог trash/{key} (до переезда в БД) убирается вместе со
 *    строкой; в purgeTrash его удаление тоже считается уборкой (лог
 *    topic.purge), даже если строки корзины уже нет;
 *  - жалобы темы (Report::forgetForTopic) снимаются при purge независимо
 *    от наличия корзины и логируются отдельно (report.purge).
 *
 * Вызывающие (Cron::runTask/gcDerived, bin/worker.php, тесты) не меняются:
 * Topic::purgeTrash() и Topic::gcTrash() остались тонкими обёртками.
 * Per-request снапшот Topic::$live не затрагивается.
 */
final class TopicTrash
{
    /** Срок хранения тел удалённой темы в корзине (7 дней). */
    private const TRASH_TTL = 604800;

    public static function purgeTrash(array $payload): void
    {
        $trash   = (string)($payload['trash'] ?? '');
        $topicId = (int)($payload['topic_id'] ?? 0);
        $topic   = is_array($payload['topic'] ?? null) ? $payload['topic'] : [];
        $title   = (string)($topic['title'] ?? ('#' . $topicId));

        $deleted = false;
        if ($trash !== '' && str_starts_with($trash, 'trash/')) {
            $key = substr($trash, strlen('trash/'));
            if (preg_match('/^[A-Za-z0-9_]+$/', $key) === 1) {
                $deleted = Db::run('DELETE FROM trash_topics WHERE trash_key = ?', [$key]) > 0;
            }
            // Legacy-каталог корзины (до переезда в БД) — убираем, если остался.
            if (Files::deleteDir($trash)) $deleted = true;
        }

        if ($deleted) {
            ModerationLog::recordAs(
                $payload,
                'topic.purge',
                'Тема «' . $title . '»: файлы сообщений окончательно удалены из корзины',
                0,
                ['topic_id' => $topicId, 'trash' => $trash]
            );
        }

        if ($topicId > 0) {
            $reports = Report::forgetForTopic($topicId);
            if ($reports !== []) {
                ModerationLog::recordAs(
                    $payload,
                    'report.purge',
                    'Снято жалоб: ' . count($reports) . ' (' . ModerationLog::idList($reports) . ') — удалена тема «' . $title . '»',
                    0,
                    ['topic_id' => $topicId, 'report_ids' => $reports]
                );
            }
        }
    }

    /**
     * Уборка корзины тем по TTL (7 дней от deleted_at) — страховка на случай
     * потерянной или ушедшей в dead задачи topic.purge. Раньше тела удалённой
     * темы лежали файлом и вычищались Files::gcTrash по mtime безусловно;
     * строка в БД должна иметь такой же гарантированный срок жизни.
     * Legacy-каталог корзины, если остался, убирается вместе со строкой.
     * Вызов — только плановый (Cron, группа «Обслуживание»).
     * @return int число убранных записей
     */
    public static function gcTrash(): int
    {
        $cutoff = time() - self::TRASH_TTL;
        $n = 0;
        foreach (Db::rows('SELECT trash_key FROM trash_topics WHERE deleted_at < ?', [$cutoff]) as $row) {
            $key = (string)$row['trash_key'];
            if (preg_match('/^[A-Za-z0-9_]+$/', $key) !== 1) continue;
            $n += Db::run('DELETE FROM trash_topics WHERE trash_key = ?', [$key]);
            Files::deleteDir('trash/' . $key);
        }
        return $n;
    }
}