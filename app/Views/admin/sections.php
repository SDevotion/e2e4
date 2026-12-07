<div class="page-head">
    <h1 class="page-title">Разделы</h1>
    <a class="btn btn--primary" href="<?= url('/admin/sections/new') ?>"><i class="fa-solid fa-plus"></i> Добавить</a>
</div>

<div class="card">
    <?php if (!$sections): ?>
        <div class="empty">Разделов пока нет.</div>
    <?php else: ?>
    <table class="admin-table">
        <thead>
        <tr><th>ID</th><th>Название</th><th>Категория</th><th>Позиция</th><th>Тем</th><th>Действия</th></tr>
        </thead>
        <tbody>
        <?php foreach ($sections as $section): ?>
        <tr>
            <td><?= (int)$section['id'] ?></td>
            <td>
                <b><?= e($section['title']) ?></b>
                <div class="muted"><?= e($section['description'] ?? '') ?></div>
            </td>
            <td><?= e($categories[(int)$section['category_id']]['title'] ?? '—') ?></td>
            <td><?= (int)($section['position'] ?? 0) ?></td>
            <td><?= (int)($stats[(int)$section['id']]['topics'] ?? 0) ?></td>
            <td>
                <div class="row-actions">
                    <a class="btn btn--ghost btn--sm" href="<?= url('/admin/sections/' . $section['id'] . '/edit') ?>">Изменить</a>
                    <form method="post" action="<?= url('/admin/sections/' . $section['id'] . '/delete') ?>" class="inline-form"
                          onsubmit="return confirm('Удалить раздел?')">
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
