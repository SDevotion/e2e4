<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\ContentVersion;
use App\Core\Db;
use App\Core\Files;

/**
 * Запись каталога реакций: создание, правка (в т.ч. замена картинки),
 * тумблер отображения и удаление. Вынесено из Reaction — это «пишущая»
 * сторона каталога, отдельно от чтений, отметок и агрегатов.
 *
 * Инварианты порядка сохранены дословно:
 *  - создание: строка первой (лимит и квота под тем же BEGIN IMMEDIATE),
 *    файл после коммита, сбой записи файла снимает строку;
 *  - правка: новый файл ДО транзакции, но в своё имя (в имени хэш байтов),
 *    поэтому живой файл не перезаписывается; откат/отказ правил убирает
 *    новый файл как сироту, старый удаляется только после коммита;
 *  - удаление: отметки снимаются FK-каскадом в транзакции, файл — после;
 *    сбой файловой части не превращается в 500 (уберёт ReactionFiles::gcFiles).
 *
 * Ревизии тем и разделов бампит Reaction::bumpTopic — общая точка с тумблером
 * отметок, чтобы правило инвалидации не разъехалось между двумя путями.
 */
final class ReactionCatalog
{
    /**
     * Квота диска на пользователя: сумма размеров его личных реакций.
     * Проверяется ВНУТРИ транзакции записи, как и лимит количества: снаружи
     * два параллельных создания оба прошли бы проверку. $excludeId — правка,
     * чтобы байты заменяемой реакции не считались дважды. 0 — квоты нет.
     */
    private static function quotaError(int $ownerId, int $addBytes, int $excludeId = 0): ?string
    {
        if ($ownerId <= 0) return null;
        $quota = (int)Settings::reactions()['personal_quota_kb'];
        if ($quota <= 0) return null;
        $used = (int)(Db::scalar(
            'SELECT COALESCE(SUM(size), 0) FROM reactions WHERE owner_id = ? AND id <> ?',
            [$ownerId, $excludeId]
        ) ?? 0);
        if ($used + $addBytes > $quota * 1024) {
            return 'Превышена квота личных реакций: ' . $quota . ' КБ. Удалите что-нибудь или загрузите картинку меньше.';
        }
        return null;
    }

    /**
     * Создание реакции. $ownerId = 0 — глобальный каталог (в БД NULL).
     * Строка пишется первой, файл — после коммита; сбой записи файла
     * откатывает строку (порядок блокировок движка).
     *
     * Лимит личных реакций проверяется под тем же BEGIN IMMEDIATE, что и
     * вставка: внешняя проверка пропустила бы два параллельных создания.
     * Глобальный каталог (ownerId = 0) лимитом личных не ограничен.
     *
     * @param array $upload результат validateUpload()
     * @return array{ok: bool, error?: string, id?: int}
     */
    public static function create(string $title, int $ownerId, bool $isPublic, int $position, array $upload): array
    {
        $now = time();
        // Хэш считается ДО транзакции: под BEGIN IMMEDIATE мы единственные
        // писатели и не тратим это время на CPU по байтам картинки.
        $hash = hash('sha256', (string)$upload['raw']);
        $res = Db::tx(static function () use ($title, $ownerId, $isPublic, $position, $upload, $now, $hash): array {
            if ($ownerId > 0) {
                $limit = Settings::reactions()['personal_limit'];
                $have  = (int)(Db::scalar('SELECT COUNT(*) FROM reactions WHERE owner_id = ?', [$ownerId]) ?? 0);
                if ($have >= $limit) {
                    return ['error' => 'Достигнут лимит личных реакций: ' . $limit . '.'];
                }
                $quotaError = self::quotaError($ownerId, (int)$upload['size']);
                if ($quotaError !== null) return ['error' => $quotaError];
            }
            Db::run(
                'INSERT INTO reactions(owner_id, title, ext, size, width, height, hash, is_public, is_visible, position, created_at, updated_at)
                 VALUES(?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?)',
                [$ownerId > 0 ? $ownerId : null, $title, $upload['ext'], $upload['size'],
                 $upload['width'], $upload['height'], $hash, $isPublic ? 1 : 0, $position, $now, $now]
            );
            return ['id' => (int)Db::pdo()->lastInsertId()];
        });
        if (isset($res['error'])) return ['ok' => false, 'error' => (string)$res['error']];
        $id = (int)$res['id'];

        try {
            Files::put(Reaction::rel($id, $upload['ext'], $hash), $upload['raw']);
        } catch (\Throwable $e) {
            Db::run('DELETE FROM reactions WHERE id = ?', [$id]);
            error_log('[Reaction] файл не записан: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Не удалось сохранить файл реакции. Попробуйте ещё раз.'];
        }

        ContentVersion::bump();
        return ['ok' => true, 'id' => $id];
    }

