<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Единый фасад блокировок процесса (flock).
 *
 * До этого в коде было три реализации захвата: реестр Files (пул + сайдкары),
 * самодельный flock в HttpCache::guard() и advisory-строки отдельной таблицы
 * с TTL. Здесь собраны все три: один реестр, одна политика ожидания, одно
 * правило порядка захвата.
 *
 * Что сохранено 1:1 от прежних реализаций:
 *  - путь замка задаёт Files::lockPathFor() (пул locks/{xx}.lock или сайдкар);
 *  - реентерабельность ключуется ПУТЁМ LOCK-ФАЙЛА, а не именем ресурса: два
 *    разных ресурса, попавшие в один слот пула, — это один захват, иначе
 *    вложенный вызов заблокировал бы сам себя;
 *  - Files: ожидание 5 с, пауза 10 мс, отказ — RuntimeException;
 *  - guard: отказ — null (деградация без замка); waitSec = 0 — честный try-lock.
 *
 * Порядок захвата (ранги) — иерархия владения, а не эвристика:
 *   http (0) → группа cron (3) → воркер (5) → запись планировщика (7)
 *   → сущность (10) → вспомогательный файл (15) → leaf-пул (20).
 * Фоновые ранги разнесены намеренно: runJob держит замок группы, а runQueue
 * под ним берёт замок воркера; publishOne под воркером берёт замок записи,
 * которая оборачивает создание темы/сообщения.
 *
 * v8: наблюдение стало ЗАПРЕТОМ в отладке. Пока реальные нарушения существовали,
 * сбор фактов был единственным безопасным режимом. Прогон показал ноль
 * нарушений в продакшн-коде — теперь строгий режим включается при APP_DEBUG
 * (тесты и разработка) и бросает LogicException ДО захвата, а на бое продолжает
 * только фиксировать факты. Так новый код с неверным порядком ломает тест,
 * а не тихо создаёт цикл ожидания. Переключатель — strictMode().
 *
 * Равные ранги внутри пула нарушением не считаются: коллизии пула безопасны по
 * правилу Files::isPooledLock (leaf-блокировки всегда внутренние), а совпадение
 * слота даёт реентерабельный вход, а не вложенность.
 *
 * Замки фоновых задач (jobFile) — ФИКСИРОВАННЫЙ набор файлов: cron_{job},
 * worker, sched_{id % 64}. Ядро освобождает их при падении процесса, поэтому
 * «протухшего занято» не бывает. Advisory-механизм удалён полностью (схема v24).
 */
final class Lock
{
    /** Таймаут Files::withLock (прежнее значение). */
    public const TIMEOUT_SEC = 5.0;
    /** Пауза поллинга Files::withLock (прежнее значение). */
    public const POLL_US = 10000;

    public const RANK_HTTP   = 0;
    public const RANK_GROUP  = 3;
    public const RANK_WORKER = 5;
    public const RANK_ITEM   = 7;
    public const RANK_ENTITY = 10;
    public const RANK_AUX    = 15;
    public const RANK_LEAF   = 20;

    /** Потолок уникальных сигнатур наблюдения на процесс. */
    private const MAX_VIOLATIONS = 50;

    /** @var array<string, array{fh: resource, depth: int, rank: int, label: string, at: float}> */
    private static array $held = [];

    /** @var array<string, array{kind: string, outer: string, inner: string, rank_outer: int, rank_inner: int, count: int}> */
    private static array $violations = [];

    /** Писать нарушения в error_log (по умолчанию только копим в памяти). */
    private static bool $log = false;

    /** null — режим по APP_DEBUG; true/false — явное переопределение. */
    private static ?bool $strict = null;

    /**
     * Мьютекс вокруг операции. Реентерабельный по lock-файлу.
     * Отказ по таймауту — RuntimeException (контракт Files сохранён).
     */
    public static function withLock(
        string $lockFile,
        callable $fn,
        float $timeoutSec = self::TIMEOUT_SEC,
        int $pollUs = self::POLL_US,
        string $label = ''
    ): mixed {
        self::acquire($lockFile, $timeoutSec, $pollUs, $label);
        try {
            return $fn();
        } finally {
            self::release($lockFile);
        }
    }

    /**
     * Мягкий захват: null — не дождались или не удалось открыть файл.
     * Возвращает освобождающий callable; повторный вызов безопасен.
     * Контракт HttpCache::guard() сохранён. waitSec = 0 — честный try-lock.
     */
    public static function guard(
        string $lockFile,
        float $waitSec,
        int $pollUs = self::POLL_US,
        string $label = ''
    ): ?callable {
        if (!self::tryAcquire($lockFile, $waitSec, $pollUs, $label)) return null;

        $released = false;
        return static function () use ($lockFile, &$released): void {
            if ($released) return;
            $released = true;
            self::release($lockFile);
        };
    }

