<?php
/** @var array|null $user */
/** @var int $unread */
$user   = $user ?? null;
$unread = (int)($unread ?? 0);
?>
<header class="topbar">
    <div class="container topbar__inner">

        <a class="brand" href="<?= url('/') ?>">
            <span class="brand__logo" aria-hidden="true">💬</span>
            <span class="brand__name">Форум</span>
        </a>

        <div class="topbar__center">
            <a class="unread-link <?= $unread > 0 ? 'has-unread' : '' ?>"
               href="<?= url($user !== null ? '/unread' : '/login') ?>">
                <span aria-hidden="true">📬</span>
                <span class="unread-link__label">Непрочитанные</span>
                <?php if ($user !== null): ?>
                    <span class="unread-link__count"><?= $unread ?></span>
                <?php endif; ?>
            </a>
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
                        <span class="menu__caret" aria-hidden="true">▾</span>
                    </summary>
                    <div class="menu__list">
                        <a class="menu__item" href="<?= url('/profile') ?>">👤 Мой профиль</a>
                        <?php if (can('admin.access')): ?>
                            <a class="menu__item" href="<?= url('/admin') ?>">⚙ Панель администрации</a>
                        <?php endif; ?>
                        <?php if (can('moderation.access')): ?>
                            <a class="menu__item" href="<?= url('/moderation') ?>">🛡 Панель модерации</a>
                        <?php endif; ?>
                        <div class="menu__sep"></div>
                        <form class="menu__form" method="post" action="<?= url('/logout') ?>">
                            <?= csrf_field() ?>
                            <button class="menu__item menu__item--danger" type="submit">↩ Выход</button>
                        </form>
                    </div>
                </details>
            <?php endif; ?>
        </div>

    </div>
</header>