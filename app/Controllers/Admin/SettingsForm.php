<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Request;
use App\Core\Session;
use App\Models\ModerationLog;

/**
 * Общая механика админ-форм настроек: чтение полей, сообщение о выходе за
 * диапазон, отказ формы и запись результата в лог модерации. Вынесено из
 * четырёх разделов, где она была скопирована: «Реакции», «Вложения»,
 * «Опросы», «Сообщения».
 *
 * ЧЕГО ЗДЕСЬ НЕТ намеренно — политик, которые у разделов РАЗНЫЕ:
 *  - состав полей и их дефолты (реакции/опросы/сообщения берут текущие
 *    настройки, вложения — константы Settings::ATT_DEFAULT_*);
 *  - порядок проверок, межполевые правила и состав flashOld (у вложений
 *    есть вкладка tab, у опросов в old уходит ИСХОДНАЯ строка durations);
 *  - действие лога (у опросов content.settings — отдельного действия в
 *    реестре нет) и что именно кладётся в context.
 * Порядок ошибок задаёт вызывающий: collect() лишь отбрасывает пустые
 * проверки, ничего не переставляя.
 *
 * Источник значения — ТОЛЬКО POST (Request::post): query не участвует в
 * мутациях ни для одного раздела; снятый чекбокс в POST отсутствует и не
 * может быть включён ссылкой ?enabled=1. Дефолт отсутствующего поля задаёт
 * вызывающий (текущие настройки или константы раздела).
 */
final class SettingsForm
{
    /** Целое поле формы только из POST; $default — строка, как в HTTP-запросе. */
    public static function int(string $key, string $default): int
    {
        return (int)Request::post($key, $default);
    }

    /** Чекбокс только из POST: снятый в POST отсутствует, «включено» — ровно '1'. */
    public static function bool(string $key, string $default = ''): bool
    {
        return Request::post($key, $default) === '1';
    }

    /**
     * Сообщение о выходе за диапазон или null, если значение допустимо.
     * Единственный формат для всех разделов: «{подпись}: укажите число
     * {единица} от {min} до {max}{хвост}.» — единица и хвост необязательны
     * (у сообщений есть хвосты «(0 — без минимума)» и «(0 — бессрочно)»).
     */
    public static function rangeError(
        int $value,
        string $label,
        int $min,
        int $max,
        string $unit = '',
        string $suffix = ''
    ): ?string {
        if ($value >= $min && $value <= $max) return null;
        return $label . ': укажите число' . ($unit !== '' ? ' ' . $unit : '')
            . ' от ' . $min . ' до ' . $max . $suffix . '.';
    }

    /**
     * Проверка группы размеров в пикселях: подписи в порядке вывода ошибок.
     * @param array<string,string> $labels поле => подпись
     * @return array<int,?string>
     */
    public static function pixels(array $fields, array $labels, int $min, int $max): array
    {
        $out = [];
        foreach ($labels as $key => $label) {
            $out[] = self::rangeError((int)$fields[$key], $label, $min, $max, 'пикселей');
        }
        return $out;
    }

    /**
     * Ошибки из списка проверок в исходном порядке; null — проверки нет.
     * @param array<int,?string> $checks
     * @return string[]
     */
    public static function collect(array $checks): array
    {
        $out = [];
        foreach ($checks as $error) {
            if ($error !== null && $error !== '') $out[] = $error;
        }
        return $out;
    }

    /** Копия набора полей, где список превращён в строку (для old и для лога). */
    public static function joined(array $fields, string $key): array
    {
        $fields[$key] = implode(', ', (array)$fields[$key]);
        return $fields;
    }

    /**
     * Отказ формы: ошибки в flash, введённое — в old, возврат к форме.
     * Завершает запрос. Состав old целиком определяет вызывающий.
     */
    public static function reject(array $errors, array $old, string $redirectTo): never
    {
        foreach ($errors as $error) Session::flash('error', $error);
        Session::flashOld($old);
        redirect($redirectTo);
    }

    /**
     * Успех: человекочитаемый diff → лог модерации → сообщение → возврат.
     * $before/$after — уже подготовленные наборы (списки сведены в строки);
     * $context — что положить в машинные подробности лога (по умолчанию
     * $after; опросы кладут исходные поля с массивом длительностей).
     * Завершает запрос.
     */
    public static function saved(
        array $before,
        array $after,
        array $labels,
        string $action,
        string $subject,
        string $redirectTo,
        ?array $context = null
    ): never {
        $changes = ModerationLog::diff($before, $after, $labels);
        ModerationLog::record(
            $action,
            $changes === [] ? $subject . ' сохранены без изменений' : $subject . ': ' . implode('; ', $changes),
            0,
            $context ?? $after
        );
        Session::flash('success', $subject . ' сохранены.');
        redirect($redirectTo);
    }
}