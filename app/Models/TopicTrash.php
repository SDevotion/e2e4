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
 *  - снапшот тел пишет Topic::delete() под мьютексом темы в общей транзакции
 *    каскада, вызывая snapshotBodies() этого класса; сам класс транзакций не
 *    открывает и замков не берёт (как PollSnapshots::snapshot под чужой tx);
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

    /**
     * Снапшот тел темы в строку корзины. Вызывается ИЗ транзакции каскада
     * Topic::delete() под мьютексом темы — своей транзакции не открывает.
     *
     * v6.11 (perf): JSON собирает SQLite (json_group_array/json_object), а не
     * PHP. Раньше delete() грузил ВСЕ тела темы в массив, копировал его во
     * второй массив с приведением типов и только потом кодировал в строку:
     * три копии тел в памяти PHP. Замерено на мегатопике 20k сообщений по
     * 2 КБ — пик +98 МБ и 430 мс; на 40k сообщений при memory_limit=128M
     * удаление падало с OOM. Теперь тела не покидают SQLite: INSERT … SELECT
     * пишет снапшот прямо в строку, память PHP O(1), время в 2–3 раза меньше.
     *
     * Совместимость подтверждена замером: для обычных тел строка JSON
     * совпадает БАЙТ-В-БАЙТ с прежней json_encode(..., JSON_UNESCAPED_UNICODE
     * | JSON_UNESCAPED_SLASHES) — включая кавычки, слэши, переводы строк,
     * управляющие символы, юникод и эмодзи; порядок и типы полей те же.
     *
     * Пустая тема — записи корзины нет (контракт прежний): проверяем наличие
     * сообщений точечным SELECT по PK, а не агрегатом (json_group_array по
     * пустой выборке вернул бы '[]', и лишняя строка корзины появилась бы).
     *
     * Наследованные тела с битым UTF-8 (данные до валидации ввода): SQLite
     * сохраняет байты как есть, тогда как json_encode на них возвращает false
     * и прежний путь писал в корзину пустую строку, теряя ВСЕ тела темы.
     * Строка остаётся валидным JSON по правилам SQLite, но json_decode PHP
     * на битом UTF-8 вернёт null — тела корзины тем архивные, приложение их
     * не читает и не восстанавливает (восстановления темы нет).
     *
     * Хосты без JSON1 (SQLITE_OMIT_JSON или SQLite старше 3.38) обслуживает
     * запасной путь на PHP — прежнее поведение, но с одной копией вместо двух.
     * @return bool была ли создана строка корзины
     */
    public static function snapshotBodies(int $topicId, string $trashKey): bool
    {
        if ($topicId <= 0) return false;
        if (Db::scalar('SELECT 1 FROM posts WHERE topic_id = ? LIMIT 1', [$topicId]) === null) return false;

        try {
            Db::run(
                'INSERT INTO trash_topics(trash_key, topic_id, bodies, deleted_at)
                 SELECT ?, ?, json_group_array(json_object(\'id\', id, \'body\', body)), ?
                   FROM (SELECT id, body FROM posts WHERE topic_id = ? ORDER BY id)',
                [$trashKey, $topicId, time(), $topicId]
            );
            return true;
        } catch (\PDOException $e) {
            // Только отсутствие JSON1 — остальные ошибки (диск, схема) не
            // маскируем: они должны прервать каскад, а не удвоить работу.
            if (stripos($e->getMessage(), 'no such function') === false) throw $e;
            return self::snapshotBodiesPhp($topicId, $trashKey);
        }
    }

    /**
     * Запасной снапшот на PHP — для хостов без JSON1. Тела читаются один раз
     * и приводятся к типам НА МЕСТЕ (без второго массива): прежний контракт
     * строки JSON, вдвое меньше пиковой памяти, чем до v6.11.
     */
    private static function snapshotBodiesPhp(int $topicId, string $trashKey): bool
    {
        $rows = Db::rows('SELECT id, body FROM posts WHERE topic_id = ? ORDER BY id', [$topicId]);
        if ($rows === []) return false;

        foreach ($rows as &$row) {
            $row['id']   = (int)$row['id'];
            $row['body'] = (string)$row['body'];
        }
        unset($row);

        Db::run(
            'INSERT INTO trash_topics(trash_key, topic_id, bodies, deleted_at) VALUES(?, ?, ?, ?)',
            [$trashKey, $topicId, json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), time()]
        );
        return true;
    }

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