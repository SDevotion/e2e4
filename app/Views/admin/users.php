<h1 class="page-title">Пользователи</h1>

<div class="card">
    <table class="admin-table">
        <thead>
        <tr><th>ID</th><th>Пользователь</th><th>E-mail</th><th>Регистрация</th><th>Роль</th><th>Статус</th><th>Действия</th></tr>
        </thead>
        <tbody>
        <?php foreach ($users as $u): $self = (int)$u['id'] === auth_id(); ?>
        <tr>
            <td><?= (int)$u['id'] ?></td>
            <td><b><?= e($u['username']) ?></b><?= $self ? ' <span class="muted">(вы)</span>' : '' ?></td>
            <td><?= e($u['email']) ?></td>
            <td class="muted"><?= format_date((int)$u['created_at']) ?></td>
            <td><span class="badge badge--role"><?= e(role_label($u['role'] ?? 'user')) ?></span></td>
            <td>
                <?php if (empty($u['is_blocked'])): ?>
                    <span class="badge badge--ok">активен</span>
                <?php else: ?>
                    <span class="badge badge--blocked">заблокирован</span>
                <?php endif; ?>
            </td>
            <td>
                <?php if ($self): ?>
                    <span class="muted">—</span>
                <?php else: ?>
                    <div class="row-actions">
                        <form method="post" action="<?= url('/admin/users/' . $u['id'] . '/role') ?>" class="inline-form">
                            <?= csrf_field() ?>
                            <select name="role">
                                <?php foreach ($roles as $r): ?>
                                    <option value="<?= e($r['name']) ?>" <?= ($u['role'] ?? 'user') === $r['name'] ? 'selected' : '' ?>>
                                        <?= e($r['label']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <button class="btn btn--ghost btn--sm" type="submit">OK</button>
                        </form>
                        <form method="post" action="<?= url('/admin/users/' . $u['id'] . '/block') ?>" class="inline-form">
                            <?= csrf_field() ?>
                            <button class="btn btn--sm <?= empty($u['is_blocked']) ? 'btn--danger' : 'btn--ghost' ?>" type="submit">
                                <?= empty($u['is_blocked']) ? 'Блок' : 'Разблок' ?>
                            </button>
                        </form>
                    </div>
                <?php endif; ?>
            </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>

<?= paginate_links($pagination) ?>
<p class="muted">Собственную роль и статус менять нельзя — защита от случайной потери доступа.</p>