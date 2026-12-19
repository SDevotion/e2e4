<?php
/**
 * Поля опроса — общие для модального окна (composer), страницы нового опроса
 * и страницы правки. Имена полей одинаковые, сервер разбирает их одним
 * Poll::normalize().
 *
 * Лимиты (число строк вариантов, minlength/maxlength, список длительностей)
 * приходят из Settings::polls() — админка → Форум → Опросы. data-атрибуты
 * контейнера вариантов читает локальный обработчик модалки в builder.php.
 *
 * Варианты: в DOM всегда max_options строк, лишние скрыты; кнопка «Добавить
 * вариант» показывает следующую, крестик — убирает строку и сдвигает значения
 * вверх. Пустые варианты сервер отбрасывает. Крестик есть только у строк
 * сверх минимума — ниже минимума варианты убрать нельзя.
 *
 * Список «сколько вариантов можно выбрать» ограничен числом добавленных
 * вариантов: на сервере здесь только исходный список, дальше его перестраивает
 * app.js при каждом изменении вариантов.
 *
 * @var array|null $poll     определение опроса (question/options/multiple/max_choices/allow_revoke/duration)
 * @var bool       $required ставить ли required: на страницах формы — да,
 *                           в модалке — нет (валидирует локальный обработчик
 *                           builder.php, иначе закрытая модалка блокировала бы
 *                           отправку темы)
 */
$poll     = $poll ?? null;
$required = (bool)($required ?? false);
$req      = $required ? ' required' : '';

$limits     = \App\Models\Settings::polls();
$minOptions = (int)$limits['min_options'];
$maxOptions = (int)$limits['max_options'];

$options = [];
foreach ((array)($poll['options'] ?? []) as $option) $options[] = (string)($option['text'] ?? '');
$shown = max($minOptions, min($maxOptions, count($options)));

$multiple    = !empty($poll['multiple']);
$maxChoices  = (int)($poll['max_choices'] ?? 2);
$allowRevoke = $poll === null ? true : !empty($poll['allow_revoke']);

$durations = \App\Models\Poll::durations();
$duration  = (int)($poll['duration'] ?? 0);
if (!isset($durations[$duration])) $duration = array_key_first($durations) ?? 0;
?>
<div class="flex items-center gap-2 p-4 border-b border-zinc-200">
    <input id="poll-question" class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white" type="text" name="poll[question]"
           minlength="<?= (int)$limits['question_min_length'] ?>" maxlength="<?= (int)$limits['question_max_length'] ?>"
           value="<?= e((string)($poll['question'] ?? '')) ?>" placeholder="О чём спрашиваем?"<?= $req ?> data-poll-question>
</div>

<div class="flex flex-col items-start border-b border-zinc-200">
    <div class="flex flex-col w-full gap-2" data-poll-options
         data-min-question="<?= (int)$limits['question_min_length'] ?>"
         data-max-question="<?= (int)$limits['question_max_length'] ?>"
         data-min-options="<?= $minOptions ?>"
         data-max-options="<?= $maxOptions ?>"
         data-min-option="<?= (int)$limits['option_min_length'] ?>"
         data-max-option="<?= (int)$limits['option_max_length'] ?>">
        <?php for ($i = 0; $i < $maxOptions; $i++): ?>
            <div class="flex items-center gap-4 px-4 first:pt-4 last:pb-4" data-poll-option<?= $i >= $shown ? ' hidden' : '' ?>>
                <input class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white" type="text" name="poll[options][]"
                       minlength="<?= (int)$limits['option_min_length'] ?>" maxlength="<?= (int)$limits['option_max_length'] ?>"
                       value="<?= e($options[$i] ?? '') ?>" placeholder="Вариант <?= $i + 1 ?>"<?= $i < $minOptions ? $req : '' ?>>
                <?php if ($i >= $minOptions): ?>
                    <button type="button" class="rounded-full border border-zinc-200 cursor-pointer text-xs/5 text-black/75 min-h-7 min-w-7 hover:border-yellow-500" data-poll-option-remove title="Убрать вариант" aria-label="Убрать вариант">✕</button>
                <?php endif; ?>
            </div>
        <?php endfor; ?>
    </div>
    <button type="button" class="flex items-center gap-2 rounded-full border border-zinc-200 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer m-4 hover:border-yellow-500" data-poll-option-add><i class="fa-solid fa-plus"></i>Добавить вариант</button>
</div>

<div class="flex flex-col items-start gap-2 p-4">
    <label class="flex items-center gap-2 text-xs/5 text-black/75">
        <input type="radio" name="poll[type]" value="single"<?= $multiple ? '' : ' checked' ?> data-poll-type>
        Один вариант
    </label>
    <label class="flex items-center gap-2 text-xs/5 text-black/75">
        <input type="radio" name="poll[type]" value="multiple"<?= $multiple ? ' checked' : '' ?> data-poll-type>
        Несколько вариантов
    </label>
</div>

<div class="flex flex-col items-start gap-2 px-4 pb-4" data-poll-max<?= $multiple ? '' : ' hidden' ?>>
    <select class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white" id="poll-max" name="poll[max_choices]" data-poll-max-select>
        <?php for ($n = 1; $n <= $shown; $n++): ?>
            <option value="<?= $n ?>"<?= $n === $maxChoices ? ' selected' : '' ?>><?= $n ?></option>
        <?php endfor; ?>
    </select>
</div>

<div class="flex flex-col items-start border-t border-b border-zinc-200 p-4 gap-2">
    <label class="flex items-center gap-2 text-xs/5 text-black/75">
        <input type="checkbox" name="poll[allow_revoke]" value="1"<?= $allowRevoke ? ' checked' : '' ?>>
        Можно снять свой голос
    </label>
    <small class="text-xs/5 text-black/50">Участник сможет удалить свой голос и проголосовать заново. Если выключить — голос окончательный.</small>
</div>

<div class="flex flex-col items-start p-4 gap-2">
    <select class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white" id="poll-duration" name="poll[duration]">
        <?php foreach ($durations as $minutes => $label): ?>
            <option value="<?= (int)$minutes ?>"<?= (int)$minutes === $duration ? ' selected' : '' ?>><?= e($label) ?></option>
        <?php endforeach; ?>
    </select>
    <small class="text-xs/5 text-black/50">Когда срок выйдет, голосование закроется, а результаты останутся.</small>
</div>