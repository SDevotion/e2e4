<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Auth;
use App\Core\ContentVersion;
use App\Core\Db;

/**
 * Опросы в таблицах polls / poll_votes / poll_snapshots (этап 3D).
 * Один опрос на тему, привязан к её первому сообщению.
 *
 * Файлы polls/topic_{id}.json, polls/votes_{id}.json и каталоги
 * revisions/poll_{id}/ больше не создаются и не читаются. Счётчики остаются
 * денормализованными в строке опроса (counts/voters), поэтому страница темы
 * показывает результаты без чтения карты голосов — как Stats для ленты.
 *
 * Правка (вопрос/варианты/тип/срок) сбрасывает все голоса: старые отметки могли
 * относиться к другим вариантам. Удаление темы удаляет и опрос. Перед сбросом
 * и удалением голоса снапшотятся в poll_snapshots (вне корзины, не вычищает GC,
 * попадают в бэкап снапшотом БД).
 *
 * allow_revoke — «можно снять свой голос»: участник может удалить голос
 * (и проголосовать заново). Если выключено — голос окончательный. Совместимость
 * со старым полем allow_change сохранена в импортёре установщика.
 *
 * Атомарность: определение и голоса меняются в одной транзакции (BEGIN
 * IMMEDIATE), файловый мьютекс polls/topic_{id}.json больше не нужен.
 * Инвалидация: создание/правка/удаление бампают ContentVersion и ревизию
 * poll:{id}; голоса — только ревизию poll:{id} (страница темы обновляется
 * сразу, а гостевой кэш главной не сбрасывается на каждый голос).
 *
 * v6 (perf): список определений на страницу (primeForTopics) — лента узнаёт
 * одним запросом, у каких тем есть опрос, вместо запроса на каждую карточку;
 * значок в меню сообщения (exists) на странице темы тоже перестаёт ходить в
 * БД по 15 раз. Снапшот ЖИВЁТ ТОЛЬКО внутри запроса и сбрасывается на любой
 * записи опроса. find() остаётся всегда свежим: определение правят и в обход
 * модели (импортёр), а тесты это проверяют. Персональные поля панели
 * (мой голос, права) не кэшируются между запросами.
 *
 * v6.6 (perf): «мой голос» ленты греется пакетно (primeVotesForTopics) — один
 * IN-запрос на страницу вместо запроса на каждую тему с опросом. Снапшот
 * голосов per-request, ключён пользователем, сбрасывается любой записью опроса
 * вместе с определениями. Запись (vote/revoke) по-прежнему читает prev свежим
 * запросом внутри транзакции: дельты счётчиков считаются от актуального голоса.
 *
 * Архивная сторона (этап E.4) вынесена в PollSnapshots: снапшот голосов
 * перед сбросом/удалением и retention. Вызов идёт из replace/forget внутри
 * их транзакции; публичный API прежний — MAX_SNAPSHOTS остался ссылкой.
 *
 * Рабочие лимиты (включение, число вариантов, длина вопроса/вариантов,
 * список длительностей) читаются из Settings::polls() — админка → Форум →
 * Опросы. Константы ниже сохранены как прежние дефолты и fallback подписей:
 * существующие опросы не переписываются при сужении лимитов, а их длительности
 * остаются читаемыми через durationLabel(). Выключение опросов блокирует
 * создание и правку определений; голосование в существующих опросах живёт
 * до своего срока, удаление доступно всегда.
 */
final class Poll
{
    /** Прежние дефолты; рабочие значения — Settings::polls(). */
    public const MIN_OPTIONS  = 2;
    public const MAX_OPTIONS  = 10;
    public const MAX_QUESTION = 200;
    public const MAX_OPTION   = 120;

    /** Не более стольки снапшотов голосов на тему — см. PollSnapshots. */
    public const MAX_SNAPSHOTS = PollSnapshots::MAX_SNAPSHOTS;

    /** Прежний список длительностей (fallback подписей и дефолт настроек). */
    public const DURATIONS = [
        0     => 'Бессрочно',
        60    => '1 час',
        360   => '6 часов',
        720   => '12 часов',
        1440  => '1 день',
        10080 => '7 дней',
    ];

