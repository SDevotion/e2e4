<?php
/**
 * Кнопка «Отложенная публикация» и модальное окно выбора даты/времени.
 * Вставляется ВНУТРЬ формы создания темы (composer и полная форма) и формы
 * правки отложенной публикации: <dialog> — потомок формы, поэтому publish_at
 * уезжает на сервер вместе с темой — без скрытых копий.
 *
 * Кнопка скрыта без JS (как «Опрос»): без скрипта расписание не создать,
 * но обычная публикация темы работает.
 *
 * Прикреплённость расписания задаёт скрытый schedule_enabled; само поле
 * лежит в <fieldset disabled>, пока время не выбрано кнопкой «Готово» —
 * так оно не участвует ни в валидации, ни в отправке.
 *
 * Режим required (форма правки отложенной публикации): время — обязательная
 * часть записи, поэтому кнопка показывается и без права scheduled.create
 * (достаточно scheduled.edit), расписание всегда прикреплено (fieldset
 * не отключается — publish_at уезжает с формой и без JS: без скрипта время
 * сохраняется, но изменить его нельзя), кнопки «Убрать расписание» нет,
 * а «Отмена» возвращает последнее подтверждённое время (app.js).
 * В этом режиме min/max не рендерятся на поле: границы ставит app.js только
 * на время открытой модалки — иначе закрытое поле с просроченным временем
 * молча блокировало бы отправку формы нативной валидацией (окончательное
 * решение по времени всегда за сервером).
 *
 * Время указывается в часовом поясе форума: модалка показывает текущее
 * время форума, min/max задаёт сервер, app.js сдвигает min на время,
 * прошедшее с загрузки страницы (строки datetime-local сравниваются
 * лексикографически — часовой пояс браузера на проверку не влияет).
 *
 * m-auto обязателен: preflight Tailwind обнуляет margin, из-за чего
 * <dialog> открылся бы в левом верхнем углу.
 *
 * @var bool     $required  время обязательно (форма правки), по умолчанию false
 * @var int|null $publishAt исходное время записи (режим required)
 */
$required  = (bool)($required ?? false);
$publishAt = isset($publishAt) ? (int)$publishAt : null;
if (!$required && !can('scheduled.create')) return;

$enabled = $required || old('schedule_enabled') === '1';
$value   = old('publish_at', \App\Models\ScheduledTopic::inputTime($publishAt ?? time() + 3600));
$minBase = \App\Models\ScheduledTopic::inputTime(time() + \App\Models\ScheduledTopic::MIN_LEAD);
$max     = \App\Models\ScheduledTopic::inputTime(time() + \App\Models\ScheduledTopic::MAX_HORIZON);
?>
<button type="button" hidden data-schedule-open
        class="flex items-center gap-2 rounded-full border border-zinc-200 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:border-yellow-500">
    <i class="fa-regular fa-clock" aria-hidden="true"></i>
    <span data-schedule-label>Отложенная публикация</span>
</button>

<dialog data-schedule-modal<?= $required ? ' data-schedule-required' : '' ?> data-min-base="<?= e($minBase) ?>" data-max-base="<?= e($max) ?>"
        class="w-full max-w-110 rounded-xl shadow-sm bg-white m-auto backdrop:bg-black/50">
    <div class="flex items-center justify-between gap-4 p-4 border-b border-zinc-200">
        <h2 class="text-sm/5 font-medium text-black/75"><?= $required ? 'Время публикации' : 'Отложенная публикация' ?></h2>
        <button type="button" class="rounded-full border border-zinc-200 cursor-pointer text-xs/5 text-black/75 min-h-7 min-w-7 hover:border-yellow-500" data-schedule-close aria-label="Закрыть">✕</button>
    </div>

    <div class="overflow-y-auto" style="max-height: 70vh">
        <fieldset data-schedule-fields<?= $enabled ? '' : ' disabled' ?>>
            <div class="flex flex-col items-start gap-2 p-4">
                <input id="schedule-at" type="datetime-local" name="publish_at"
                       class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white"
                       value="<?= $value ?>"<?= $required ? '' : ' min="' . e($minBase) . '" max="' . e($max) . '"' ?> data-schedule-input>
                <small class="text-xs/5 text-black/50">
                    Часовой пояс форума: <?= e(date_default_timezone_get()) ?>. Сейчас на форуме <?= e(date('d.m.Y H:i')) ?>.
                    В выбранное время тема появится в разделе и станет доступна всем.
                </small>
            </div>
        </fieldset>
        <p class="alert alert--error" data-schedule-error hidden></p>
    </div>

    <div class="flex items-center gap-2 p-4 border-t border-zinc-200 bg-zinc-50">
        <?php if (!$required): ?>
            <button type="button" class="flex items-center gap-2 rounded-full border border-zinc-200 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:border-yellow-500" data-schedule-remove>Убрать расписание</button>
        <?php endif; ?>
        <button type="button" class="flex items-center gap-2 rounded-full border border-zinc-200 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:border-yellow-500 ml-auto" data-schedule-close>Отмена</button>
        <button type="button" class="flex rounded-full bg-yellow-400 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:bg-yellow-500 hover:no-underline" data-schedule-save>Готово</button>
    </div>
</dialog>

<input type="hidden" name="schedule_enabled" value="<?= $enabled ? '1' : '0' ?>" data-schedule-enabled>