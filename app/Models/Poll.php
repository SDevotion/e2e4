<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Auth;
use App\Core\ContentVersion;
use App\Core\FileDB;

/**
 * Опросы: один опрос на тему, привязан к её первому сообщению.
 *
 * Хранилище:
 *  - polls/topic_{id}.json — определение опроса + счётчики голосов;
 *  - polls/votes_{id}.json — карта userId => [optionId, ...].
 * Счётчики лежат в определении, поэтому страница темы показывает результаты
 * без чтения карты голосов (как Stats для ленты).
 *
 * Правка (вопрос/варианты/тип/срок) сбрасывает все голоса: старые отметки
 * могли относиться к другим вариантам. Удаление темы удаляет и опрос.
 * Перед сбросом/удалением голоса снапшотятся в revisions/poll_{id}/ (шаг 4).
 *
 * allow_revoke — «можно снять свой голос»: участник может удалить голос
 * (и проголосовать заново). Если выключено — голос окончательный.
 * Совместимость: в старых записях поле называлось allow_change.
 *
 * Порядок блокировок: polls/topic_{id}.json → polls/votes_{id}.json.
 * Инвалидация гостевого кэша: создание/правка/удаление бампают ContentVersion,
 * голоса — нет (как просмотры: иначе кэш не попадал бы никогда).
 */
final class Poll
{
    public const MIN_OPTIONS  = 2;
    public const MAX_OPTIONS  = 10;
    public const MAX_QUESTION = 200;
    public const MAX_OPTION   = 120;

    /** Длительность в минутах => подпись. 0 — бессрочно (по умолчанию). */
    public const DURATIONS = [
        0     => 'Бессрочно',
        60    => '1 час',
        360   => '6 часов',
        720   => '12 часов',
        1440  => '1 день',
        10080 => '7 дней',
    ];

    private const ENCODING_ERROR = 'Опрос содержит недопустимые символы: ожидается корректный UTF-8 без управляющих символов.';

    private static function file(int $topicId): string { return 'polls/topic_' . $topicId; }
    private static function votesFile(int $topicId): string { return 'polls/votes_' . $topicId; }

    public static function find(int $topicId): ?array
    {
        $data = FileDB::jsonRead(self::file($topicId));
        if ($data === []) return null;

        // Совместимость: «можно менять голос» → «можно снять голос»
        if (!array_key_exists('allow_revoke', $data)) {
            $data['allow_revoke'] = !empty($data['allow_change']);
        }

        return $data;
    }

    /** Есть ли у темы опрос (для значка в ленте). */
    public static function exists(int $topicId): bool
    {
        return FileDB::jsonRead(self::file($topicId)) !== [];
    }

    /** @return array<int, array> userId => [optionId, ...] */
    public static function votes(int $topicId): array
    {
        return FileDB::jsonRead(self::votesFile($topicId));
    }

    /** Идёт ли голосование (бессрочный опрос не заканчивается). */
    public static function isOpen(array $poll, ?int $now = null): bool
    {
        $ends = (int)($poll['ends_at'] ?? 0);
        return $ends === 0 || $ends > ($now ?? time());
    }

    /**
     * Можно ли добавить опрос в существующую тему: право создания плюс
     * либо своя тема, либо уровень «все» в праве редактирования опросов.
     */
    public static function canAttach(array $topic): bool
    {
        if (!can('poll.create')) return false;
        if (auth_id() > 0 && auth_id() === (int)$topic['author_id']) return true;

        // can_for(..., 0) истинно только для уровня «все»: «свои» требует владельца
        return can_for('poll.edit', 0);
    }