    /**
     * Файл замка фоновой задачи: группы cron, воркер, запись планировщика.
     * Набор фиксированный — число файлов не растёт с контентом.
     * Имя ограничено [a-z0-9_]: никакой возможности выйти из каталога замков.
     */
    public static function jobFile(string $name): string
    {
        if (preg_match('/^[a-z0-9_]+$/', $name) !== 1) {
            throw new \InvalidArgumentException('Недопустимое имя замка: ' . $name);
        }
        return STORAGE_PATH . '/locks/' . $name . '.lock';
    }

    /**
     * Занят ли замок кем-то, в том числе ДРУГИМ процессом. Проба LOCK_SH на
     * отдельном дескрипторе: она конфликтует только с LOCK_EX, поэтому не
     * встаёт в очередь исполнителей и не захватывает мьютекс. Правда от ядра,
     * без TTL и без «протухшего занято» — упавший процесс замок уже отпустил.
     */
    public static function isHeld(string $lockFile): bool
    {
        if (isset(self::$held[$lockFile])) return true;   // держим сами
        $fh = @fopen($lockFile, 'rb');                    // 'rb' — файл не создаём
        if ($fh === false) return false;                  // файла нет — никто не держит
        $ok = @flock($fh, LOCK_SH | LOCK_NB);
        if ($ok) @flock($fh, LOCK_UN);
        @fclose($fh);
        return !$ok;
    }

    /** Освобождение одного уровня вложенности. */
    public static function release(string $lockFile): void
    {
        if (!isset(self::$held[$lockFile])) return;
        if (--self::$held[$lockFile]['depth'] > 0) return;

        $fh = self::$held[$lockFile]['fh'];
        unset(self::$held[$lockFile]);
        @flock($fh, LOCK_UN);
        @fclose($fh);
    }

    /**
     * Ранг замка по его пути. Фоновые замки различаются между собой:
     * группа cron внешняя, воркер под ней, запись планировщика под воркером.
     * Сайдкар сущности — средний, вспомогательный файл (корзина/маркер) —
     * подчинённый, слот пула — внутренний (leaf).
     */
    public static function rankOf(string $lockFile): int
    {
        $pool = STORAGE_PATH . '/locks/';
        if (str_starts_with($lockFile, $pool)) {
            $base = basename($lockFile);
            if (str_starts_with($base, 'http_')) return self::RANK_HTTP;
            if (str_starts_with($base, 'cron_')) return self::RANK_GROUP;
            if ($base === 'worker.lock') return self::RANK_WORKER;
            if (str_starts_with($base, 'sched_')) return self::RANK_ITEM;
            return self::RANK_LEAF;
        }
        $root = STORAGE_PATH . '/';
        $rel  = str_starts_with($lockFile, $root) ? substr($lockFile, strlen($root)) : $lockFile;
        if (str_starts_with($rel, 'trash/') || str_starts_with($rel, 'queue/')) {
            return self::RANK_AUX;
        }
        return self::RANK_ENTITY;
    }

    /**
     * Диагностика текущих захватов процесса (без ресурсов — пригодно для вывода).
     * @return array<int, array{lock: string, label: string, rank: int, depth: int, held_sec: float}>
     */
    public static function held(): array
    {
        $now = microtime(true);
        $out = [];
        foreach (self::$held as $file => $h) {
            $out[] = [
                'lock'     => $file,
                'label'    => $h['label'],
                'rank'     => $h['rank'],
                'depth'    => $h['depth'],
                'held_sec' => round($now - $h['at'], 3),
            ];
        }
        return $out;
    }

    /**
     * Наблюдённые нарушения порядка (дедуп по сигнатуре, со счётчиком).
     * @return array<int, array{kind: string, outer: string, inner: string, rank_outer: int, rank_inner: int, count: int}>
     */
    public static function violations(): array
    {
        return array_values(self::$violations);
    }

    /** Дублировать нарушения в error_log (для локальной отладки). */
    public static function logViolations(bool $on): void
    {
        self::$log = $on;
    }

    /**
     * Строгий режим: true — нарушение порядка бросает LogicException до захвата,
     * false — только фиксируется. null — по APP_DEBUG (тесты и разработка строги,
     * бой собирает факты). Переопределение живёт до конца процесса и не
     * сбрасывается reset(): это настройка режима, а не состояние запроса.
     */
    public static function strictMode(?bool $on): void
    {
        self::$strict = $on;
    }

    /** Закрыть все захваты и очистить наблюдение (смена «запроса»/теста). */
    public static function reset(): void
    {
        foreach (self::$held as $h) {
            if (isset($h['fh']) && is_resource($h['fh'])) {
                @flock($h['fh'], LOCK_UN);
                @fclose($h['fh']);
            }
        }
        self::$held = [];
        self::$violations = [];
    }

    // ---------- Внутреннее ----------

    private static function strict(): bool
    {
        if (self::$strict !== null) return self::$strict;
        return defined('APP_DEBUG') && APP_DEBUG;
    }