    /**
     * Правка полей (title/is_public/is_visible/position) и опциональная замена
     * файла. Новый файл пишется ДО транзакции, но в СВОЁ имя (в имени — хэш
     * байтов), поэтому живой файл не перезаписывается никогда: при откате
     * остаются прежние байты и прежняя строка, а новый файл убирается как
     * сирота. Прежний порядок (перезапись {id}.{ext} до коммита) при откате
     * оставлял новые байты со старой строкой — размер и картинка расходились
     * навсегда, а старый адрес ?v= закреплял чужие байты в кэше на год.
     * Повторная загрузка тех же байтов даёт то же имя: перезапись безвредна.
     * Старый файл удаляется после коммита; темы, где реакция стоит, бампятся.
     */
    public static function update(int $id, array $fields, ?array $upload = null): array
    {
        $r = Reaction::find($id);
        if ($r === null) return ['ok' => false, 'error' => 'Реакция не найдена.'];

        $oldRel = Reaction::rel($id, $r['ext'], $r['hash']);
        $newRel = $oldRel;
        $hash = null;
        if ($upload !== null) {
            $hash = hash('sha256', (string)$upload['raw']);
            $newRel = Reaction::rel($id, $upload['ext'], $hash);
            try {
                Files::put($newRel, $upload['raw']);
            } catch (\Throwable $e) {
                error_log('[Reaction] файл не записан: ' . $e->getMessage());
                return ['ok' => false, 'error' => 'Не удалось сохранить файл реакции. Попробуйте ещё раз.'];
            }
        }

        $set = ['updated_at' => time()];
        foreach (['title', 'position'] as $k) {
            if (array_key_exists($k, $fields)) $set[$k] = $fields[$k];
        }
        foreach (['is_public', 'is_visible'] as $k) {
            if (array_key_exists($k, $fields)) $set[$k] = !empty($fields[$k]) ? 1 : 0;
        }
        if ($upload !== null) {
            $set['ext'] = $upload['ext'];
            $set['size'] = $upload['size'];
            $set['width'] = $upload['width'];
            $set['height'] = $upload['height'];
            $set['hash'] = $hash;
        }

        $topics = Reaction::topicsUsing($id);
        $ownerId = (int)$r['owner_id'];
        $addBytes = $upload !== null ? (int)$upload['size'] : 0;
        $error = null;
        try {
            $error = Db::tx(static function () use ($id, $set, $topics, $ownerId, $addBytes, $upload): ?string {
                if ($upload !== null) {
                    $quotaError = self::quotaError($ownerId, $addBytes, $id);
                    if ($quotaError !== null) return $quotaError;
                }
                $parts = [];
                $params = [];
                foreach ($set as $col => $value) {
                    $parts[] = $col . ' = ?';
                    $params[] = $value;
                }
                $params[] = $id;
                Db::run('UPDATE reactions SET ' . implode(', ', $parts) . ' WHERE id = ?', $params);
                foreach ($topics as $t) Reaction::bumpTopic($t);
                ContentVersion::bump();
                return null;
            });
        } catch (\Throwable $e) {
            // Строка не обновилась, прежние байты целы: писали в новое имя.
            // Новый файл убираем сразу — сиротой с живым id он ждал бы уборки.
            if ($newRel !== $oldRel) {
                try { Files::deleteFile($newRel); } catch (\Throwable $ignore) {}
            }
            error_log('[Reaction] правка не сохранена: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Не удалось сохранить изменения реакции. Попробуйте ещё раз.'];
        }

        if ($error !== null) {
            // Отказ правил (квота): строка не изменилась, новый файл — сирота.
            if ($newRel !== $oldRel) {
                try { Files::deleteFile($newRel); } catch (\Throwable $ignore) {}
            }
            return ['ok' => false, 'error' => $error];
        }

        if ($newRel !== $oldRel) {
            // Правка закоммичена: сбой уборки старого файла — не ошибка запроса.
            try {
                Files::deleteFile($oldRel);
            } catch (\Throwable $e) {
                error_log('[Reaction] старый файл не удалён: ' . $e->getMessage());
            }
        }
        return ['ok' => true];
    }

    /** Тумблер «показывать в доступных»: стоящие отметки не затрагивает. */
    public static function setVisible(int $id, bool $visible): bool
    {
        $n = Db::run('UPDATE reactions SET is_visible = ?, updated_at = ? WHERE id = ?', [$visible ? 1 : 0, time(), $id]);
        if ($n > 0) ContentVersion::bump();
        return $n > 0;
    }

    /**
     * Удаление реакции: отметки снимаются FK-каскадом в той же транзакции,
     * затронутые темы бампятся; файл удаляется после коммита.
     * @return array{ok: bool, removed: int}
     */
    public static function delete(int $id): array
    {
        $r = Reaction::find($id);
        if ($r === null) return ['ok' => false, 'removed' => 0];

        $removed = Reaction::usageCount($id);
        $topics = Reaction::topicsUsing($id);
        Db::tx(static function () use ($id, $topics): void {
            Db::run('DELETE FROM reactions WHERE id = ?', [$id]);
            foreach ($topics as $t) Reaction::bumpTopic($t);
            ContentVersion::bump();
        });
        // Строка уже удалена: сбой файловой части не должен превращаться в 500
        // (отметки сняты каскадом). Файл-сирота с мёртвым id уйдёт в gcFiles().
        try {
            Files::deleteFile(Reaction::rel($id, $r['ext'], $r['hash']));
        } catch (\Throwable $e) {
            error_log('[Reaction] файл не удалён (уберёт gcFiles): ' . $e->getMessage());
        }
        return ['ok' => true, 'removed' => $removed];
    }
}