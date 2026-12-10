<?php
/**
 * Кнопка «Опрос» и модальное окно с полями опроса.
 * Вставляется ВНУТРЬ формы создания темы (composer, полная форма) и формы
 * правки отложенной публикации: <dialog> остаётся потомком формы, поэтому
 * поля опроса уходят на сервер вместе с темой — без скрытых копий.
 *
 * Кнопка скрыта без JS (как «Ответ...» в форме ответа): без скрипта опрос
 * не создать, но тема публикуется как обычно. На странице правки без JS
 * прежний опрос уезжает с формой как есть (fieldset не отключён).
 *
 * Прикреплённость опроса задаёт скрытый poll_enabled; сами поля лежат
 * в <fieldset disabled>, пока опрос не собран кнопкой «Готово» — так они
 * не участвуют ни в валидации, ни в отправке.
 *
 * margin: auto задан инлайном: preflight Tailwind обнуляет margin у всех
 * элементов, из-за чего <dialog> открывается в левом верхнем углу.
 *
 * @var array|null $poll        исходный опрос записи (правка отложенной публикации);
 *                              null — черновик с нуля (composer)
 * @var bool       $pollEnabled прикреплён ли опрос изначально (там же);
 *                              old-значения после ошибки валидации приоритетнее
 */
if (!can('poll.create')) return;

$old     = old_array('poll');
$enabled = old('poll_enabled', !empty($pollEnabled) ? '1' : '0') === '1';
$draft   = $old !== [] ? \App\Models\Poll::normalize($old)['data'] : ($poll ?? null);
?>
<button type="button" hidden data-poll-open
        class="flex items-center gap-2 rounded-full border border-zinc-200 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:border-yellow-500">
    <i class="fa-solid fa-square-poll-vertical" aria-hidden="true"></i>
    <span data-poll-label>Опрос</span>
</button>

<dialog data-poll-modal class="w-full max-w-140 rounded-xl shadow-sm bg-white m-auto backdrop:bg-black/50">
    <div class="flex items-center justify-between gap-4 p-4 border-b border-zinc-200">
        <h2 class="text-sm/5 font-medium text-black/75">Опрос</h2>
        <button type="button" class="rounded-full border border-zinc-200 cursor-pointer text-xs/5 text-black/75 min-h-7 min-w-7 hover:border-yellow-500" data-poll-close aria-label="Закрыть">✕</button>
    </div>

    <div class="overflow-y-auto" style="max-height: 70vh">
        <fieldset data-poll-fields<?= $enabled ? '' : ' disabled' ?>>
            <?= \App\Core\View::partial('partials/poll/fields', ['poll' => $draft, 'required' => false]) ?>
        </fieldset>
        <p class="alert alert--error" data-poll-error hidden></p>
    </div>

    <div class="flex items-center gap-2 p-4 border-t border-zinc-200 bg-zinc-50">
        <button type="button" class="flex items-center gap-2 rounded-full border border-zinc-200 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:border-yellow-500" data-poll-remove>Убрать опрос</button>
        <button type="button" class="flex items-center gap-2 rounded-full border border-zinc-200 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:border-yellow-500 ml-auto" data-poll-close>Отмена</button>
        <button type="button" class="flex rounded-full bg-yellow-400 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:bg-yellow-500 hover:no-underline" data-poll-save>Готово</button>
    </div>
</dialog>

<input type="hidden" name="poll_enabled" value="<?= $enabled ? '1' : '0' ?>" data-poll-enabled>