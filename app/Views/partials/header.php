<?php
/** @var array|null $user */
/** @var int $unread */
$user   = $user ?? null;
$unread = (int)($unread ?? 0);
?>
<header class="topbar">
    <div class="container topbar__inner">

        <a class="brand" href="<?= url('/') ?>">
            <i class="fa-solid fa-comments brand__logo" aria-hidden="true"></i>
            <span class="brand__name">Форум</span>
        </a>

        <div class="topbar__center">
            <?php if ($user !== null): ?>
                <a class="unread-link <?= $unread > 0 ? 'has-unread' : '' ?>" href="<?= url('/unread') ?>">
                    <i class="fa-solid fa-inbox" aria-hidden="true"></i>
                    <span class="unread-link__label">Непрочитанные</span>
                    <span class="unread-link__count"><?= $unread ?></span>
                </a>
            <?php endif; ?>
        </div>

        <div class="topbar__right">
            <?php if ($user === null): ?>
                <a class="btn btn--ghost" href="<?= url('/login') ?>">Войти</a>
                <a class="btn btn--primary" href="<?= url('/register') ?>">Регистрация</a>
            <?php else: ?>
                <details class="menu menu--user" data-dropdown>
                    <summary>
                        <span class="avatar avatar--md" style="<?= avatar_style((string)$user['username']) ?>">
                            <?= e(mb_strtoupper(mb_substr((string)$user['username'], 0, 1))) ?>
                        </span>
                        <span class="menu__label"><?= e($user['username']) ?></span>
                        <i class="fa-solid fa-caret-down menu__caret" aria-hidden="true"></i>
                    </summary>
                    <div class="menu__list">
                        <a class="menu__item" href="<?= url('/profile') ?>"><i class="fa-solid fa-user"></i> Мой профиль</a>
                        <?php if (can('admin.access')): ?>
                            <a class="menu__item" href="<?= url('/admin') ?>"><i class="fa-solid fa-gear"></i> Панель администрации</a>
                        <?php endif; ?>
                        <?php if (can('moderation.access')): ?>
                            <a class="menu__item" href="<?= url('/moderation') ?>"><i class="fa-solid fa-shield-halved"></i> Панель модерации</a>
                        <?php endif; ?>
                        <div class="menu__sep"></div>
                        <form class="menu__form" method="post" action="<?= url('/logout') ?>">
                            <?= csrf_field() ?>
                            <button class="menu__item menu__item--danger" type="submit"><i class="fa-solid fa-right-from-bracket"></i> Выход</button>
                        </form>
                    </div>
                </details>
            <?php endif; ?>
        </div>

    </div>
</header>
