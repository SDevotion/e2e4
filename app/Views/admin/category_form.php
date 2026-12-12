<?php $isEdit = $category !== null; ?>
<div class="flex items-center px-4 pb-4 justify-between">
    <h1 class="font-medium text-sm/5 text-black/75"><?= $isEdit ? 'Редактировать категорию' : 'Новая категория' ?></h1>
</div>

<section class="flex flex-col bg-white border border-zinc-200 rounded-xl shadow-sm shadow-zinc-200/60 w-full overflow-hidden">
    <form method="post" action="<?= $isEdit ? url('/admin/categories/' . $category['id'] . '/edit') : url('/admin/categories/new') ?>">
        <?= csrf_field() ?>
        <div class="flex flex-col p-4 border-b border-zinc-200">
            <input class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white" id="title" type="text" name="title" value="<?= old('title', $category['title'] ?? '') ?>" required minlength="2" maxlength="100" placeholder="Название">
        </div>
        <div class="flex flex-col p-4 border-b border-zinc-200">
            <input class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white" id="description" type="text" name="description" value="<?= old('description', $category['description'] ?? '') ?>" maxlength="300" placeholder="Описание">
        </div>
        <div class="flex flex-col p-4 border-b border-zinc-200">
            <input class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white" id="position" type="number" name="position" value="<?= old('position', (string)($category['position'] ?? 0)) ?>">
            <span class="text-xs/5 text-black/50 pt-4">Позиция (порядок сортировки)</span>
        </div>
        <div class="flex items-center gap-2 p-4">
            <button class="flex items-center gap-2 rounded-full bg-yellow-400 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:bg-yellow-500 hover:no-underline" type="submit"><?= $isEdit ? 'Сохранить' : 'Создать' ?></button>
            <a class="flex items-center gap-2 rounded-full border border-zinc-200 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:border-yellow-500" href="<?= url('/admin/categories') ?>">Отмена</a>
        </div>
    </form>
</section>