<div class="flex items-center px-4 pb-4 justify-between">
    <h1 class="font-medium text-sm/5 text-black/75">Пользователи</h1>
</div>

<div class="flex flex-col bg-white border border-zinc-200 rounded-xl shadow-sm shadow-zinc-200/60 w-full overflow-hidden">
    <table class="w-full table-auto border-collapse text-xs/5">
        <thead class="bg-zinc-50 border-b border-zinc-200">
            <tr>
                <th class="border-b border-zinc-200 p-4 text-left font-medium text-black/50">ID</th>
                <th class="border-b border-zinc-200 p-4 text-left font-medium text-black/50">Пользователь</th>
                <th class="border-b border-zinc-200 p-4 text-left font-medium text-black/50">E-mail</th>
                <th class="border-b border-zinc-200 p-4 text-left font-medium text-black/50">Регистрация</th>
                <th class="border-b border-zinc-200 p-4 text-left font-medium text-black/50">Роль</th>
                <th class="border-b border-zinc-200 p-4 text-left font-medium text-black/50">Статус</th>
                <th class="border-b border-zinc-200 p-4 text-left font-medium text-black/50">Действия</th>
            </tr>
        </thead>
        <tbody class="bg-white">
        <?php foreach ($users as $u): $self = (int)$u['id'] === auth_id(); ?>
        <tr class="not-last:border-b not-last:border-zinc-200">
            <td class="p-4 text-left text-black/75"><?= (int)$u['id'] ?></td>
            <td class="p-4 text-left text-black/75">
                <span class="font-medium"><?= e($u['username']) ?></span>
                <?= $self ? ' <span class="text-xs/5 text-black/50">(вы)</span>' : '' ?></td>
            <td class="p-4 text-left text-black/75"><?= !empty($u['anonymized']) ? '—' : e($u['email']) ?></td>
            <td class="p-4 text-left text-black/75"><?= format_date((int)$u['created_at']) ?></td>
            <td class="p-4 text-left text-black/75"><span class="font-medium"><?= e(role_label($u['role'] ?? 'user')) ?></span></td>
            <td class="p-4 text-left text-black/75">
                <?php if (!empty($u['is_blocked'])): ?>
                    <span class="font-medium text-red-400">Заблокирован</span>
                <?php elseif (!\App\Models\User::isActivated($u)): ?>
                    <span class="text-red-400">Не активирован</span>
                <?php else: ?>
                    <span class="text-green-600">Активирован</span>
                <?php endif; ?>
            </td>
            <td class="p-4 text-left text-black/75">
                <?php if ($self): ?>
                    <span>—</span>
                <?php else: ?>
                    <div class="flex gap-2 items-center">
                        <?php if (!\App\Models\User::isActivated($u)): ?>
                            <form method="post" action="<?= url('/admin/users/' . $u['id'] . '/activate') ?>" class="flex gap-2 items-center">
                                <?= csrf_field() ?>
                                <button class="flex rounded-full bg-yellow-400 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:bg-yellow-500 hover:no-underline" type="submit">Активировать</button>
                            </form>
                        <?php endif; ?>
                        <form method="post" action="<?= url('/admin/users/' . $u['id'] . '/role') ?>" class="flex gap-2 items-center" data-role-fallback>
                            <?= csrf_field() ?>
                            <select class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white" name="role">
                                <?php foreach ($roles as $r): ?>
                                    <option value="<?= e($r['name']) ?>" <?= ($u['role'] ?? 'user') === $r['name'] ? 'selected' : '' ?>>
                                        <?= e($r['label']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <button class="flex items-center gap-2 rounded-full border border-zinc-200 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:border-yellow-500" type="submit">OK</button>
                        </form>
                        <button type="button" hidden
                                class="flex items-center gap-2 rounded-full border border-zinc-200 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:border-yellow-500"
                                data-role-open
                                data-role-action="<?= url('/admin/users/' . $u['id'] . '/role') ?>"
                                data-role-user="<?= e($u['username']) ?>"
                                data-role-current="<?= e($u['role'] ?? 'user') ?>">Роль</button>
                        <form method="post" action="<?= url('/admin/users/' . $u['id'] . '/block') ?>" class="flex gap-2 items-center">
                            <?= csrf_field() ?>
                            <button class="flex items-center gap-2 rounded-full border border-zinc-200 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:border-yellow-500" type="submit">
                                <?= empty($u['is_blocked']) ? 'Заблокировать' : 'Разблокировать' ?>
                            </button>
                        </form>
                        <form method="post" action="<?= url('/admin/users/' . $u['id'] . '/delete') ?>" class="flex gap-2 items-center" data-delete-fallback
                              onsubmit="return confirm('Применить действие к пользователю <?= e($u['username']) ?>? Режим выбирается в списке.')">
                            <?= csrf_field() ?>
                            <select name="mode" class="bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white">
                                <option value="anonymize">Анонимизировать</option>
                                <option value="purge">Удалить с контентом</option>
                            </select>
                            <button class="flex items-center gap-2 rounded-full border border-zinc-200 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:border-yellow-500" type="submit">OK</button>
                        </form>
                        <button type="button" hidden
                                class="flex items-center gap-2 rounded-full border border-zinc-200 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:border-yellow-500"
                                data-delete-open
                                data-delete-action="<?= url('/admin/users/' . $u['id'] . '/delete') ?>"
                                data-delete-user="<?= e($u['username']) ?>"
                                data-delete-topics="<?= (int)($u['topics_count'] ?? 0) ?>"
                                data-delete-posts="<?= (int)($u['posts_count'] ?? 0) ?>">Удалить</button>
                    </div>
                <?php endif; ?>
            </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>

<?= paginate_links($pagination) ?>
<p class="p-4 text-xs/5 text-black/50">Действия над собственным аккаунтом запрещены — защита от случайной потери доступа. «Анонимизировать» обезличивает данные, сохраняя контент; «Удалить с контентом» каскадно убирает темы и сообщения (тела в корзине 7 дней).</p>

<?= \App\Core\View::partial('partials/admin/role-modal', ['roles' => $roles]) ?>

<?= \App\Core\View::partial('partials/admin/delete-modal') ?>