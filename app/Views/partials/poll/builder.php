<?php
/**
 * Кнопка «Опрос» и модальное окно с полями опроса.
 * Вставляется ВНУТРЬ формы создания темы (composer, полная форма) и формы
 * правки отложенной публикации: <dialog> остаётся потомком формы, поэтому
 * поля опроса уходят на сервер вместе с темой — без скрытых копий.
 * Открытием окна управляет локальный скрипт ниже — JS обязателен.
 *
 * Прикреплённость опроса задаёт скрытый poll_enabled; сами поля лежат
 * в <fieldset disabled>, пока опрос не собран кнопкой «Готово» — так они
 * не участвуют ни в валидации, ни в отправке. На странице правки прикреплённый
 * опрос изначально включён (fieldset не отключён).
 *
 * ВАЖНО: кнопка «Готово» помечена data-poll-done (не data-poll-save):
 * блок модалки в app.js намеренно пропускает это окно, потому что его
 * валидация зашита под прежние лимиты (3 символа вопроса, 2 варианта).
 * Локальный скрипт повторяет поведение app.js один в один, но читает лимиты
 * из data-атрибутов partials/poll/fields (Settings::polls()). Механика строк
 * вариантов (добавить/убрать/лимит выбора) остаётся в app.js.
 *
 * margin: auto задан инлайном: preflight Tailwind обнуляет margin у всех
 * элементов, из-за чего <dialog> открывается в левом верхнем углу.
 *
 * @var array|null $poll        исходный опрос записи (правка отложенной публикации);
 *                              null — черновик с нуля (composer)
 * @var bool       $pollEnabled прикреплён ли опрос изначально (там же);
 *                              old-значения после ошибки валидации приоритетнее
 */
if (!\App\Models\Poll::enabled() || !can('poll.create')) return;

$old     = old_array('poll');
$enabled = old('poll_enabled', !empty($pollEnabled) ? '1' : '0') === '1';
$draft   = $old !== [] ? \App\Models\Poll::normalize($old)['data'] : ($poll ?? null);
?>
<button type="button" data-poll-open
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
        <button type="button" class="flex rounded-full bg-yellow-400 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:bg-yellow-500 hover:no-underline" data-poll-done>Готово</button>
    </div>
</dialog>

<input type="hidden" name="poll_enabled" value="<?= $enabled ? '1' : '0' ?>" data-poll-enabled>

<script>
(() => {
    const plural = (n, one, few, many) => {
        const a = Math.abs(n) % 100, d = a % 10;
        if (a > 10 && a < 20) return many;
        if (d > 1 && d < 5) return few;
        if (d === 1) return one;
        return many;
    };

    document.querySelectorAll('[data-poll-modal]').forEach((modal) => {
        const form     = modal.closest('form');
        const open     = form ? form.querySelector('[data-poll-open]') : null;
        const fields   = modal.querySelector('[data-poll-fields]');
        const enabled  = form ? form.querySelector('[data-poll-enabled]') : null;
        const label    = form ? form.querySelector('[data-poll-label]') : null;
        const error    = modal.querySelector('[data-poll-error]');
        const save     = modal.querySelector('[data-poll-done]');
        const remove   = modal.querySelector('[data-poll-remove]');
        const question = modal.querySelector('[data-poll-question]');
        const box      = modal.querySelector('[data-poll-options]');
        if (!open || !fields || !enabled || !save || !question || !box) return;

        const num = (name, fallback) => {
            const value = parseInt(box.dataset[name], 10);
            return Number.isFinite(value) ? value : fallback;
        };
        const limits = {
            minQuestion: num('minQuestion', 3),
            maxQuestion: num('maxQuestion', 200),
            minOptions:  num('minOptions', 2),
            minOption:   num('minOption', 1),
            maxOption:   num('maxOption', 120),
        };

        let saved = false;

        const optionValues = () => Array.from(modal.querySelectorAll('[data-poll-option]'))
            .filter((row) => !row.hidden)
            .map((row) => row.querySelector('input').value.trim())
            .filter((value) => value !== '');

        const setEnabled = (on) => {
            enabled.value = on ? '1' : '0';
            fields.disabled = !on;
            if (label) label.textContent = on ? 'Изменить опрос' : 'Опрос';
        };

        const validate = () => {
            const q = question.value.trim();
            if (q.length < limits.minQuestion) {
                return 'Напишите вопрос: от ' + limits.minQuestion + ' ' + plural(limits.minQuestion, 'символа', 'символов', 'символов') + '.';
            }
            if (q.length > limits.maxQuestion) {
                return 'Вопрос: не длиннее ' + limits.maxQuestion + ' символов.';
            }
            const values = optionValues();
            for (const value of values) {
                if (value.length < limits.minOption) {
                    return 'Вариант ответа: от ' + limits.minOption + ' до ' + limits.maxOption + ' символов.';
                }
                if (value.length > limits.maxOption) {
                    return 'Вариант ответа: не длиннее ' + limits.maxOption + ' символов.';
                }
            }
            if (values.length < limits.minOptions) {
                return 'Нужно минимум ' + limits.minOptions + ' ' + plural(limits.minOptions, 'вариант', 'варианта', 'вариантов') + ' ответа.';
            }
            if (new Set(values).size !== values.length) return 'Варианты ответа не должны повторяться.';
            const max = modal.querySelector('[data-poll-max-select]');
            const maxBox = modal.querySelector('[data-poll-max]');
            if (maxBox && !maxBox.hidden && max && parseInt(max.value, 10) > values.length) {
                return 'Выбирать можно не больше вариантов, чем их в опросе.';
            }
            return '';
        };

        open.addEventListener('click', () => {
            fields.disabled = false;
            if (error) error.hidden = true;
            saved = false;
            modal.showModal();
            question.focus();
        });

        save.addEventListener('click', () => {
            const message = validate();
            if (message) {
                if (error) { error.textContent = message; error.hidden = false; }
                return;
            }
            saved = true;
            setEnabled(true);
            modal.close();
        });

        modal.querySelectorAll('[data-poll-close]').forEach((button) => {
            button.addEventListener('click', () => modal.close());
        });

        if (remove) {
            remove.addEventListener('click', () => {
                question.value = '';
                modal.querySelectorAll('[data-poll-option] input').forEach((input) => { input.value = ''; });
                setEnabled(false);
                modal.close();
            });
        }

        // Клик по затемнённому фону закрывает окно
        modal.addEventListener('click', (event) => { if (event.target === modal) modal.close(); });

        // Закрытие без «Готово» (Отмена, Esc, фон) — опрос не прикрепляем,
        // черновик остаётся в полях до следующего открытия.
        modal.addEventListener('close', () => {
            if (!saved) setEnabled(false);
            saved = false;
        });

        setEnabled(enabled.value === '1');
    });
})();
</script>