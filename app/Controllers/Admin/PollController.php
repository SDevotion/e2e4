<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Request;
use App\Models\Settings;

/**
 * Раздел админки «Опросы» (категория «Форум»): включение опросов, число
 * вариантов ответа, длина вопроса и вариантов, список длительностей
 * голосования. Право — admin.content (как у «Тем», «Сообщений», «Вложений»).
 *
 * Сохранение пишет в лог модерации (действие content.settings — отдельное
 * действие для опросов в реестре ModerationLog не заводилось) и сбрасывает
 * гостевой кэш публичных страниц: Settings::savePolls() бампает ContentVersion.
 *
 * Выключение блокирует создание и правку опросов; голосование в существующих
 * опросах продолжается до их срока, удаление доступно всегда.
 *
 * Механика формы настроек (чтение полей, диапазоны, отказ, лог) общая
 * для разделов и живёт в SettingsForm; здесь остаются политики раздела.
 */
final class PollController extends BaseController
{
    public function index(): void
    {
        $this->requirePermission('admin.content');

        $this->view('admin/polls', [
            'title'    => 'Опросы',
            'settings' => Settings::polls(),
        ]);
    }

    public function update(): void
    {
        $this->requirePermission('admin.content');
        $current = Settings::polls();

        $minOptions       = SettingsForm::int('min_options', (string)$current['min_options']);
        $maxOptions       = SettingsForm::int('max_options', (string)$current['max_options']);
        $questionMin      = SettingsForm::int('question_min_length', (string)$current['question_min_length']);
        $questionMax      = SettingsForm::int('question_max_length', (string)$current['question_max_length']);
        $optionMin        = SettingsForm::int('option_min_length', (string)$current['option_min_length']);
        $optionMax        = SettingsForm::int('option_max_length', (string)$current['option_max_length']);
        $durationsRaw     = trim((string)Request::input('durations', implode(', ', $current['durations'])));

        // Длительности: целые минуты через запятую/пробел/точку с запятой.
        $tokens = preg_split('/[\s,;]+/', $durationsRaw) ?: [];
        $valid = [];
        $invalid = [];
        foreach ($tokens as $token) {
            if ($token === '') continue;
            if (preg_match('/^\d{1,7}$/', $token) === 1 && (int)$token <= Settings::POLL_MAX_DURATION) {
                $valid[(int)$token] = true;
            } else {
                $invalid[] = $token;
            }
        }

        $errors = SettingsForm::collect([
            SettingsForm::rangeError($minOptions, 'Минимум вариантов ответа', Settings::POLL_MIN_OPTIONS, Settings::POLL_MAX_OPTIONS),
            SettingsForm::rangeError($maxOptions, 'Максимум вариантов ответа', Settings::POLL_MIN_OPTIONS, Settings::POLL_MAX_OPTIONS),
            $minOptions > $maxOptions ? 'Минимум вариантов ответа не может превышать максимум.' : null,
            SettingsForm::rangeError($questionMin, 'Минимальная длина вопроса', Settings::POLL_MIN_QUESTION, Settings::POLL_MAX_QUESTION, 'символов'),
            SettingsForm::rangeError($questionMax, 'Максимальная длина вопроса', Settings::POLL_MIN_QUESTION, Settings::POLL_MAX_QUESTION, 'символов'),
            $questionMin > $questionMax ? 'Минимальная длина вопроса не может превышать максимальную.' : null,
            SettingsForm::rangeError($optionMin, 'Минимальная длина варианта ответа', Settings::POLL_MIN_OPTION, Settings::POLL_MAX_OPTION, 'символов'),
            SettingsForm::rangeError($optionMax, 'Максимальная длина варианта ответа', Settings::POLL_MIN_OPTION, Settings::POLL_MAX_OPTION, 'символов'),
            $optionMin > $optionMax ? 'Минимальная длина варианта ответа не может превышать максимальную.' : null,
            $valid === [] ? 'Длительность голосования: перечислите хотя бы одно значение в минутах (0 — бессрочно).' : null,
            $invalid !== [] ? 'Длительность голосования: недопустимые значения «' . implode('», «', $invalid)
                . '» — целые минуты от 0 до ' . Settings::POLL_MAX_DURATION . '.' : null,
            count($valid) > Settings::POLL_MAX_DURATIONS
                ? 'Длительность голосования: не больше ' . Settings::POLL_MAX_DURATIONS . ' значений.' : null,
        ]);

        $fields = [
            'enabled'             => SettingsForm::bool('enabled'),
            'min_options'         => $minOptions,
            'max_options'         => $maxOptions,
            'question_min_length' => $questionMin,
            'question_max_length' => $questionMax,
            'option_min_length'   => $optionMin,
            'option_max_length'   => $optionMax,
            'durations'           => Settings::normalizeDurations($durationsRaw),
        ];

        if ($errors) {
            // durations в old — исходная строка, чтобы админ видел свой ввод.
            SettingsForm::reject(
                $errors,
                array_merge($fields, ['form' => 'polls', 'durations' => $durationsRaw]),
                '/admin/polls'
            );
        }

        Settings::savePolls($fields);

        // В context — исходные поля (длительности массивом), в diff — строки.
        SettingsForm::saved(
            SettingsForm::joined($current, 'durations'),
            SettingsForm::joined($fields, 'durations'),
            [
                'enabled'             => 'опросы включены',
                'min_options'         => 'минимум вариантов ответа',
                'max_options'         => 'максимум вариантов ответа',
                'question_min_length' => 'минимальная длина вопроса',
                'question_max_length' => 'максимальная длина вопроса',
                'option_min_length'   => 'минимальная длина варианта ответа',
                'option_max_length'   => 'максимальная длина варианта ответа',
                'durations'           => 'длительности голосования, мин',
            ],
            'content.settings',
            'Настройки опросов',
            '/admin/polls',
            $fields
        );
    }
}