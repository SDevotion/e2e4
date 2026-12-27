<?php
/** @var array|null $user */
/** @var int $unread */
/** @var array $crumbs цепочка крошек (App\ViewModels\Breadcrumbs) */
$user   = $user ?? null;
$unread = (int)($unread ?? 0);
$crumbs = $crumbs ?? [];
?>
<header class="bg-white border-b border-zinc-200">
    <div class="flex items-center justify-between gap-4 px-4 max-w-340 h-20 m-auto">

        <a class="text-lg/5 font-semibold text-black/75" href="<?= url('/') ?>">
            <span class="whitespace-nowrap">Форум</span>
        </a>

        <?php if ($user !== null): ?>
            <div class="flex items-center gap-2">
                <a class="relative flex rounded-full bg-zinc-200 px-4 py-2 gap-2 hover:bg-zinc-300 hover:no-underline" href="<?= url('/unread') ?>">
                    <span class="text-xs/5 font-medium text-black/75">Непрочитанные</span>
                    <?php if ($unread > 0): ?>
                        <span class="absolute top-0 right-0 flex size-2">
                            <span class="absolute inline-flex h-full w-full animate-ping rounded-full bg-red-400 opacity-75"></span>
                            <span class="relative inline-flex size-2 rounded-full bg-red-500"></span>
                        </span>
                    <?php endif; ?>
                </a>
                <?php if (can('scheduled.create')
                    || can_for('scheduled.edit', (int)$user['id'])
                    || can_for('scheduled.publish', (int)$user['id'])
                    || can_for('scheduled.delete', (int)$user['id'])): ?>
                    <a class="flex rounded-full bg-zinc-200 px-4 py-2 gap-2 hover:bg-zinc-300 hover:no-underline" href="<?= url('/scheduled') ?>">
                        <span class="text-xs/5 font-medium text-black/75">Отложенные</span>
                    </a>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <div class="flex items-center gap-2">
            <?php if ($user === null): ?>
                <a class="flex rounded-full border border-zinc-200 text-xs/5 px-4 py-2 font-medium text-black/75 hover:no-underline hover:border-yellow-500" href="<?= url('/login') ?>" data-auth-open="login">Войти</a>
                <a class="flex rounded-full bg-yellow-400 text-xs/5 px-4 py-2 font-medium text-black/75 hover:bg-yellow-500 hover:no-underline" href="<?= url('/register') ?>" data-auth-open="register">Регистрация</a>
            <?php else: ?>
                <details class="relative border border border-zinc-200 rounded-full cursor-pointer hover:border-yellow-500 open:border-yellow-500" data-dropdown>
                    <summary class="flex items-center gap-2 px-4 py-2">
                        <span class="text-xs/5 font-medium text-black/75"><?= e($user['username']) ?></span>
                        <i class="fa-solid fa-caret-down text-black/75 text-xs/5" aria-hidden="true"></i>
                    </summary>
                    <div class="absolute right-0 mt-2 z-60 min-w-50 bg-white border border-zinc-200 rounded-xl shadow-sm shadow-zinc-200/60 overflow-hidden">
                        <a class="flex w-full cursor-pointer items-center gap-2 px-4 py-2 text-black/75 text-xs/5 font-normal hover:bg-zinc-100 not-last:border-b not-last:border-zinc-200" href="<?= url('/profile') ?>"><i class="fa-solid fa-user"></i>Мой профиль</a>
                        <?php if (can('reaction.personal') && \App\Models\Settings::reactions()['enabled']): ?>
                            <a class="flex w-full cursor-pointer items-center gap-2 px-4 py-2 text-black/75 text-xs/5 font-normal hover:bg-zinc-100 not-last:border-b not-last:border-zinc-200" href="<?= url('/reactions') ?>"><i class="fa-regular fa-face-smile"></i>Мои реакции</a>
                        <?php endif; ?>
                        <?php if (can('admin.access')): ?>
                            <a class="flex w-full cursor-pointer items-center gap-2 px-4 py-2 text-black/75 text-xs/5 font-normal hover:bg-zinc-100 not-last:border-b not-last:border-zinc-200" href="<?= url('/admin') ?>"><i class="fa-solid fa-gear"></i>Панель администрации</a>
                        <?php endif; ?>
                        <?php if (can('moderation.access')): ?>
                            <a class="flex w-full cursor-pointer items-center gap-2 px-4 py-2 text-black/75 text-xs/5 font-normal hover:bg-zinc-100 not-last:border-b not-last:border-zinc-200" href="<?= url('/moderation') ?>"><i class="fa-solid fa-shield-halved"></i>Панель модерации</a>
                        <?php endif; ?>
                        <form method="post" action="<?= url('/logout') ?>">
                            <?= csrf_field() ?>
                            <button class="flex w-full cursor-pointer items-center gap-2 px-4 py-2 text-black/75 text-xs/5 font-normal hover:bg-zinc-100 not-last:border-b not-last:border-zinc-200" type="submit"><i class="fa-solid fa-right-from-bracket"></i>Выход</button>
                        </form>
                    </div>
                </details>
            <?php endif; ?>
        </div>

    </div>

    <?php if ($crumbs !== []): ?>
        <div class="p-4 max-w-340 m-auto">
            <?= \App\Core\View::partial('partials/breadcrumbs', ['crumbs' => $crumbs]) ?>
        </div>
    <?php endif; ?>
</header>