<div class="flex items-center px-4 pb-4 justify-between">
    <h1 class="font-medium text-sm/5 text-black/75">Роли и права</h1>
    <a class="flex items-center gap-2 rounded-full bg-yellow-400 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer ml-auto hover:bg-yellow-500 hover:no-underline" href="<?= url('/admin/roles/new') ?>"><i class="fa-solid fa-plus"></i>Новая роль</a>
</div>

<div class="flex flex-col bg-white border border-zinc-200 rounded-xl shadow-sm shadow-zinc-200/60 w-full overflow-hidden">
    <table class="w-full table-auto border-collapse text-xs/5">
        <thead class="bg-zinc-50 border-b border-zinc-200">
            <tr>
                <th class="border-b border-zinc-200 p-4 text-left font-medium text-black/50">ID</th>
                <th class="border-b border-zinc-200 p-4 text-left font-medium text-black/50">Системное имя</th>
                <th class="border-b border-zinc-200 p-4 text-left font-medium text-black/50">Название</th>
                <th class="border-b border-zinc-200 p-4 text-left font-medium text-black/50">Позиция</th>
                <th class="border-b border-zinc-200 p-4 text-left font-medium text-black/50">Активных прав</th>
                <th class="border-b border-zinc-200 p-4 text-left font-medium text-black/50">Пользователей</th>
                <th class="border-b border-zinc-200 p-4 text-left font-medium text-black/50">Действия</th>
            </tr>
        </thead>
        <tbody class="bg-white">
        <?php foreach ($roles as $role):
            $active = 0;
            foreach ($role['permissions'] ?? [] as $value) {
                if ($value === true || (is_string($value) && $value !== 'none')) $active++;
            }
        ?>
        <tr class="not-last:border-b not-last:border-zinc-200">
            <td class="p-4 text-left text-black/75"><?= (int)$role['id'] ?></td>
            <td class="p-4 text-left text-black/75">
                <span class="font-medium"><?= e($role['name']) ?></span>
            </td>
            <td class="p-4 text-left text-black/75">
                <span class="font-medium"><?= e($role['label']) ?></span>
                <?php if (!empty($role['is_system'])): ?>
                    <span class="block text-xs/5 text-red-400">Системная роль</span>
                <?php endif; ?>
            </td>
            <td class="p-4 text-left text-black/75"><?= (int)($role['position'] ?? 0) ?></td>
            <td class="p-4 text-left text-black/75"><?= $active ?> / <?= count(\App\Core\Gate::definitions()) ?></td>
            <td class="p-4 text-left text-black/75"><?= (int)($counts[$role['name']] ?? 0) ?></td>
            <td class="p-4 text-left text-black/75">
                <div class="flex gap-2 items-center">
                    <a class="flex items-center gap-2 rounded-full border border-zinc-200 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:border-yellow-500" href="<?= url('/admin/roles/' . $role['id'] . '/edit') ?>">Изменить</a>
                    <?php if (empty($role['is_system'])): ?>
                        <form method="post" action="<?= url('/admin/roles/' . $role['id'] . '/delete') ?>" class="flex gap-2 items-center"
                              onsubmit="return confirm('Удалить роль?')">
                            <?= csrf_field() ?>
                            <button class="flex items-center gap-2 rounded-full border border-zinc-200 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:border-yellow-500" type="submit">Удалить</button>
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
<p class="p-4 text-xs/5 text-black/50">Системные роли удалить нельзя. Роль, в которой есть пользователи, удалить нельзя — сначала переведите людей в другую роль.</p>