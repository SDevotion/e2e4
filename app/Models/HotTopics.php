<?php
declare(strict_types=1);

namespace App\Models;

/**
 * Горячие темы: активные обсуждения поднимаются в списках главной и раздела.
 *
 * Правила (все три числа настраиваются в админке, «Темы и сообщения»,
 * время — в минутах):
 *  - период подсчёта — hot_window минут (по умолчанию 60); он же период «тишины»;
 *  - набралось hot_posts сообщений за период → hot_until = сейчас + hot_duration минут;
 *    каждое новое сообщение, набравшее норму, отсчитывает срок заново;
 *  - тема перестаёт быть горячей, когда истёк hot_until ИЛИ за весь период
 *    подсчёта не было ни одного нового сообщения (обсуждение затихло);
 *  - выключенный тумблер в админке гасит и значок, и подъём сразу.
 *
 * Стоимость: состояние считается на записи (Topic::onNewPost) и лежит
 * в записи темы + строке индекса раздела, поэтому списки не читают журналы
 * сообщений. В записи темы держим только метки времени последних сообщений
 * (не больше нормы) — «кольцо» периода, оно обрезается по времени и по длине.
 *
 * Настройки читаются через Settings::content() (per-request снапшот Settings),
 * а для сортировки целого индекса берётся один снимок правил — rules().
 */
final class HotTopics
{
    /** Приоритет строки в списке: закреплённые → горячие → обычные. */
    public const RANK_PINNED = 2;
    public const RANK_HOT    = 1;
    public const RANK_NORMAL = 0;

    /** @return array{hot_enabled: bool, hot_window: int, hot_posts: int, hot_duration: int} */
    public static function settings(): array
    {
        return Settings::content();
    }

    /**
     * Снимок правил на запрос: включено, период подсчёта (сек),
     * норма сообщений, срок «горячести» (сек).
     * Списки берут его один раз и передают в rank()/active() — сортировка
     * целого индекса не должна читать настройки на каждое сравнение.
     *
     * @return array{enabled: bool, window: int, posts: int, ttl: int}
     */
    public static function rules(): array
    {
        $settings = self::settings();

        return [
            'enabled' => $settings['hot_enabled'],
            'window'  => $settings['hot_window'] * 60,
            'posts'   => $settings['hot_posts'],
            'ttl'     => $settings['hot_duration'] * 60,
        ];
    }

    public static function enabled(): bool
    {
        return self::settings()['hot_enabled'];
    }

    /** Период подсчёта и «тишины» в секундах. */
    public static function windowSeconds(): int
    {
        return self::settings()['hot_window'] * 60;
    }

    /** Срок «горячести» в секундах. */
    public static function durationSeconds(): int
    {
        return self::settings()['hot_duration'] * 60;
    }

    /**
     * Учёт нового сообщения: обновляем кольцо периода и, если норма набрана,
     * срок «горячести». Вызывается из Topic::onNewPost под блокировкой темы.
     *
     * Состояние ведём и при выключенной функции: включение в админке должно
     * работать сразу, а не после следующего сообщения в теме.
     */
    public static function track(array &$topic, int $now): void
    {
        $rules = self::rules();

        $recent   = self::recent($topic, $now, $rules['window']);
        $recent[] = $now;
        if (count($recent) > $rules['posts']) {
            $recent = array_slice($recent, -$rules['posts']);
        }
        $topic['recent_posts'] = $recent;

        if (count($recent) >= $rules['posts']) {
            $topic['hot_until'] = $now + $rules['ttl'];
        }
    }

    /**
     * Пересборка кольца по отметкам сообщений — после удаления сообщений
     * (Topic::refreshAfterDelete). Срок hot_until не продлеваем: удаление
     * не должно делать тему горячей. Если свежих сообщений не осталось,
     * last_post_at уедет назад и тема погаснет сама (правило «тишины»).
     *
     * v6.10 (perf): $rows — не обязательно весь журнал. Вызывающий вправе
     * передать уже отобранный хвост окна (N самых свежих отметок, SQL по
     * idx_posts_created): фильтр по периоду и срез хвоста дают тот же
     * результат, а память не растёт с числом сообщений темы. Равные отметки
     * на границе неотличимы — кольцо хранит только времена, не id.
     *
     * @param array[] $rows строки сообщений с created_at (журнал или хвост окна)
     */
    public static function rebuild(array &$topic, array $rows, int $now): void
    {
        $rules = self::rules();
        $times = [];
        foreach ($rows as $row) {
            $at = (int)($row['created_at'] ?? 0);
            if ($at > $now - $rules['window']) $times[] = $at;
        }
        sort($times);

        $topic['recent_posts'] = array_slice($times, -$rules['posts']);
    }

    /**
     * Горячая ли строка сейчас — чистая проверка по записи темы или строке
     * индекса: нужны только hot_until и last_post_at, без чтения сообщений.
     */
    public static function active(array $row, int $now, array $rules): bool
    {
        if ((int)($row['hot_until'] ?? 0) <= $now) return false;
        return (int)($row['last_post_at'] ?? 0) > $now - $rules['window'];
    }

    /** Для одиночной карточки: правила и время берутся сами. */
    public static function isHot(array $row): bool
    {
        $rules = self::rules();
        return $rules['enabled'] && self::active($row, time(), $rules);
    }

    /** Приоритет строки при сортировке списка (правила — снимок rules()). */
    public static function rank(array $row, int $now, array $rules): int
    {
        if (!empty($row['is_pinned'])) return self::RANK_PINNED;
        return $rules['enabled'] && self::active($row, $now, $rules) ? self::RANK_HOT : self::RANK_NORMAL;
    }

    /** Метки времени сообщений, попавших в период подсчёта (по возрастанию). */
    private static function recent(array $topic, int $now, int $window): array
    {
        $recent = [];
        foreach ((array)($topic['recent_posts'] ?? []) as $at) {
            $at = (int)$at;
            if ($at > $now - $window) $recent[] = $at;
        }
        sort($recent);
        return $recent;
    }
}