    /** Жёсткий захват: отказ — исключение (поведение прежнего Files). */
    private static function acquire(string $lockFile, float $timeoutSec, int $pollUs, string $label): void
    {
        if (self::enter($lockFile, $label)) return;

        Files::ensureDir(dirname($lockFile));
        $fh = @fopen($lockFile, 'c+');
        if ($fh === false) {
            throw new \RuntimeException('Не удалось открыть lock-файл: ' . $lockFile);
        }
        if (!self::wait($fh, $timeoutSec, $pollUs)) {
            @fclose($fh);
            throw new \RuntimeException('Таймаут ожидания блокировки: ' . $lockFile);
        }
        self::register($lockFile, $fh, $label);
    }

    /** Мягкий захват: отказ — false, каталог создаётся «по-тихому» (поведение guard). */
    private static function tryAcquire(string $lockFile, float $timeoutSec, int $pollUs, string $label): bool
    {
        if (self::enter($lockFile, $label)) return true;

        $dir = dirname($lockFile);
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        $fh = @fopen($lockFile, 'c+');
        if ($fh === false) return false;
        if (!self::wait($fh, $timeoutSec, $pollUs)) {
            @fclose($fh);
            return false;
        }
        self::register($lockFile, $fh, $label);
        return true;
    }

    /** Реентерабельный вход; true — замок уже наш, ждать не нужно. */
    private static function enter(string $lockFile, string $label): bool
    {
        if (isset(self::$held[$lockFile])) {
            self::$held[$lockFile]['depth']++;
            return true;
        }
        self::observe($lockFile, $label);
        return false;
    }

    /** @param resource $fh */
    private static function register(string $lockFile, $fh, string $label): void
    {
        self::$held[$lockFile] = [
            'fh'    => $fh,
            'depth' => 1,
            'rank'  => self::rankOf($lockFile),
            'label' => $label,
            'at'    => microtime(true),
        ];
    }

    /** @param resource $fh */
    private static function wait($fh, float $timeoutSec, int $pollUs): bool
    {
        $deadline = microtime(true) + $timeoutSec;
        while (!@flock($fh, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $deadline) return false;
            usleep($pollUs);
        }
        return true;
    }

    /**
     * Проверка порядка ДО захвата. Факты собираются в try (сбой наблюдения не
     * должен ломать захват), а строгий отказ бросается ПОСЛЕ него — иначе
     * собственный catch проглотил бы исключение. Реестр к этому моменту не
     * тронут, освобождать нечего.
     */
    private static function observe(string $lockFile, string $label): void
    {
        $rank  = self::rankOf($lockFile);
        $inner = $label !== '' ? $label : $lockFile;
        $found = [];

        try {
            // Файловый замок внутри write-транзакции держит единственного
            // писателя SQLite на время файловой работы. Db::inTransaction()
            // не открывает соединение, поэтому проверка безопасна и на ранних путях.
            if (Db::inTransaction()) {
                $found[] = ['in_tx', 'tx', $inner, 0, $rank];
            }

            foreach (self::$held as $file => $h) {
                $outer = $h['label'] !== '' ? $h['label'] : $file;
                if ($rank < $h['rank']) {
                    $found[] = ['rank_descend', $outer, $inner, $h['rank'], $rank];
                } elseif ($rank === $h['rank'] && $rank !== self::RANK_LEAF) {
                    $found[] = ['rank_equal', $outer, $inner, $h['rank'], $rank];
                }
            }
        } catch (\Throwable $e) {
            // сбор фактов не влияет на захват
        }

        foreach ($found as $v) {
            self::note($v[0], $v[1], $v[2], $v[3], $v[4]);
        }

        if ($found !== [] && self::strict()) {
            $v = $found[0];
            throw new \LogicException(
                'Нарушение порядка блокировок (' . $v[0] . '): ' . $v[1] . ' → ' . $v[2]
                . '. Ранги: http 0 → группа 3 → воркер 5 → запись 7 → сущность 10'
                . ' → корзина/маркер 15 → пул 20; файловый замок вне write-транзакции.'
            );
        }
    }

    private static function note(string $kind, string $outer, string $inner, int $rankOuter, int $rankInner): void
    {
        $sig = $kind . '|' . $outer . '|' . $inner;
        if (isset(self::$violations[$sig])) {
            self::$violations[$sig]['count']++;
            return;
        }
        if (count(self::$violations) >= self::MAX_VIOLATIONS) return;

        self::$violations[$sig] = [
            'kind'       => $kind,
            'outer'      => $outer,
            'inner'      => $inner,
            'rank_outer' => $rankOuter,
            'rank_inner' => $rankInner,
            'count'      => 1,
        ];
        if (self::$log) {
            error_log('[Lock] ' . $kind . ': ' . $outer . ' → ' . $inner);
        }
    }
}