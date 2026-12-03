<?php $isEdit = $section !== null; ?>
<nav class="breadcrumbs"><a href="<?= url('/admin/sections') ?>">Разделы</a> <span>›</span> <?= $isEdit ? 'Редактирование' : 'Новый раздел' ?></nav>
<h1 class="page-title"><?= $isEdit ? 'Редактировать раздел' : 'Новый раздел' ?></h1>

<section class="card form-card form-card--wide">
    <form method="post" action="<?= $isEdit ? url('/admin/sections/' . $section['id'] . '/edit') : url('/admin/sections/new') ?>">
        <?= csrf_field() ?>
        <div class="field">
            <label for="category_id">Категория</label>
            <select id="category_id" name="category_id" required>
                <option value="">— выберите —</option>
                <?php foreach ($categories as $cat): ?>
                    <option value="<?= (int)$cat['id'] ?>"
                        <?= old('category_id', (string)($section['category_id'] ?? '')) === (string)$cat['id'] ? 'selected' : '' ?>>
                        <?= e($cat['title']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label for="title">Название</label>
            <input id="title" type="text" name="title" value="<?= old('title', $section['title'] ?? '') ?>" required minlength="2" maxlength="100">
        </div>
        <div class="field">
            <label for="description">Описание</label>
            <input id="description" type="text" name="description" value="<?= old('description', $section['description'] ?? '') ?>" maxlength="300">
        </div>
        <div class="field">
            <label for="position">Позиция (порядок сортировки)</label>
            <input id="position" type="number" name="position" value="<?= old('position', (string)($section['position'] ?? 0)) ?>">
        </div>
        <div class="form-actions">
            <button class="btn btn--primary" type="submit"><?= $isEdit ? 'Сохранить' : 'Создать' ?></button>
            <a class="btn btn--ghost" href="<?= url('/admin/sections') ?>">Отмена</a>
        </div>
    </form>
</section>