    /**
     * Приведение данных формы к определению опроса.
     * Работает для создания (composer и страница нового опроса) и для правки:
     * имена полей одни и те же.
     *
     * @return array{data: array, errors: string[]}
     */
    public static function normalize(array $input): array
    {
        $errors = [];

        $question = self::text($input['question'] ?? null);
        if ($question === null) { $errors[] = self::ENCODING_ERROR; $question = ''; }
        if (mb_strlen($question) < 3 || mb_strlen($question) > self::MAX_QUESTION) {
            $errors[] = 'Вопрос опроса: от 3 до ' . self::MAX_QUESTION . ' символов.';
        }

        $raw = is_array($input['options'] ?? null) ? array_values($input['options']) : [];
        $texts = [];
        foreach ($raw as $value) {
            $text = self::text($value);
            if ($text === null) { $errors[] = self::ENCODING_ERROR; continue; }
            if ($text === '') continue;
            if (mb_strlen($text) > self::MAX_OPTION) {
                $errors[] = 'Вариант ответа: не длиннее ' . self::MAX_OPTION . ' символов.';
                continue;
            }
            $texts[] = $text;
        }
        $texts = array_values(array_unique($texts));

        if (count($texts) < self::MIN_OPTIONS) $errors[] = 'Нужно минимум ' . self::MIN_OPTIONS . ' варианта ответа.';
        if (count($texts) > self::MAX_OPTIONS) {
            $errors[] = 'Максимум ' . self::MAX_OPTIONS . ' вариантов ответа.';
            $texts = array_slice($texts, 0, self::MAX_OPTIONS);
        }

        $options = [];
        foreach ($texts as $i => $text) $options[] = ['id' => $i + 1, 'text' => $text];

        $multiple   = (string)($input['type'] ?? 'single') === 'multiple';
        $maxChoices = $multiple ? (int)($input['max_choices'] ?? 2) : 1;
        // Выбирать можно не больше вариантов, чем реально добавлено в опрос
        $maxChoices = max(1, min($maxChoices, max(1, count($options)), self::MAX_OPTIONS));

        $duration = (int)($input['duration'] ?? 0);
        if (!isset(self::DURATIONS[$duration])) $duration = 0;

        return [
            'data' => [
                'question'     => $question,
                'options'      => $options,
                'multiple'     => $multiple,
                'max_choices'  => $maxChoices,
                'allow_revoke' => ($input['allow_revoke'] ?? '') === '1',
                'duration'     => $duration,
            ],
            'errors' => array_values(array_unique($errors)),
        ];
    }

    /** Создание опроса для темы (сразу после публикации темы или из меню сообщения). */
    public static function create(int $topicId, int $authorId, array $data): array
    {
        return FileDB::withLock(self::file($topicId) . '.json', function () use ($topicId, $authorId, $data): array {
            $now  = time();
            $poll = [
                'topic_id'     => $topicId,
                'author_id'    => $authorId,
                'question'     => (string)$data['question'],
                'options'      => $data['options'],
                'multiple'     => !empty($data['multiple']),
                'max_choices'  => (int)$data['max_choices'],
                'allow_revoke' => !empty($data['allow_revoke']),
                'duration'     => (int)$data['duration'],
                'created_at'   => $now,
                'updated_at'   => $now,
                'ends_at'      => (int)$data['duration'] > 0 ? $now + (int)$data['duration'] * 60 : 0,
                'counts'       => [],
                'voters'       => 0,
            ];

            FileDB::mutate(self::file($topicId), static function (array &$stored) use ($poll): void {
                $stored = $poll;
            });
            ContentVersion::bump();

            return $poll;
        });
    }

    /**
     * Правка определения. Все голоса сбрасываются, срок отсчитывается заново.
     * Перед сбросом голоса снапшотятся. Возвращает новое определение или null.
     */
    public static function replace(int $topicId, array $data): ?array
    {
        return FileDB::withLock(self::file($topicId) . '.json', function () use ($topicId, $data): ?array {
            $poll = self::find($topicId);
            if ($poll === null) return null;

            self::snapshot($topicId, 'edit');

            $now = time();
            $poll['question']     = (string)$data['question'];
            $poll['options']      = $data['options'];
            $poll['multiple']     = !empty($data['multiple']);
            $poll['max_choices']  = (int)$data['max_choices'];
            $poll['allow_revoke'] = !empty($data['allow_revoke']);
            $poll['duration']     = (int)$data['duration'];
            $poll['updated_at']   = $now;
            $poll['ends_at']      = (int)$data['duration'] > 0 ? $now + (int)$data['duration'] * 60 : 0;
            $poll['counts']       = [];
            $poll['voters']       = 0;
            unset($poll['allow_change']); // legacy-ключ больше не нужен

            FileDB::mutate(self::file($topicId), static function (array &$stored) use ($poll): void {
                $stored = $poll;
            });
            FileDB::jsonDelete(self::votesFile($topicId));
            ContentVersion::bump();

            return $poll;
        });
    }

    /** Удаление опроса (и голосов). Используется и каскадом при удалении темы. */
    public static function forget(int $topicId): bool
    {
        return FileDB::withLock(self::file($topicId) . '.json', function () use ($topicId): bool {
            self::snapshot($topicId, 'delete');
            FileDB::jsonDelete(self::votesFile($topicId));
            $deleted = FileDB::jsonDelete(self::file($topicId));
            if ($deleted) ContentVersion::bump();
            return $deleted;
        });
    }

