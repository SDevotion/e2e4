<?php
/**
 * «Мои реакции»: личные реакции текущего пользователя.
 * @var array $reactions Reaction::personalFor()
 * @var array $usage     map id => число отметок
 * @var int   $limit     Settings personal_limit
 * @var array $settings
 * @var bool  $canManage право reaction.personal: создание/правка/удаление; без него — просмотр
 */
$canManage = !empty($canManage);
?>
<div class="flex items-center px-4 pb-4 justify-between">
    <h1 class="font-medium text-sm/5 text-black/75">Мои реакции</h1>
    <?php if ($canManage && count($reactions) < $limit): ?>
        <a class="flex items-center gap-2 rounded-full bg-yellow-400 text-xs/5 px-4 py-2 font-medium text-black/75 hover:bg-yellow-500" href="<?= url('/reactions/new') ?>"><i class="fa-solid fa-plus"></i> Создать</a>
    <?php elseif ($canManage): ?>
        <span class="text-xs/5 text-black/50">Лимит: <?= (int)$limit ?> — удалите что-нибудь, чтобы создать новое</span>
    <?php endif; ?>
    <?php if (!$canManage): ?>
        <span class="text-xs/5 text-black/50">Право личных реакций отозвано — доступен только просмотр</span>
    <?php endif; ?>
</div>
<section class="flex flex-col bg-white border border-zinc-200 rounded-xl shadow-sm shadow-zinc-200/60 w-full overflow-hidden">
    <?php if ($reactions === []): ?>
        <p class="p-4 text-xs/5 text-black/50">У вас пока нет личных реакций. Публичные смогут использовать все, приватные — только вы.</p>
    <?php else: ?>
        <?php foreach ($reactions as $r): ?>
            <div class="flex items-center gap-4 p-4 not-last:border-b not-last:border-zinc-200">
                <img src="<?= e(\App\Models\Reaction::url($r['id'], \App\Models\Reaction::version($r))) ?>" alt="<?= e($r['title']) ?>" width="32" height="32" loading="lazy">
                <span class="text-xs/5 text-black/75 font-medium"><?= e($r['title']) ?></span>
                <span class="badge badge--role"><?= !empty($r['is_public']) ? 'публичная' : 'приватная' ?></span>
                <?php if (empty($r['is_visible'])): ?><span class="text-xs/5 text-red-400">скрыта администратором</span><?php endif; ?>
                <span class="text-xs/5 text-black/50 ml-auto">использований: <?= (int)($usage[$r['id']] ?? 0) ?></span>
                <?php if ($canManage): ?>
                    <a class="btn btn--ghost btn--sm" href="<?= url('/reactions/' . $r['id'] . '/edit') ?>"><i class="fa-solid fa-pen"></i></a>
                    <form method="post" action="<?= url('/reactions/' . $r['id'] . '/delete') ?>" class="inline"
                          <?= confirm_attr('Удалить реакцию «' . $r['title'] . '»? Все её отметки на сообщениях будут сняты.') ?>>
                        <?= csrf_field() ?>
                        <button class="btn btn--danger btn--sm" type="submit"><i class="fa-solid fa-trash"></i></button>
                    </form>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
</section>