<?php
$isEdit = $role !== null;
$isAdminRole = $isEdit && ($role['name'] ?? '') === 'admin';
$oldPerms = old_array('perm');
$hasOld = $oldPerms !== [];
$defs = \App\Core\Gate::definitions();
?>
<nav class="breadcrumbs"><a href="<?= url('/admin/roles') ?>">Роли и права</a> <span>›</span> <?= $isEdit ? 'Редактирование' : 'Новая роль' ?></nav>
<h1 class="page-title"><?= $isEdit ? 'Редактировать роль' : 'Новая роль' ?></h1>

<section class="card form-card form-card--wide">
    <form method="post" action="<?= $isEdit ? url('/admin/roles/' . $role['id'] . '/edit') : url('/admin/roles/new') ?>">
        <?= csrf_field() ?>

        <div class="field">
            <label for="name">Системное имя</label>
            <?php if ($isEdit): ?>
                <input id="name" type="text" value="<?= e($role['name']) ?>" disabled>
                <small class="muted">Системное имя изменить нельзя — на него ссылаются пользователи.</small>
            <?php else: ?>
                <input id="name" type="text" name="name" value="<?= old('name') ?>" required
                       pattern="[a-z][a-z0-9_]{1,30}" placeholder="например, reviewer">
                <small class="muted">Латиница в нижнем регистре, цифры, подчёркивание; 2–31 символ.</small>
            <?php endif; ?>
        </div>

        <div class="field">
            <label for="label">Название</label>
            <input id="label" type="text" name="label" value="<?= old('label', $role['label'] ?? '') ?>" required minlength="2" maxlength="50">
        </div>

        <div class="field">
            <label for="position">Позиция (порядок в списках)</label>
            <input id="position" type="number" name="position" value="<?= old('position', (string)($role['position'] ?? 0)) ?>">
        </div>

        <?php foreach (\App\Core\Gate::GROUPS as $groupKey => $groupTitle): ?>
        <fieldset class="perm-group">
            <legend><?= e($groupTitle) ?></legend>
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
                <div class="perm-row">
                    <div class="perm-row__info">
                        <div class="perm-row__label"><?= e($def['label']) ?></div>
                        <div class="muted"><?= e($def['description']) ?></div>
                    </div>
                    <div class="perm-row__control">
                        <?php if ($def['type'] === 'level'): ?>
                            <select name="perm[<?= e($key) ?>]" <?= $locked ? 'disabled' : '' ?>>
                                <?php foreach (\App\Core\Gate::LEVELS as $value => $valueLabel): ?>
                                    <option value="<?= e($value) ?>" <?= $current === $value ? 'selected' : '' ?>><?= e($valueLabel) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <?php if ($locked): ?><input type="hidden" name="perm[<?= e($key) ?>]" value="all"><?php endif; ?>
                        <?php else: ?>
                            <input type="checkbox" name="perm[<?= e($key) ?>]" value="1"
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
            <p class="muted">Права доступа к админке у системной роли admin отключить нельзя — защита от потери управления форумом.</p>
        <?php endif; ?>
        <?php if (!$isEdit): ?>
            <p class="muted">Новая роль создаётся без прав — включите нужные явно.</p>
        <?php endif; ?>

        <div class="form-actions">
            <button class="btn btn--primary" type="submit"><?= $isEdit ? 'Сохранить' : 'Создать' ?></button>
            <a class="btn btn--ghost" href="<?= url('/admin/roles') ?>">Отмена</a>
        </div>
    </form>
</section>