    private const ENCODING_ERROR = 'Опрос содержит недопустимые символы: ожидается корректный UTF-8 без управляющих символов.';

    /** @var array<int, array|null> topicId => определение опроса (на запрос); null — опроса нет */
    private static array $defs = [];

    /**
     * @var array<int, array<int, array<int,int>>> userId => topicId => отметки
     * пользователя (на запрос). [] — голоса нет (тоже запоминается, чтобы
     * панель не ходила в БД повторно). ТОЛЬКО читающий путь панели; vote()/
     * revoke() читают прежний голос свежим запросом внутри транзакции.
     */
    private static array $votes = [];

    /** @return array<string, mixed> */
    private static function hydrate(array $r): array
    {
        $options = json_decode((string)$r['options'], true);
        $counts  = json_decode((string)$r['counts'], true);

        return [
            'topic_id'     => (int)$r['topic_id'],
            'author_id'    => (int)$r['author_id'],
            'question'     => (string)$r['question'],
            'options'      => is_array($options) ? $options : [],
            'multiple'     => !empty($r['multiple']),
            'max_choices'  => (int)$r['max_choices'],
            'allow_revoke' => !empty($r['allow_revoke']),
            'duration'     => (int)$r['duration'],
            'created_at'   => (int)$r['created_at'],
            'updated_at'   => (int)$r['updated_at'],
            'ends_at'      => (int)$r['ends_at'],
            'counts'       => is_array($counts) ? $counts : [],
            'voters'       => (int)$r['voters'],
        ];
    }

    /** Всегда свежее чтение определения (импортёр и тесты пишут в обход модели). */
    public static function find(int $topicId): ?array
    {
        $row = Db::row('SELECT * FROM polls WHERE topic_id = ?', [$topicId]);
        return $row === null ? null : self::hydrate($row);
    }

    /**
     * Прогрев определений для списка тем одним запросом (лента).
     * Отсутствующие опросы тоже запоминаются — панель карточки не ходит в БД.
     * @param array<int,int> $topicIds
     */
    public static function primeForTopics(array $topicIds): void
    {
        $ids = [];
        foreach ($topicIds as $topicId) {
            $topicId = (int)$topicId;
            if ($topicId > 0 && !array_key_exists($topicId, self::$defs)) $ids[$topicId] = true;
        }
        if ($ids === []) return;

        $ids  = array_keys($ids);
        $in   = implode(',', array_fill(0, count($ids), '?'));
        $seen = [];
        foreach (Db::rows('SELECT * FROM polls WHERE topic_id IN (' . $in . ')', $ids) as $r) {
            $poll = self::hydrate($r);
            self::$defs[(int)$poll['topic_id']] = $poll;
            $seen[(int)$poll['topic_id']] = true;
        }
        foreach ($ids as $topicId) {
            if (!isset($seen[$topicId])) self::$defs[$topicId] = null;
        }
    }

    /**
     * Прогрев «моего голоса» для списка тем одним запросом (лента вошедшего).
     * Раньше панель каждой темы с опросом делала точечный SELECT poll_votes —
     * до 15 запросов на страницу; теперь один IN-запрос по PK (topic_id, user_id).
     * Отсутствие голоса тоже запоминается ([]), чтобы панель не переспрашивала.
     * Гость (userId <= 0) — no-op: панель ему голос не читает вовсе.
     * Снапшот живёт только внутри запроса и сбрасывается любой записью опроса
     * (forgetDefs) — как снапшот определений.
     * @param array<int,int> $topicIds
     */
    public static function primeVotesForTopics(array $topicIds, int $userId): void
    {
        if ($userId <= 0) return;

        $ids = [];
        foreach ($topicIds as $topicId) {
            $topicId = (int)$topicId;
            if ($topicId > 0 && !array_key_exists($topicId, self::$votes[$userId] ?? [])) $ids[$topicId] = true;
        }
        if ($ids === []) return;

        $ids = array_keys($ids);
        $in  = implode(',', array_fill(0, count($ids), '?'));
        $seen = [];
        foreach (Db::rows(
            'SELECT topic_id, options FROM poll_votes WHERE user_id = ? AND topic_id IN (' . $in . ')',
            array_merge([$userId], $ids)
        ) as $r) {
            $tid = (int)$r['topic_id'];
            $opt = json_decode((string)$r['options'], true);
            $opt = array_values(array_map('intval', is_array($opt) ? $opt : []));
            sort($opt);
            self::$votes[$userId][$tid] = $opt;
            $seen[$tid] = true;
        }
        foreach ($ids as $tid) {
            if (!isset($seen[$tid])) self::$votes[$userId][$tid] = [];
        }
    }