    /**
     * Голосование. Повторный голос заменяет прежний, если снятие голоса разрешено.
     * @return array{ok: bool, error?: string}
     */
    public static function vote(int $topicId, int $userId, array $optionIds): array
    {
        if ($userId <= 0) return ['ok' => false, 'error' => 'Войдите, чтобы проголосовать.'];

        return FileDB::withLock(self::file($topicId) . '.json', function () use ($topicId, $userId, $optionIds): array {
            $poll = self::find($topicId);
            if ($poll === null) return ['ok' => false, 'error' => 'Опрос не найден.'];
            if (!self::isOpen($poll)) return ['ok' => false, 'error' => 'Опрос завершён — голосование закрыто.'];

            $allowed = [];
            foreach ((array)$poll['options'] as $option) $allowed[] = (int)$option['id'];

            $ids = [];
            foreach ($optionIds as $value) {
                $id = (int)$value;
                if (!in_array($id, $allowed, true)) {
                    return ['ok' => false, 'error' => 'Неизвестный вариант ответа.'];
                }
                $ids[] = $id;
            }
            $ids = array_values(array_unique($ids));
            sort($ids);

            if ($ids === []) return ['ok' => false, 'error' => 'Выберите вариант ответа.'];

            $max = max(1, (int)$poll['max_choices']);
            if (count($ids) > $max) {
                return ['ok' => false, 'error' => 'Можно выбрать вариантов: не больше ' . $max . '.'];
            }
            if (empty($poll['multiple']) && count($ids) !== 1) {
                return ['ok' => false, 'error' => 'В этом опросе можно выбрать только один вариант.'];
            }

            $prev = self::userVote($topicId, $userId);

            if ($prev !== [] && empty($poll['allow_revoke'])) {
                return ['ok' => false, 'error' => 'Голос окончательный: изменить или снять его нельзя.'];
            }
            if ($prev === $ids) return ['ok' => true];

            FileDB::mutate(self::votesFile($topicId), static function (array &$stored) use ($userId, $ids): void {
                $stored[$userId] = $ids;
            });

            self::applyCounts($topicId, $prev, $ids);

            return ['ok' => true];
        });
    }

    /**
     * Снятие своего голоса. Разрешено настройкой опроса «можно снять голос».
     * @return array{ok: bool, error?: string}
     */
    public static function revoke(int $topicId, int $userId): array
    {
        if ($userId <= 0) return ['ok' => false, 'error' => 'Войдите, чтобы участвовать в опросе.'];

        return FileDB::withLock(self::file($topicId) . '.json', function () use ($topicId, $userId): array {
            $poll = self::find($topicId);
            if ($poll === null) return ['ok' => false, 'error' => 'Опрос не найден.'];
            if (!self::isOpen($poll)) return ['ok' => false, 'error' => 'Опрос завершён — голосование закрыто.'];
            if (empty($poll['allow_revoke'])) return ['ok' => false, 'error' => 'Снимать голос в этом опросе нельзя.'];

            $prev = self::userVote($topicId, $userId);
            if ($prev === []) return ['ok' => false, 'error' => 'Вы ещё не голосовали.'];

            FileDB::mutate(self::votesFile($topicId), static function (array &$stored) use ($userId): void {
                unset($stored[$userId]);
            });

            self::applyCounts($topicId, $prev, []);

            return ['ok' => true];
        });
    }

    /**
     * Данные для шаблона partials/poll/panel: результаты, мой голос, права.
     * null — у темы нет опроса.
     */
    public static function panel(int $topicId, array $topic): ?array
    {
        $poll = self::find($topicId);
        if ($poll === null) return null;

        $userId = Auth::id();
        $my     = $userId > 0 ? self::userVote($topicId, $userId) : [];
        $counts = (array)($poll['counts'] ?? []);
        $total  = array_sum(array_map('intval', $counts));

        $options = [];
        foreach ((array)$poll['options'] as $option) {
            $id    = (int)$option['id'];
            $votes = (int)($counts[$id] ?? 0);
            $options[] = [
                'id'      => $id,
                'text'    => (string)$option['text'],
                'votes'   => $votes,
                'percent' => $total > 0 ? (int)round($votes / $total * 100) : 0,
                'mine'    => in_array($id, $my, true),
            ];
        }

        $open    = self::isOpen($poll);
        $closed  = !empty($topic['is_closed']);
        $voted   = $my !== [];
        $revoke  = !empty($poll['allow_revoke']);
        $allowed = $userId > 0 && can('poll.vote');
        $active  = $open && !$closed && $allowed;

        return [
            'poll'       => $poll,
            'options'    => $options,
            'total'      => $total,
            'voters'     => (int)($poll['voters'] ?? 0),
            'my'         => $my,
            'voted'      => $voted,
            'open'       => $open,
            'ends_at'    => (int)($poll['ends_at'] ?? 0),
            'closed'     => $closed,
            'may_vote'   => $allowed,
            'can_vote'   => $active && (!$voted || $revoke),
            'can_revoke' => $active && $voted && $revoke,
            'can_edit'   => can_for('poll.edit', (int)$poll['author_id']),
            'can_delete' => can_for('poll.delete', (int)$poll['author_id']),
        ];
    }

