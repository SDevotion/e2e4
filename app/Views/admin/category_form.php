<?php $isEdit = $category !== null; ?>
<nav class="breadcrumbs"><a href="<?= url('/admin/categories') ?>">Категории</a> <span>›</span> <?= $isEdit ? 'Редактирование' : 'Новая категория' ?></nav>
<h1 class="page-title"><?= $isEdit ? 'Редактировать категорию' : 'Новая категория' ?></h1>

<section class="card form-card form-card--wide">
    <form method="post" action="<?= $isEdit ? url('/admin/categories/' . $category['id'] . '/edit') : url('/admin/categories/new') ?>">
        <?= csrf_field() ?>
        <div class="field">
            <label for="title">Название</label>
            <input id="title" type="text" name="title" value="<?= old('title', $category['title'] ?? '') ?>" required minlength="2" maxlength="100">
        </div>
        <div class="field">
            <label for="description">Описание</label>
            <input id="description" type="text" name="description" value="<?= old('description', $category['description'] ?? '') ?>" maxlength="300">
        </div>
        <div class="field">
            <label for="position">Позиция (порядок сортировки)</label>
            <input id="position" type="number" name="position" value="<?= old('position', (string)($category['position'] ?? 0)) ?>">
        </div>
        <div class="form-actions">
            <button class="btn btn--primary" type="submit"><?= $isEdit ? 'Сохранить' : 'Создать' ?></button>
            <a class="btn btn--ghost" href="<?= url('/admin/categories') ?>">Отмена</a>
        </div>
    </form>
</section>