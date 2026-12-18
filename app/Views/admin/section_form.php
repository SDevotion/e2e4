<?php $isEdit = $section !== null; ?>
<div class="flex items-center px-4 pb-4 justify-between">
    <h1 class="font-medium text-sm/5 text-black/75"><?= $isEdit ? 'Редактировать раздел' : 'Новый раздел' ?></h1>
</div>

<section class="flex flex-col bg-white border border-zinc-200 rounded-xl shadow-sm shadow-zinc-200/60 w-full overflow-hidden">
    <form method="post" action="<?= $isEdit ? url('/admin/sections/' . $section['id'] . '/edit') : url('/admin/sections/new') ?>">
        <?= csrf_field() ?>
        <div class="flex flex-col p-4 border-b border-zinc-200">
            <select class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white" id="category_id" name="category_id" required>
                <option value="">— выберите —</option>
                <?php foreach ($categories as $cat): ?>
                    <option value="<?= (int)$cat['id'] ?>"
                        <?= old('category_id', (string)($section['category_id'] ?? '')) === (string)$cat['id'] ? 'selected' : '' ?>>
                        <?= e($cat['title']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="flex flex-col p-4 border-b border-zinc-200">
            <input class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white" id="title" type="text" name="title" value="<?= old('title', $section['title'] ?? '') ?>" required minlength="2" maxlength="100" placeholder="Название">
        </div>
        <div class="flex flex-col p-4 border-b border-zinc-200">
            <input class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white" id="description" type="text" name="description" value="<?= old('description', $section['description'] ?? '') ?>" maxlength="300" placeholder="Описание">
        </div>
        <div class="flex flex-col p-4 border-b border-zinc-200">
            <input class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white" id="position" type="number" name="position" value="<?= old('position', (string)($section['position'] ?? 0)) ?>">
            <span class="text-xs/5 text-black/50 pt-4">Позиция (порядок сортировки)</span>
        </div>
        <div class="flex items-center gap-2 p-4">
            <button class="flex items-center gap-2 rounded-full bg-yellow-400 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:bg-yellow-500 hover:no-underline" type="submit"><?= $isEdit ? 'Сохранить' : 'Создать' ?></button>
            <a class="flex items-center gap-2 rounded-full border border-zinc-200 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:border-yellow-500" href="<?= url('/admin/sections') ?>">Отмена</a>
        </div>
    </form>
</section>