<?php
/**
 * «Опросы»: включение, лимиты вариантов/вопроса/ответов и длительности.
 * Длительности вводятся в минутах через запятую; 0 — бессрочно.
 * Подписи и подсказки написаны для администратора, который не знает
 * внутренностей форума.
 *
 * @var array $settings нормализованные значения Settings::polls()
 */
$hasOld      = old('form') === 'polls';
$enabled     = $hasOld ? old('enabled') === '1' : !empty($settings['enabled']);
$minOptions  = (int)old('min_options', (string)$settings['min_options']);
$maxOptions  = (int)old('max_options', (string)$settings['max_options']);
$questionMin = (int)old('question_min_length', (string)$settings['question_min_length']);
$questionMax = (int)old('question_max_length', (string)$settings['question_max_length']);
$optionMin   = (int)old('option_min_length', (string)$settings['option_min_length']);
$optionMax   = (int)old('option_max_length', (string)$settings['option_max_length']);
$durations   = old('durations', implode(', ', $settings['durations']));

$labels = implode(' · ', array_map(
    static fn (int $minutes): string => \App\Models\Poll::durationLabel($minutes),
    $settings['durations']
));
?>
<div class="flex items-center px-4 pb-4 justify-between">
    <h1 class="font-medium text-sm/5 text-black/75">Опросы</h1>
    <?php if ($enabled): ?>
        <span class="flex items-center gap-2 rounded-full bg-white text-xs/5 px-4 py-2 font-medium text-green-600 uppercase">Опросы включены</span>
    <?php else: ?>
        <span class="flex items-center gap-2 rounded-full bg-white text-xs/5 px-4 py-2 font-medium text-red-400 uppercase">Опросы отключены</span>
    <?php endif; ?>
</div>

<section class="flex flex-col bg-white border border-zinc-200 rounded-xl shadow-sm shadow-zinc-200/60 w-full overflow-hidden">
    <form method="post" action="<?= url('/admin/polls') ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="form" value="polls">

        <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
            <label class="flex items-center gap-2 text-xs/5 text-black/75">
                <input class="cursor-pointer accent-yellow-500" type="checkbox" name="enabled" value="1" <?= $enabled ? 'checked' : '' ?>>
                Включить опросы
            </label>
            <small class="text-xs/5 text-black/50">
                Выключите, если опросы не нужны: кнопка «Опрос» исчезнет из форм, создавать и изменять
                опросы станет нельзя. Уже созданные опросы остаются на месте — участники продолжают
                голосовать до конца срока, а удалить опрос по-прежнему можно.
            </small>
        </div>

        <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
            <label class="text-xs/5 text-black/75 font-medium" for="min_options">Минимум вариантов ответа</label>
            <input class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white" id="min_options" type="number" name="min_options" value="<?= $minOptions ?>"
                   min="<?= (int)\App\Models\Settings::POLL_MIN_OPTIONS ?>"
                   max="<?= (int)\App\Models\Settings::POLL_MAX_OPTIONS ?>" required>
            <small class="text-xs/5 text-black/50">
                Меньше стольки вариантов автор опроса добавить не сможет — пустые строки не считаются.
                Можно от <?= (int)\App\Models\Settings::POLL_MIN_OPTIONS ?> до <?= (int)\App\Models\Settings::POLL_MAX_OPTIONS ?>.
            </small>
        </div>

        <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
            <label class="text-xs/5 text-black/75 font-medium" for="max_options">Максимум вариантов ответа</label>
            <input class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white" id="max_options" type="number" name="max_options" value="<?= $maxOptions ?>"
                   min="<?= (int)\App\Models\Settings::POLL_MIN_OPTIONS ?>"
                   max="<?= (int)\App\Models\Settings::POLL_MAX_OPTIONS ?>" required>
            <small class="text-xs/5 text-black/50">
                Столько строк вариантов будет в форме опроса. Уже созданные опросы с большим числом
                вариантов не меняются, но при правке должны уложиться в новый лимит.
            </small>
        </div>

        <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
            <label class="text-xs/5 text-black/75 font-medium" for="question_min_length">Минимальное количество символов вопроса</label>
            <input class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white" id="question_min_length" type="number" name="question_min_length" value="<?= $questionMin ?>"
                   min="<?= (int)\App\Models\Settings::POLL_MIN_QUESTION ?>"
                   max="<?= (int)\App\Models\Settings::POLL_MAX_QUESTION ?>" required>
            <small class="text-xs/5 text-black/50">
                Более короткий вопрос сервер не примет. Можно от <?= (int)\App\Models\Settings::POLL_MIN_QUESTION ?>
                до <?= (int)\App\Models\Settings::POLL_MAX_QUESTION ?> символов.
            </small>
        </div>

        <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
            <label class="text-xs/5 text-black/75 font-medium" for="question_max_length">Максимальное количество символов вопроса</label>
            <input class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white" id="question_max_length" type="number" name="question_max_length" value="<?= $questionMax ?>"
                   min="<?= (int)\App\Models\Settings::POLL_MIN_QUESTION ?>"
                   max="<?= (int)\App\Models\Settings::POLL_MAX_QUESTION ?>" required>
            <small class="text-xs/5 text-black/50">
                Поле вопроса в формах опроса будет ограничено этим числом символов.
            </small>
        </div>

        <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
            <label class="text-xs/5 text-black/75 font-medium" for="option_min_length">Минимальное количество символов варианта ответа</label>
            <input class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white" id="option_min_length" type="number" name="option_min_length" value="<?= $optionMin ?>"
                   min="<?= (int)\App\Models\Settings::POLL_MIN_OPTION ?>"
                   max="<?= (int)\App\Models\Settings::POLL_MAX_OPTION ?>" required>
            <small class="text-xs/5 text-black/50">
                Пустые строки вариантов по-прежнему отбрасываются; непустой вариант короче этого
                значения сервер не примет.
            </small>
        </div>

        <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
            <label class="text-xs/5 text-black/75 font-medium" for="option_max_length">Максимальное количество символов варианта ответа</label>
            <input class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white" id="option_max_length" type="number" name="option_max_length" value="<?= $optionMax ?>"
                   min="<?= (int)\App\Models\Settings::POLL_MIN_OPTION ?>"
                   max="<?= (int)\App\Models\Settings::POLL_MAX_OPTION ?>" required>
            <small class="text-xs/5 text-black/50">
                Поля вариантов в формах опроса будут ограничены этим числом символов.
            </small>
        </div>

        <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
            <label class="text-xs/5 text-black/75 font-medium" for="durations">Длительность голосования</label>
            <input class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white" id="durations" type="text" name="durations" value="<?= $durations ?>"
                   placeholder="0, 60, 360, 720, 1440, 10080" required>
            <small class="text-xs/5 text-black/50">
                Список длительностей, которые автор опроса сможет выбрать: минуты через запятую,
                0 — бессрочно. Каждое значение от 0 до <?= (int)\App\Models\Settings::POLL_MAX_DURATION ?>,
                не больше <?= (int)\App\Models\Settings::POLL_MAX_DURATIONS ?> значений.
                Если убрать 0, бессрочные опросы станут недоступны для новых опросов.
                Сейчас в формах: <?= e($labels) ?>.
            </small>
        </div>

        <div class="flex items-center gap-2 p-4">
            <button class="flex items-center gap-2 rounded-full bg-yellow-400 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:bg-yellow-500 hover:no-underline" type="submit">Сохранить</button>
        </div>
    </form>
</section>