    /** Определение из снапшота запроса; иначе — точечное чтение с прогревом. */
    private static function definition(int $topicId): ?array
    {
        if ($topicId <= 0) return null;
        if (array_key_exists($topicId, self::$defs)) return self::$defs[$topicId];

        return self::$defs[$topicId] = self::find($topicId);
    }

    /**
     * Сброс снапшотов определений и «моих голосов»: вызывается на любой записи
     * опроса (create/replace/forget/vote/revoke). Голоса обязаны сбрасываться
     * вместе с определениями: счётчики и отметка пользователя меняются одной
     * транзакцией, панель после записи должна читать свежее.
     */
    private static function forgetDefs(): void
    {
        self::$defs = [];
        self::$votes = [];
    }

    /** Есть ли у темы опрос (для значка в ленте и меню сообщения). */
    public static function exists(int $topicId): bool
    {
        return self::definition($topicId) !== null;
    }

    /** @return array<int, array> userId => [optionId, ...] */
    public static function votes(int $topicId): array
    {
        $out = [];
        foreach (Db::rows('SELECT user_id, options FROM poll_votes WHERE topic_id = ? ORDER BY user_id', [$topicId]) as $row) {
            $ids = json_decode((string)$row['options'], true);
            $out[(int)$row['user_id']] = is_array($ids) ? array_values(array_map('intval', $ids)) : [];
        }
        return $out;
    }

    /** Идёт ли голосование (бессрочный опрос не заканчивается). */
    public static function isOpen(array $poll, ?int $now = null): bool
    {
        $ends = (int)($poll['ends_at'] ?? 0);
        return $ends === 0 || $ends > ($now ?? time());
    }

    /** Включены ли опросы (админка → Форум → Опросы). */
    public static function enabled(): bool
    {
        return Settings::polls()['enabled'];
    }

    /**
     * Длительности из настроек: минуты => подпись. Список всегда непустой
     * (Settings::normalizeDurations откатывает пустой список к пресетам).
     * @return array<int, string>
     */
    public static function durations(): array
    {
        $out = [];
        foreach (Settings::polls()['durations'] as $minutes) {
            $out[$minutes] = self::durationLabel($minutes);
        }
        return $out;
    }

    /**
     * Можно ли добавить опрос в существующую тему: право создания плюс
     * либо своя тема, либо уровень «все» в праве редактирования опросов.
     * Выключенные опросы блокируют добавление независимо от прав.
     */
    public static function canAttach(array $topic): bool
    {
        if (!self::enabled()) return false;
        if (!can('poll.create')) return false;
        if (auth_id() > 0 && auth_id() === (int)$topic['author_id']) return true;

        // can_for(..., 0) истинно только для уровня «все»: «свои» требует владельца
        return can_for('poll.edit', 0);
    }