    /** Подпись длительности (для логов и шаблонов). */
    public static function durationLabel(int $minutes): string
    {
        return self::DURATIONS[$minutes] ?? ($minutes . ' мин');
    }

    /** Строка для лога: «3 вариантов, один вариант, бессрочно, снятие голоса: да». */
    public static function describe(array $poll): string
    {
        $type = empty($poll['multiple'])
            ? 'один вариант'
            : 'до ' . (int)$poll['max_choices'] . ' вариантов';

        return count((array)$poll['options']) . ' вариантов, ' . $type
            . ', ' . mb_strtolower(self::durationLabel((int)$poll['duration']))
            . ', снятие голоса: ' . (empty($poll['allow_revoke']) ? 'нет' : 'да');
    }

    /** Отметки пользователя, отсортированные по возрастанию. */
    private static function userVote(int $topicId, int $userId): array
    {
        $ids = array_map('intval', (array)(self::votes($topicId)[$userId] ?? []));
        sort($ids);
        return $ids;
    }

    /** Сдвиг счётчиков: снять прежние отметки, добавить новые. */
    private static function applyCounts(int $topicId, array $prev, array $ids): void
    {
        FileDB::mutate(self::file($topicId), static function (array &$stored) use ($prev, $ids): void {
            $counts = (array)($stored['counts'] ?? []);
            foreach ($prev as $id) $counts[$id] = max(0, (int)($counts[$id] ?? 0) - 1);
            foreach ($ids as $id)  $counts[$id] = (int)($counts[$id] ?? 0) + 1;
            $stored['counts'] = $counts;
            $stored['voters'] = max(0, (int)($stored['voters'] ?? 0) + ($prev === [] ? 1 : 0) - ($ids === [] ? 1 : 0));
        });
    }

    /**
     * Снапшот голосов перед сбросом (replace) или удалением (forget):
     * revisions/poll_{id}/… — вне trash/, не вычищается GC, попадает в бэкап.
     * Пустые голоса не снапшотим. Сбой снапшота не роняет операцию.
     */
    private static function snapshot(int $topicId, string $reason): void
    {
        $poll = self::find($topicId);
        if ($poll === null) return;
        $votes = self::votes($topicId);
        if ($votes === []) return;

        $rel = 'revisions/poll_' . $topicId . '/' . self::stamp() . '_' . $reason . '.json';
        try {
            FileDB::putNew($rel, json_encode([
                'poll' => $poll, 'votes' => $votes, 'reason' => $reason, 'saved_at' => time(),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            self::pruneSnapshots($topicId);
        } catch (\Throwable $e) {
            error_log('[Poll] снапшот голосов не сохранён: ' . $e->getMessage());
        }
    }

    /** Сортируемая отметка времени (секунды + микросекунды). */
    private static function stamp(): string
    {
        $now = microtime(true);
        return date('Ymd_His', (int)$now) . sprintf('_%06d', (int)round(($now - floor($now)) * 1e6));
    }

    /** Не более 20 снапшотов на тему: имя начинается с отметки времени, sort = хронология. */
    private static function pruneSnapshots(int $topicId): void
    {
        $dir = STORAGE_PATH . '/revisions/poll_' . $topicId;
        $files = glob($dir . '/*.json') ?: [];
        if (count($files) <= 20) return;
        sort($files);
        foreach (array_slice($files, 0, count($files) - 20) as $old) {
            @unlink($old);
        }
    }

    /** Trim + проверка кодировки; null — недопустимые символы. */
    private static function text(mixed $value): ?string
    {
        if (!is_string($value)) return '';
        $value = trim($value);
        if ($value === '') return '';
        if (!mb_check_encoding($value, 'UTF-8') || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $value)) return null;
        return $value;
    }
}