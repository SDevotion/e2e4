<?php
/**
 * «Сообщения» (категория «Форум»): размеры сообщения и заголовка темы, длина
 * превью и окно редактирования. Подписи и подсказки написаны для администратора.
 *
 * @var array $settings нормализованные значения Settings::posts()
 */
$hasOld     = old('form') === 'posts';
$maxLength  = (int)old('max_length', (string)$settings['max_length']);
$minLength  = (int)old('min_length', (string)$settings['min_length']);
$titleMin   = (int)old('title_min_length', (string)$settings['title_min_length']);
$titleMax   = (int)old('title_max_length', (string)$settings['title_max_length']);
$excerpt    = (int)old('excerpt_length', (string)$settings['excerpt_length']);
$editWindow = (int)old('edit_window', (string)$settings['edit_window']);

$inputClass = 'w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white';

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
            <input class="<?= $inputClass ?>" id="max_length" type="number" name="max_length" value="<?= $maxLength ?>"
                   min="<?= (int)\App\Models\Settings::POST_MIN_MAX_LENGTH ?>"
                   max="<?= (int)\App\Models\Settings::POST_MAX_MAX_LENGTH ?>" required>
            <small class="text-xs/5 text-black/50">
                Предельная длина одного сообщения: и первого сообщения темы, и ответа, и отложенной публикации.
                Более длинный текст не принимается. Сейчас — <?= $maxLength ?> символов.
                Можно от <?= (int)\App\Models\Settings::POST_MIN_MAX_LENGTH ?> до <?= (int)\App\Models\Settings::POST_MAX_MAX_LENGTH ?> символов.
            </small>
        </div>

        <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
            <label class="text-xs/5 text-black/75 font-medium" for="min_length">Минимальный размер сообщения (символов)</label>
            <input class="<?= $inputClass ?>" id="min_length" type="number" name="min_length" value="<?= $minLength ?>"
                   min="<?= (int)\App\Models\Settings::POST_MIN_MIN_LENGTH ?>"
                   max="<?= (int)\App\Models\Settings::POST_MAX_MIN_LENGTH ?>" required>
            <small class="text-xs/5 text-black/50">
                Более короткий текст не принимается: 0 — без минимума, 2 — хотя бы пара символов.
                Сейчас — <?= $minLength ?> символов. Не больше максимального размера сообщения.
            </small>
        </div>

        <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
            <label class="text-xs/5 text-black/75 font-medium" for="title_min_length">Минимальная длина заголовка темы (символов)</label>
            <input class="<?= $inputClass ?>" id="title_min_length" type="number" name="title_min_length" value="<?= $titleMin ?>"
                   min="<?= (int)\App\Models\Settings::POST_MIN_TITLE_MIN_LENGTH ?>"
                   max="<?= (int)\App\Models\Settings::POST_MAX_TITLE_MIN_LENGTH ?>" required>
            <small class="text-xs/5 text-black/50">
                Короче этого заголовок темы не принимается. Сейчас — <?= $titleMin ?> символов.
                Не больше максимальной длины заголовка.
            </small>
        </div>

        <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
            <label class="text-xs/5 text-black/75 font-medium" for="title_max_length">Максимальная длина заголовка темы (символов)</label>
            <input class="<?= $inputClass ?>" id="title_max_length" type="number" name="title_max_length" value="<?= $titleMax ?>"
                   min="<?= (int)\App\Models\Settings::POST_MIN_TITLE_MAX_LENGTH ?>"
                   max="<?= (int)\App\Models\Settings::POST_MAX_TITLE_MAX_LENGTH ?>" required>
            <small class="text-xs/5 text-black/50">
                Предельная длина заголовка темы. Сейчас — <?= $titleMax ?> символов.
                Можно от <?= (int)\App\Models\Settings::POST_MIN_TITLE_MAX_LENGTH ?> до <?= (int)\App\Models\Settings::POST_MAX_TITLE_MAX_LENGTH ?> символов.
            </small>
        </div>

        <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
            <label class="text-xs/5 text-black/75 font-medium" for="excerpt_length">Длина превью сообщения (символов)</label>
            <input class="<?= $inputClass ?>" id="excerpt_length" type="number" name="excerpt_length" value="<?= $excerpt ?>"
                   min="<?= (int)\App\Models\Settings::POST_MIN_EXCERPT_LENGTH ?>"
                   max="<?= (int)\App\Models\Settings::POST_MAX_EXCERPT_LENGTH ?>" required>
            <small class="text-xs/5 text-black/50">
                Сколько символов текста сообщения показывается в карточке ленты на главной и в разделах.
                Сейчас — <?= $excerpt ?> символов. Можно от <?= (int)\App\Models\Settings::POST_MIN_EXCERPT_LENGTH ?> до <?= (int)\App\Models\Settings::POST_MAX_EXCERPT_LENGTH ?>.
            </small>
        </div>

        <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
            <label class="text-xs/5 text-black/75 font-medium" for="edit_window">Время для редактирования сообщения (минут)</label>
            <input class="<?= $inputClass ?>" id="edit_window" type="number" name="edit_window" value="<?= $editWindow ?>"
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