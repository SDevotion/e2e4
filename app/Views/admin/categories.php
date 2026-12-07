<div class="page-head">
    <h1 class="page-title">Категории</h1>
    <a class="btn btn--primary" href="<?= url('/admin/categories/new') ?>"><i class="fa-solid fa-plus"></i> Добавить</a>
</div>

<div class="card">
    <?php if (!$categories): ?>
        <div class="empty">Категорий пока нет.</div>
    <?php else: ?>
    <table class="admin-table">
        <thead>
        <tr><th>ID</th><th>Название</th><th>Описание</th><th>Позиция</th><th>Разделов</th><th>Действия</th></tr>
        </thead>
        <tbody>
        <?php foreach ($categories as $category): ?>
        <tr>
            <td><?= (int)$category['id'] ?></td>
            <td><b><?= e($category['title']) ?></b></td>
            <td class="muted"><?= e($category['description'] ?? '') ?></td>
            <td><?= (int)($category['position'] ?? 0) ?></td>
            <td><?= (int)($counts[(int)$category['id']] ?? 0) ?></td>
            <td>
                <div class="row-actions">
                    <a class="btn btn--ghost btn--sm" href="<?= url('/admin/categories/' . $category['id'] . '/edit') ?>">Изменить</a>
                    <form method="post" action="<?= url('/admin/categories/' . $category['id'] . '/delete') ?>" class="inline-form"
                          onsubmit="return confirm('Удалить категорию?')">
                        <?= csrf_field() ?>
                        <button class="btn btn--danger btn--sm" type="submit">Удалить</button>
                    </form>
                </div>
            </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>
</div>

<?= paginate_links($pagination) ?>
