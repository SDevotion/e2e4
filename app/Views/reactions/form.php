<?php
/**
 * Создание/правка личной реакции.
 * @var array|null $reaction null при создании
 * @var array      $settings
 */
$r = $reaction;
$isEdit = $r !== null;
$hasOld = old('form') === 'reaction';
// old() уже экранирует — берём сырое значение, иначе e() ниже даст &quot; в поле.
$title = $hasOld ? \App\Core\Session::old('title') : ($r['title'] ?? '');
$isPublic = $hasOld ? old('is_public') === '1' : ($r === null || !empty($r['is_public']));
$action = $isEdit ? url('/reactions/' . $r['id'] . '/edit') : url('/reactions/new');
$inputCls = 'w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white';
?>
<div class="flex items-center px-4 pb-4"><h1 class="font-medium text-sm/5 text-black/75"><?= $isEdit ? 'Редактирование реакции' : 'Новая реакция' ?></h1></div>
<section class="flex flex-col bg-white border border-zinc-200 rounded-xl shadow-sm shadow-zinc-200/60 w-full overflow-hidden">
    <form method="post" action="<?= e($action) ?>" enctype="multipart/form-data">
        <?= csrf_field() ?>
        <input type="hidden" name="form" value="reaction">
        <?php if ($isEdit): ?>
            <div class="flex items-center gap-4 p-4 border-b border-zinc-200">
                <img src="<?= e(\App\Models\Reaction::url($r['id'], \App\Models\Reaction::version($r))) ?>" alt="<?= e($r['title']) ?>" width="48" height="48">
                <span class="text-xs/5 text-black/50"><?= e($r['ext']) ?> · <?= (int)$r['width'] ?>×<?= (int)$r['height'] ?></span>
            </div>
        <?php endif; ?>
        <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
            <label class="text-xs/5 text-black/75 font-medium" for="title">Название</label>
            <input class="<?= $inputCls ?>" id="title" type="text" name="title" value="<?= e($title) ?>" minlength="2" maxlength="40" required>
        </div>
        <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
            <label class="text-xs/5 text-black/75 font-medium" for="file">Изображение<?= $isEdit ? ' (необязательно — заменить)' : '' ?></label>
            <input class="text-xs/5 text-black/75" id="file" type="file" name="file" accept=".<?= e(implode(',.', $settings['formats'])) ?>" <?= $isEdit ? '' : 'required' ?>>
            <small class="text-xs/5 text-black/50">Форматы: <?= e(implode(', ', $settings['formats'])) ?>. До <?= (int)$settings['max_file_kb'] ?> КБ, не больше <?= (int)$settings['max_width'] ?>×<?= (int)$settings['max_height'] ?> px. Анимация GIF/WebP сохраняется.</small>
        </div>
        <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
            <label class="flex items-center gap-2 text-xs/5 text-black/75">
                <input class="cursor-pointer accent-yellow-500" type="checkbox" name="is_public" value="1" <?= $isPublic ? 'checked' : '' ?>>
                Публичная реакция
            </label>
            <small class="text-xs/5 text-black/50">Публичную могут использовать все пользователи; приватную — только вы.</small>
        </div>
        <div class="flex items-center gap-2 p-4">
            <button class="flex items-center gap-2 rounded-full bg-yellow-400 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:bg-yellow-500" type="submit"><?= $isEdit ? 'Сохранить' : 'Создать' ?></button>
            <a class="flex items-center gap-2 rounded-full border border-zinc-200 text-xs/5 px-4 py-2 font-medium text-black/75 hover:border-yellow-500" href="<?= url('/reactions') ?>">Отмена</a>
        </div>
    </form>
</section>