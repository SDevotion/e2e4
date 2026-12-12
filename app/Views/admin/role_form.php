<?php
$isEdit = $role !== null;
$isAdminRole = $isEdit && ($role['name'] ?? '') === 'admin';
$oldPerms = old_array('perm');
$hasOld = $oldPerms !== [];
$defs = \App\Core\Gate::definitions();
?>
<div class="flex items-center px-4 pb-4 justify-between">
    <h1 class="font-medium text-sm/5 text-black/75"><?= $isEdit ? 'Редактировать роль' : 'Новая роль' ?></h1>
</div>

<section class="flex flex-col bg-white border border-zinc-200 rounded-xl shadow-sm shadow-zinc-200/60 w-full overflow-hidden mb-4">
    <form method="post" action="<?= $isEdit ? url('/admin/roles/' . $role['id'] . '/edit') : url('/admin/roles/new') ?>">
        <?= csrf_field() ?>

        <div class="flex flex-col p-4 border-b border-zinc-200">
            <?php if ($isEdit): ?>
                <input class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white" id="name" type="text" value="<?= e($role['name']) ?>" disabled>
                <span class="text-xs/5 text-black/50 pt-4">Системное имя изменить нельзя — на него ссылаются пользователи</span>
            <?php else: ?>
                <input class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white" id="name" type="text" name="name" value="<?= old('name') ?>" required
                       pattern="[a-z][a-z0-9_]{1,30}" placeholder="Системное имя (например, reviewer)">
                <span class="text-xs/5 text-black/50 pt-4">Латиница в нижнем регистре, цифры, подчёркивание. От 2 до 31 символа</span>
            <?php endif; ?>
        </div>

        <div class="flex flex-col p-4 border-b border-zinc-200">
            <input class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white" id="label" type="text" name="label" value="<?= old('label', $role['label'] ?? '') ?>" required minlength="2" maxlength="50" placeholder="Название">
        </div>

        <div class="flex flex-col p-4 border-b border-zinc-200">
            <input class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white" id="position" type="number" name="position" value="<?= old('position', (string)($role['position'] ?? 0)) ?>">
            <span class="text-xs/5 text-black/50 pt-4">Позиция (порядок в списке)</span>
        </div>

        <?php foreach (\App\Core\Gate::GROUPS as $groupKey => $groupTitle): ?>
        <fieldset class="border border-zinc-200 m-4 rounded-xl">
            <legend class="mx-4 px-2 py-1 text-xs/5 text-black/75 font-medium uppercase bg-zinc-200 rounded-sm"><?= e($groupTitle) ?></legend>
            <?php foreach ($defs as $key => $def): ?>
                <?php
                if ($def['group'] !== $groupKey) continue;
                $locked = $isAdminRole && $def['group'] === 'admin';
                if ($def['type'] === 'level') {
                    $current = $hasOld ? (string)($oldPerms[$key] ?? 'none') : (string)($role['permissions'][$key] ?? 'none');
                    if ($locked) $current = 'all';
                } else {
                    $current = $hasOld ? !empty($oldPerms[$key]) : !empty($role['permissions'][$key]);
                    if ($locked) $current = true;
                }
                ?>
                <div class="flex justify-between gap-4 items-center p-4 not-last:border-b not-last:border-dashed not-last:border-zinc-200">
                    <div class="flex flex-col">
                        <div class="text-xs/5 text-black/75 font-medium"><?= e($def['label']) ?></div>
                        <div class="text-xs/5 text-black/50"><?= e($def['description']) ?></div>
                    </div>
                    <div class="shrink">
                        <?php if ($def['type'] === 'level'): ?>
                            <select class="min-w-20 w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white" name="perm[<?= e($key) ?>]" <?= $locked ? 'disabled' : '' ?>>
                                <?php foreach (\App\Core\Gate::LEVELS as $value => $valueLabel): ?>
                                    <option value="<?= e($value) ?>" <?= $current === $value ? 'selected' : '' ?>><?= e($valueLabel) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <?php if ($locked): ?><input type="hidden" name="perm[<?= e($key) ?>]" value="all"><?php endif; ?>
                        <?php else: ?>
                            <input class="w-5 h-5 cursor-pointer accent-yellow-500" type="checkbox" name="perm[<?= e($key) ?>]" value="1"
                                   <?= $current ? 'checked' : '' ?> <?= $locked ? 'disabled' : '' ?>
                                   title="<?= e($def['label']) ?>">
                            <?php if ($locked): ?><input type="hidden" name="perm[<?= e($key) ?>]" value="1"><?php endif; ?>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </fieldset>
        <?php endforeach; ?>

        <?php if ($isAdminRole): ?>
            <p class="text-xs/5 text-red-400 p-4 border border-red-200 bg-red-50 m-4 rounded-xl">Права доступа к панели администрации у системной роли <span class="font-medium">admin</span> отключить нельзя — защита от потери управления форумом.</p>
        <?php endif; ?>
        <?php if (!$isEdit): ?>
            <p class="text-xs/5 text-red-400 p-4 border border-red-200 bg-red-50 m-4 rounded-xl">Новая роль создаётся без прав — включите нужные явно.</p>
        <?php endif; ?>

        <div class="flex items-center gap-2 p-4 border-t border-zinc-200">
            <button class="flex items-center gap-2 rounded-full bg-yellow-400 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:bg-yellow-500 hover:no-underline" type="submit"><?= $isEdit ? 'Сохранить' : 'Создать' ?></button>
            <a class="flex items-center gap-2 rounded-full border border-zinc-200 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:border-yellow-500" href="<?= url('/admin/roles') ?>">Отмена</a>
        </div>
    </form>
</section>