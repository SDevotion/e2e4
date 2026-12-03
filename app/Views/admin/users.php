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
                <?php if (!empty($u['is_blocked'])): ?>
                    <span class="badge badge--blocked">заблокирован</span>
                <?php elseif (!\App\Models\User::isActivated($u)): ?>
                    <span class="badge badge--blocked">не активирован</span>
                <?php else: ?>
                    <span class="badge badge--ok">активен</span>
                <?php endif; ?>
            </td>
            <td>
                <?php if ($self): ?>
                    <span class="muted">—</span>
                <?php else: ?>
                    <div class="row-actions">
                        <?php if (!\App\Models\User::isActivated($u)): ?>
                            <form method="post" action="<?= url('/admin/users/' . $u['id'] . '/activate') ?>" class="inline-form">
                                <?= csrf_field() ?>
                                <button class="btn btn--ghost btn--sm" type="submit">Активировать</button>
                            </form>
                        <?php endif; ?>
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
                        <form method="post" action="<?= url('/admin/users/' . $u['id'] . '/delete') ?>" class="inline-form"
                              onsubmit="return confirm('Удалить пользователя <?= e($u['username']) ?>? Вместе с ним безвозвратно удалятся его темы (<?= (int)($u['topics_count'] ?? 0) ?> шт.), сообщения (<?= (int)($u['posts_count'] ?? 0) ?> шт.) и все связанные данные. Действие необратимо.')">
                            <?= csrf_field() ?>
                            <button class="btn btn--danger btn--sm" type="submit">Удалить</button>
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
<p class="muted">Действия над собственным аккаунтом запрещены — защита от случайной потери доступа. Удаление пользователя каскадно удаляет его темы и сообщения.</p>