<?php
/**
 * Правка реакции (глобальной или личной — админом).
 * @var array $reaction
 * @var array $settings
 */
$r = $reaction;
$inputCls  = 'w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white';
$back = $r['owner_id'] > 0 ? '/admin/reactions/personal' : '/admin/reactions';
$ownerName = $r['owner_id'] > 0 ? (\App\Models\User::find($r['owner_id'])['username'] ?? '—') : '';
// old() берём только у своей формы: иначе чужой фейл подставит своё название.
$hasOld = old('form') === 'reaction_edit';
$isGlobal = (int)$r['owner_id'] === 0;
?>
<div class="flex items-center px-4 pb-4 justify-between">
    <h1 class="font-medium text-sm/5 text-black/75">Редактирование реакции<?= $r['owner_id'] > 0 ? ' (личная, автор: ' . e($ownerName) . ')' : '' ?></h1>
</div>
<section class="flex flex-col bg-white border border-zinc-200 rounded-xl shadow-sm shadow-zinc-200/60 w-full overflow-hidden">
    <form method="post" action="<?= url('/admin/reactions/' . $r['id'] . '/edit') ?>" enctype="multipart/form-data">
        <?= csrf_field() ?>
        <div class="flex items-center gap-4 p-4 border-b border-zinc-200">
            <img src="<?= e(\App\Models\Reaction::url($r['id'], \App\Models\Reaction::version($r))) ?>" alt="<?= e($r['title']) ?>" width="48" height="48">
            <span class="text-xs/5 text-black/50"><?= e($r['ext']) ?> · <?= (int)$r['width'] ?>×<?= (int)$r['height'] ?> · <?= (int)ceil($r['size'] / 1024) ?> КБ</span>
        </div>
        <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
            <label class="text-xs/5 text-black/75 font-medium" for="title">Название</label>
            <input class="<?= $inputCls ?>" id="title" type="text" name="title" value="<?= $hasOld ? old('title') : e($r['title']) ?>" minlength="2" maxlength="40" required>
        </div>
        <?php if ($isGlobal): ?>
            <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
                <label class="text-xs/5 text-black/75 font-medium" for="position">Позиция</label>
                <input class="<?= $inputCls ?>" id="position" type="number" name="position" value="<?= $hasOld ? old('position') : (int)$r['position'] ?>" min="0" max="1000">
                <small class="text-xs/5 text-black/50">Порядок в общем каталоге. У личных реакций позиции нет — они идут по времени создания.</small>
            </div>
        <?php endif; ?>
        <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
            <label class="flex items-center gap-2 text-xs/5 text-black/75">
                <input class="cursor-pointer accent-yellow-500" type="checkbox" name="is_visible" value="1" <?= ($hasOld ? old('is_visible') : (!empty($r['is_visible']) ? '1' : '0')) === '1' ? 'checked' : '' ?>>
                Показывать в списке доступных
            </label>
        </div>
        <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
            <label class="text-xs/5 text-black/75 font-medium" for="file">Заменить изображение (необязательно)</label>
            <input class="text-xs/5 text-black/75" id="file" type="file" name="file" accept=".<?= e(implode(',.', $settings['formats'])) ?>">
            <small class="text-xs/5 text-black/50">До <?= (int)$settings['max_file_kb'] ?> КБ, не больше <?= (int)$settings['max_width'] ?>×<?= (int)$settings['max_height'] ?> px. Форматы: <?= e(implode(', ', $settings['formats'])) ?>.</small>
        </div>
        <div class="flex items-center gap-2 p-4">
            <button class="flex items-center gap-2 rounded-full bg-yellow-400 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:bg-yellow-500" type="submit">Сохранить</button>
            <a class="flex items-center gap-2 rounded-full border border-zinc-200 text-xs/5 px-4 py-2 font-medium text-black/75 hover:border-yellow-500" href="<?= url($back) ?>">Отмена</a>
        </div>
    </form>
</section>