    /**
     * Приведение данных формы к определению опроса.
     * Работает для создания (composer и страница нового опроса) и для правки:
     * имена полей одни и те же. Лимиты — из Settings::polls(); при выключенных
     * опросах возвращает ошибку (fail-closed для всех путей создания).
     *
     * @return array{data: array, errors: string[]}
     */
    public static function normalize(array $input): array
    {
        $errors = [];
        $s = Settings::polls();

        if (empty($s['enabled'])) $errors[] = 'Опросы отключены администратором.';

        $question = self::text($input['question'] ?? null);
        if ($question === null) { $errors[] = self::ENCODING_ERROR; $question = ''; }
        $questionLength = mb_strlen($question);
        if ($questionLength < $s['question_min_length'] || $questionLength > $s['question_max_length']) {
            $errors[] = 'Вопрос опроса: от ' . $s['question_min_length'] . ' до ' . $s['question_max_length'] . ' символов.';
        }

        $raw = is_array($input['options'] ?? null) ? array_values($input['options']) : [];
        $texts = [];
        foreach ($raw as $value) {
            $text = self::text($value);
            if ($text === null) { $errors[] = self::ENCODING_ERROR; continue; }
            if ($text === '') continue;
            $length = mb_strlen($text);
            if ($length < $s['option_min_length']) {
                $errors[] = 'Вариант ответа: от ' . $s['option_min_length'] . ' до ' . $s['option_max_length'] . ' символов.';
                continue;
            }
            if ($length > $s['option_max_length']) {
                $errors[] = 'Вариант ответа: не длиннее ' . $s['option_max_length'] . ' символов.';
                continue;
            }
            $texts[] = $text;
        }
        $texts = array_values(array_unique($texts));

        if (count($texts) < $s['min_options']) {
            $errors[] = 'Нужно минимум ' . $s['min_options'] . ' '
                . self::plural($s['min_options'], 'вариант', 'варианта', 'вариантов') . ' ответа.';
        }
        if (count($texts) > $s['max_options']) {
            $errors[] = 'Максимум ' . $s['max_options'] . ' '
                . self::plural($s['max_options'], 'вариант', 'варианта', 'вариантов') . ' ответа.';
            $texts = array_slice($texts, 0, $s['max_options']);
        }

        $options = [];
        foreach ($texts as $i => $text) $options[] = ['id' => $i + 1, 'text' => $text];

        $multiple   = (string)($input['type'] ?? 'single') === 'multiple';
        $maxChoices = $multiple ? (int)($input['max_choices'] ?? 2) : 1;
        // Выбирать можно не больше вариантов, чем реально добавлено в опрос
        $maxChoices = max(1, min($maxChoices, max(1, count($options)), $s['max_options']));

        $duration = (int)($input['duration'] ?? 0);
        $allowed  = self::durations();
        if (!isset($allowed[$duration])) $duration = array_key_first($allowed) ?? 0;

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

        Db::tx(static function () use ($poll): void {
            Db::run(
                'INSERT INTO polls(topic_id, author_id, question, options, multiple, max_choices,
                        allow_revoke, duration, created_at, updated_at, ends_at, counts, voters)
                 VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                 ON CONFLICT(topic_id) DO UPDATE SET
                    author_id = excluded.author_id, question = excluded.question, options = excluded.options,
                    multiple = excluded.multiple, max_choices = excluded.max_choices,
                    allow_revoke = excluded.allow_revoke, duration = excluded.duration,
                    created_at = excluded.created_at, updated_at = excluded.updated_at,
                    ends_at = excluded.ends_at, counts = excluded.counts, voters = excluded.voters',
                [
                    (int)$poll['topic_id'], (int)$poll['author_id'], (string)$poll['question'],
                    json_encode($poll['options'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    $poll['multiple'] ? 1 : 0, (int)$poll['max_choices'], $poll['allow_revoke'] ? 1 : 0,
                    (int)$poll['duration'], (int)$poll['created_at'], (int)$poll['updated_at'],
                    (int)$poll['ends_at'], '{}', 0,
                ]
            );
            // Определение новое — прежние отметки к нему не относятся.
            Db::run('DELETE FROM poll_votes WHERE topic_id = ?', [(int)$poll['topic_id']]);
            Db::bumpVersion('poll:' . (int)$poll['topic_id']);
            ContentVersion::bump();
        });

        self::forgetDefs();
        return $poll;
    }

    /**
     * Правка определения. Все голоса сбрасываются, срок отсчитывается заново.
     * Перед сбросом голоса снапшотятся. Возвращает новое определение или null.
     */
    public static function replace(int $topicId, array $data): ?array
    {
        $result = Db::tx(static function () use ($topicId, $data): ?array {
            $poll = self::find($topicId);
            if ($poll === null) return null;

            PollSnapshots::snapshot($topicId, 'edit');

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

            Db::run(
                'UPDATE polls SET question = ?, options = ?, multiple = ?, max_choices = ?, allow_revoke = ?,
                        duration = ?, updated_at = ?, ends_at = ?, counts = ?, voters = ?
                  WHERE topic_id = ?',
                [
                    (string)$poll['question'],
                    json_encode($poll['options'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    $poll['multiple'] ? 1 : 0, (int)$poll['max_choices'], $poll['allow_revoke'] ? 1 : 0,
                    (int)$poll['duration'], $now, (int)$poll['ends_at'], '{}', 0, $topicId,
                ]
            );
            Db::run('DELETE FROM poll_votes WHERE topic_id = ?', [$topicId]);
            Db::bumpVersion('poll:' . $topicId);
            ContentVersion::bump();

            return $poll;
        });

        self::forgetDefs();
        return $result;
    }

    /** Удаление опроса (и голосов). Используется и каскадом при удалении темы. */
    public static function forget(int $topicId): bool
    {
        $deleted = Db::tx(static function () use ($topicId): bool {
            PollSnapshots::snapshot($topicId, 'delete');
            Db::run('DELETE FROM poll_votes WHERE topic_id = ?', [$topicId]);
            $deleted = Db::run('DELETE FROM polls WHERE topic_id = ?', [$topicId]) > 0;
            if ($deleted) {
                Db::bumpVersion('poll:' . $topicId);
                ContentVersion::bump();
            }
            return $deleted;
        });

        self::forgetDefs();
        return $deleted;
    }

    /**
     * Голосование. Повторный голос заменяет прежний, если снятие голоса разрешено.
     * @return array{ok: bool, error?: string}
     */
    public static function vote(int $topicId, int $userId, array $optionIds): array
    {
        if ($userId <= 0) return ['ok' => false, 'error' => 'Войдите, чтобы проголосовать.'];

        $result = Db::tx(static function () use ($topicId, $userId, $optionIds): array {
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

            Db::run(
                'INSERT INTO poll_votes(topic_id, user_id, options, created_at) VALUES(?, ?, ?, ?)
                 ON CONFLICT(topic_id, user_id) DO UPDATE SET options = excluded.options, created_at = excluded.created_at',
                [$topicId, $userId, json_encode($ids), time()]
            );
            self::applyCounts($topicId, $prev, $ids);
            Db::bumpVersion('poll:' . $topicId);

            return ['ok' => true];
        });

        // Счётчики в снапшоте определений не должны пережить голос.
        self::forgetDefs();
        return $result;
    }

    /**
     * Снятие своего голоса. Разрешено настройкой опроса «можно снять голос».
     * @return array{ok: bool, error?: string}
     */
    public static function revoke(int $topicId, int $userId): array
    {
        if ($userId <= 0) return ['ok' => false, 'error' => 'Войдите, чтобы участвовать в опросе.'];

        $result = Db::tx(static function () use ($topicId, $userId): array {
            $poll = self::find($topicId);
            if ($poll === null) return ['ok' => false, 'error' => 'Опрос не найден.'];
            if (!self::isOpen($poll)) return ['ok' => false, 'error' => 'Опрос завершён — голосование закрыто.'];
            if (empty($poll['allow_revoke'])) return ['ok' => false, 'error' => 'Снимать голос в этом опросе нельзя.'];

            $prev = self::userVote($topicId, $userId);
            if ($prev === []) return ['ok' => false, 'error' => 'Вы ещё не голосовали.'];

            Db::run('DELETE FROM poll_votes WHERE topic_id = ? AND user_id = ?', [$topicId, $userId]);
            self::applyCounts($topicId, $prev, []);
            Db::bumpVersion('poll:' . $topicId);

            return ['ok' => true];
        });

        self::forgetDefs();
        return $result;
    }

    /**
     * Данные для шаблона partials/poll/panel: результаты, мой голос, права.
     * null — у темы нет опроса. Определение берётся из снапшота запроса
     * (лента греет его пакетно), мой голос и права — всегда индивидуально.
     * При выключенных опросах правка скрывается, голосование продолжается.
     */
    public static function panel(int $topicId, array $topic): ?array
    {
        $poll = self::definition($topicId);
        if ($poll === null) return null;

        $userId = Auth::id();
        $my     = $userId > 0 ? self::panelVote($topicId, $userId) : [];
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
            'can_edit'   => self::enabled() && can_for('poll.edit', (int)$poll['author_id']),
            'can_delete' => can_for('poll.delete', (int)$poll['author_id']),
        ];
    }

    /**
     * Подпись длительности (для логов и шаблонов). Пресеты дают прежние
     * подписи; произвольные минуты из настроек и старых опросов — тоже.
     */
    public static function durationLabel(int $minutes): string
    {
        if (isset(self::DURATIONS[$minutes])) return self::DURATIONS[$minutes];
        if ($minutes <= 0) return 'Бессрочно';
        if ($minutes % 1440 === 0) {
            $days = intdiv($minutes, 1440);
            return $days . ' ' . self::plural($days, 'день', 'дня', 'дней');
        }
        if ($minutes % 60 === 0) {
            $hours = intdiv($minutes, 60);
            return $hours . ' ' . self::plural($hours, 'час', 'часа', 'часов');
        }
        return $minutes . ' ' . self::plural($minutes, 'минута', 'минуты', 'минут');
    }

    /** Строка для лога: «3 вариантов, один вариант, бессрочно, снятие голоса: да». */
    public static function describe(array $poll): string
    {
        $type = empty($poll['multiple'])
            ? 'один вариант'
            : 'до ' . (int)$poll['max_choices'] . ' вариантов';

        return count((array)$poll['options']) . ' вариантов, ' . $type . ', '
            . mb_strtolower(self::durationLabel((int)$poll['duration'])) . ', '
            . 'снятие голоса: ' . (empty($poll['allow_revoke']) ? 'нет' : 'да');
    }

    /**
     * «Мой голос» для панели: снапшот запроса (прогретый пакетно лентой),
     * иначе точечное чтение с мемоизацией. Только читающий путь.
     */
    private static function panelVote(int $topicId, int $userId): array
    {
        if (array_key_exists($topicId, self::$votes[$userId] ?? [])) {
            return self::$votes[$userId][$topicId];
        }
        return self::$votes[$userId][$topicId] = self::userVote($topicId, $userId);
    }

    /**
     * Отметки пользователя, отсортированные по возрастанию. ВСЕГДА свежее
     * чтение: vote()/revoke() берут отсюда prev внутри BEGIN IMMEDIATE —
     * applyCounts считает дельты от него, кэш здесь дал бы дрейф счётчиков
     * при параллельном голосовании из другой вкладки/процесса.
     */
    private static function userVote(int $topicId, int $userId): array
    {
        $raw = Db::scalar('SELECT options FROM poll_votes WHERE topic_id = ? AND user_id = ?', [$topicId, $userId]);
        if ($raw === null) return [];
        $ids = json_decode((string)$raw, true);
        $ids = array_map('intval', is_array($ids) ? $ids : []);
        sort($ids);
        return $ids;
    }

    /** Сдвиг счётчиков: снять прежние отметки, добавить новые (в той же tx). */
    private static function applyCounts(int $topicId, array $prev, array $ids): void
    {
        $row = Db::row('SELECT counts, voters FROM polls WHERE topic_id = ?', [$topicId]);
        if ($row === null) return;

        $counts = json_decode((string)$row['counts'], true);
        if (!is_array($counts)) $counts = [];
        foreach ($prev as $id) $counts[$id] = max(0, (int)($counts[$id] ?? 0) - 1);
        foreach ($ids as $id)  $counts[$id] = (int)($counts[$id] ?? 0) + 1;

        $voters = max(0, (int)$row['voters'] + ($prev === [] ? 1 : 0) - ($ids === [] ? 1 : 0));

        Db::run('UPDATE polls SET counts = ?, voters = ? WHERE topic_id = ?', [
            json_encode($counts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $voters, $topicId,
        ]);
    }

    /** Русская форма множественного числа: 1 вариант, 2 варианта, 5 вариантов. */
    private static function plural(int $n, string $one, string $few, string $many): string
    {
        $n = abs($n) % 100;
        $d = $n % 10;
        if ($n > 10 && $n < 20) return $many;
        if ($d > 1 && $d < 5) return $few;
        if ($d === 1) return $one;
        return $many;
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