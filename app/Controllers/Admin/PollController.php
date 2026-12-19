<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Request;
use App\Core\Session;
use App\Models\ModerationLog;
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

        $minOptions       = (int)Request::input('min_options', (string)$current['min_options']);
        $maxOptions       = (int)Request::input('max_options', (string)$current['max_options']);
        $questionMin      = (int)Request::input('question_min_length', (string)$current['question_min_length']);
        $questionMax      = (int)Request::input('question_max_length', (string)$current['question_max_length']);
        $optionMin        = (int)Request::input('option_min_length', (string)$current['option_min_length']);
        $optionMax        = (int)Request::input('option_max_length', (string)$current['option_max_length']);
        $durationsRaw     = trim((string)Request::input('durations', implode(', ', $current['durations'])));

        $errors = [];
        if ($minOptions < Settings::POLL_MIN_OPTIONS || $minOptions > Settings::POLL_MAX_OPTIONS) {
            $errors[] = 'Минимум вариантов ответа: укажите число от '
                . Settings::POLL_MIN_OPTIONS . ' до ' . Settings::POLL_MAX_OPTIONS . '.';
        }
        if ($maxOptions < Settings::POLL_MIN_OPTIONS || $maxOptions > Settings::POLL_MAX_OPTIONS) {
            $errors[] = 'Максимум вариантов ответа: укажите число от '
                . Settings::POLL_MIN_OPTIONS . ' до ' . Settings::POLL_MAX_OPTIONS . '.';
        }
        if ($minOptions > $maxOptions) {
            $errors[] = 'Минимум вариантов ответа не может превышать максимум.';
        }
        if ($questionMin < Settings::POLL_MIN_QUESTION || $questionMin > Settings::POLL_MAX_QUESTION) {
            $errors[] = 'Минимальная длина вопроса: укажите число символов от '
                . Settings::POLL_MIN_QUESTION . ' до ' . Settings::POLL_MAX_QUESTION . '.';
        }
        if ($questionMax < Settings::POLL_MIN_QUESTION || $questionMax > Settings::POLL_MAX_QUESTION) {
            $errors[] = 'Максимальная длина вопроса: укажите число символов от '
                . Settings::POLL_MIN_QUESTION . ' до ' . Settings::POLL_MAX_QUESTION . '.';
        }
        if ($questionMin > $questionMax) {
            $errors[] = 'Минимальная длина вопроса не может превышать максимальную.';
        }
        if ($optionMin < Settings::POLL_MIN_OPTION || $optionMin > Settings::POLL_MAX_OPTION) {
            $errors[] = 'Минимальная длина варианта ответа: укажите число символов от '
                . Settings::POLL_MIN_OPTION . ' до ' . Settings::POLL_MAX_OPTION . '.';
        }
        if ($optionMax < Settings::POLL_MIN_OPTION || $optionMax > Settings::POLL_MAX_OPTION) {
            $errors[] = 'Максимальная длина варианта ответа: укажите число символов от '
                . Settings::POLL_MIN_OPTION . ' до ' . Settings::POLL_MAX_OPTION . '.';
        }
        if ($optionMin > $optionMax) {
            $errors[] = 'Минимальная длина варианта ответа не может превышать максимальную.';
        }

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
        if ($valid === []) {
            $errors[] = 'Длительность голосования: перечислите хотя бы одно значение в минутах (0 — бессрочно).';
        }
        if ($invalid !== []) {
            $errors[] = 'Длительность голосования: недопустимые значения «' . implode('», «', $invalid)
                . '» — целые минуты от 0 до ' . Settings::POLL_MAX_DURATION . '.';
        }
        if (count($valid) > Settings::POLL_MAX_DURATIONS) {
            $errors[] = 'Длительность голосования: не больше ' . Settings::POLL_MAX_DURATIONS . ' значений.';
        }

        $fields = [
            'enabled'             => Request::input('enabled') === '1',
            'min_options'         => $minOptions,
            'max_options'         => $maxOptions,
            'question_min_length' => $questionMin,
            'question_max_length' => $questionMax,
            'option_min_length'   => $optionMin,
            'option_max_length'   => $optionMax,
            'durations'           => Settings::normalizeDurations($durationsRaw),
        ];

        if ($errors) {
            foreach ($errors as $error) Session::flash('error', $error);
            // durations в old — исходная строка, чтобы админ видел свой ввод.
            Session::flashOld(array_merge($fields, ['form' => 'polls', 'durations' => $durationsRaw]));
            redirect('/admin/polls');
        }

        Settings::savePolls($fields);

        $before = $current;
        $before['durations'] = implode(', ', $current['durations']);
        $after = $fields;
        $after['durations'] = implode(', ', $fields['durations']);

        $changes = ModerationLog::diff($before, $after, [
            'enabled'             => 'опросы включены',
            'min_options'         => 'минимум вариантов ответа',
            'max_options'         => 'максимум вариантов ответа',
            'question_min_length' => 'минимальная длина вопроса',
            'question_max_length' => 'максимальная длина вопроса',
            'option_min_length'   => 'минимальная длина варианта ответа',
            'option_max_length'   => 'максимальная длина варианта ответа',
            'durations'           => 'длительности голосования, мин',
        ]);

        ModerationLog::record(
            'content.settings',
            $changes === []
                ? 'Настройки опросов сохранены без изменений'
                : 'Настройки опросов: ' . implode('; ', $changes),
            0,
            $fields
        );

        Session::flash('success', 'Настройки опросов сохранены.');
        redirect('/admin/polls');
    }
}