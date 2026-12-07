<div class="page-head">
    <h1 class="page-title">Роли и права</h1>
    <a class="btn btn--primary" href="<?= url('/admin/roles/new') ?>"><i class="fa-solid fa-plus"></i> Новая роль</a>
</div>

<div class="card">
    <table class="admin-table">
        <thead>
        <tr><th>ID</th><th>Системное имя</th><th>Название</th><th>Позиция</th><th>Активных прав</th><th>Пользователей</th><th>Действия</th></tr>
        </thead>
        <tbody>
        <?php foreach ($roles as $role):
            $active = 0;
            foreach ($role['permissions'] ?? [] as $value) {
                if ($value === true || (is_string($value) && $value !== 'none')) $active++;
            }
        ?>
        <tr>
            <td><?= (int)$role['id'] ?></td>
            <td><span class="role-name"><?= e($role['name']) ?></span></td>
            <td>
                <b><?= e($role['label']) ?></b>
                <?php if (!empty($role['is_system'])): ?><span class="badge">системная</span><?php endif; ?>
            </td>
            <td><?= (int)($role['position'] ?? 0) ?></td>
            <td><?= $active ?> / <?= count(\App\Core\Gate::definitions()) ?></td>
            <td><?= (int)($counts[$role['name']] ?? 0) ?></td>
            <td>
                <div class="row-actions">
                    <a class="btn btn--ghost btn--sm" href="<?= url('/admin/roles/' . $role['id'] . '/edit') ?>">Изменить</a>
                    <?php if (empty($role['is_system'])): ?>
                        <form method="post" action="<?= url('/admin/roles/' . $role['id'] . '/delete') ?>" class="inline-form"
                              onsubmit="return confirm('Удалить роль?')">
                            <?= csrf_field() ?>
                            <button class="btn btn--danger btn--sm" type="submit">Удалить</button>
                        </form>
                    <?php endif; ?>
                </div>
            </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>

<?= paginate_links($pagination) ?>
<p class="muted">Системные роли удалить нельзя. Роль, в которой есть пользователи, удалить нельзя — сначала переведите людей в другую роль.</p>
