<?php
/**
 * «Сообщения» (категория «Форум»): максимальный размер сообщения и окно
 * редактирования. Подписи и подсказки написаны для администратора.
 *
 * @var array $settings нормализованные значения Settings::posts()
 */
$hasOld     = old('form') === 'posts';
$maxLength  = (int)old('max_length', (string)$settings['max_length']);
$editWindow = (int)old('edit_window', (string)$settings['edit_window']);

/** Минуты человеческим языком: 0 — бессрочно, 45 → «45 мин», 90 → «1 ч 30 мин». */
$span = static function (int $minutes): string {
    if ($minutes === 0) return 'бессрочно';
    if ($minutes < 60) return $minutes . ' мин';
    $hours = intdiv($minutes, 60);
    $rest  = $minutes % 60;
    return $rest === 0 ? $hours . ' ч' : $hours . ' ч ' . $rest . ' мин';
};
?>
<div class="flex items-center px-4 pb-4 justify-between">
    <h1 class="font-medium text-sm/5 text-black/75">Сообщения</h1>
    <span class="flex items-center gap-2 rounded-full bg-white text-xs/5 px-4 py-2 font-medium text-black/50 uppercase">
        <?= $editWindow > 0 ? 'Правка: ' . e($span($editWindow)) : 'Правка бессрочная' ?>
    </span>
</div>

<section class="flex flex-col bg-white border border-zinc-200 rounded-xl shadow-sm shadow-zinc-200/60 w-full overflow-hidden">
    <form method="post" action="<?= url('/admin/posts') ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="form" value="posts">

        <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
            <label class="text-xs/5 text-black/75 font-medium" for="max_length">Максимальный размер сообщения (символов)</label>
            <input class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white" id="max_length" type="number" name="max_length" value="<?= $maxLength ?>"
                   min="<?= (int)\App\Models\Settings::POST_MIN_MAX_LENGTH ?>"
                   max="<?= (int)\App\Models\Settings::POST_MAX_MAX_LENGTH ?>" required>
            <small class="text-xs/5 text-black/50">
                Предельная длина одного сообщения: и первого сообщения темы, и ответа, и отложенной публикации.
                Более длинный текст не принимается. Сейчас — <?= $maxLength ?> символов.
                Можно от <?= (int)\App\Models\Settings::POST_MIN_MAX_LENGTH ?> до <?= (int)\App\Models\Settings::POST_MAX_MAX_LENGTH ?> символов.
            </small>
        </div>

        <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
            <label class="text-xs/5 text-black/75 font-medium" for="edit_window">Время для редактирования сообщения (минут)</label>
            <input class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white" id="edit_window" type="number" name="edit_window" value="<?= $editWindow ?>"
                   min="0" max="<?= (int)\App\Models\Settings::POST_MAX_EDIT_WINDOW ?>" required>
            <small class="text-xs/5 text-black/50">
                Сколько минут после публикации автор может править своё сообщение: 0 — бессрочно,
                30 — полчаса, 1440 — сутки. По истечении срока правка своих сообщений закрывается,
                а у роли с правом «Редактирование сообщений» уровня «Все» (модераторы) остаётся всегда.
                Сейчас — <?= e($span($editWindow)) ?>.
            </small>
        </div>

        <div class="flex items-center gap-2 p-4">
            <button class="flex items-center gap-2 rounded-full bg-yellow-400 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:bg-yellow-500 hover:no-underline" type="submit">Сохранить</button>
        </div>
    </form>
</section>