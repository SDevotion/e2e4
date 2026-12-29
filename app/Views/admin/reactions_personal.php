<?php
/**
 * Вкладка «Личные реакции»: все личные реакции пользователей с автором,
 * публичностью, тумблером отображения и удалением.
 * @var array $rows       строки Reaction::personalAll() страницы
 * @var array $pagination items/total/page/pages
 */
?>
<div class="flex items-center px-4 pb-4 justify-between">
    <h1 class="font-medium text-sm/5 text-black/75">Личные реакции пользователей</h1>
</div>
<?= paginate_links($pagination) ?>
<section class="flex flex-col bg-white border border-zinc-200 rounded-xl shadow-sm shadow-zinc-200/60 w-full overflow-hidden">
    <?php if ($rows === []): ?>
        <p class="p-4 text-xs/5 text-black/50">Личных реакций пока нет.</p>
    <?php else: ?>
        <table class="admin-table">
            <thead>
                <tr>
                    <th scope="col">Иконка</th>
                    <th scope="col">Название</th>
                    <th scope="col">Автор</th>
                    <th scope="col">Доступ</th>
                    <th scope="col">Показ в списке</th>
                    <th scope="col">Действия</th>
                </tr>
            </thead>
            <?php foreach ($rows as $r): ?>
                <tr>
                    <td><img src="<?= e(\App\Models\Reaction::url($r['id'], \App\Models\Reaction::version($r))) ?>" alt="<?= e($r['title']) ?>" width="24" height="24" loading="lazy"></td>
                    <td><?= e($r['title']) ?></td>
                    <td><a class="text-yellow-600 hover:underline" href="<?= url('/user/' . (int)$r['owner_id']) ?>"><?= e($r['username'] !== '' ? $r['username'] : '—') ?></a></td>
                    <td><?= !empty($r['is_public']) ? 'публичная' : 'приватная' ?></td>
                    <td>
                        <form method="post" action="<?= url('/admin/reactions/' . $r['id'] . '/visibility') ?>" class="inline">
                            <?= csrf_field() ?>
                            <input type="hidden" name="visible" value="<?= empty($r['is_visible']) ? '1' : '0' ?>">
                            <input type="hidden" name="return" value="personal">
                            <label class="flex items-center gap-2 text-xs/5 text-black/75 cursor-pointer">
                                <input class="cursor-pointer accent-yellow-500" type="checkbox" <?= !empty($r['is_visible']) ? 'checked' : '' ?> onchange="this.form.submit()">
                                <?= !empty($r['is_visible']) ? 'показана' : 'скрыта' ?>
                            </label>
                            <noscript><button class="btn btn--ghost btn--sm" type="submit">Переключить</button></noscript>
                        </form>
                    </td>
                    <td class="whitespace-nowrap">
                        <a class="btn btn--ghost btn--sm" href="<?= url('/admin/reactions/' . $r['id'] . '/edit') ?>"><i class="fa-solid fa-pen"></i></a>
                        <form method="post" action="<?= url('/admin/reactions/' . $r['id'] . '/delete') ?>" class="inline"
                              <?= confirm_attr('Удалить личную реакцию «' . $r['title'] . '»? Все её отметки будут сняты.') ?>>
                            <?= csrf_field() ?>
                            <input type="hidden" name="return" value="personal">
                            <button class="btn btn--danger btn--sm" type="submit"><i class="fa-solid fa-trash"></i></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
        </table>
    <?php endif; ?>
</section>
<?= paginate_links($pagination) ?>