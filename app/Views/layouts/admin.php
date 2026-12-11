<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($title ?? 'Админка') ?> · Админка</title>
    <?php if (is_file(BASE_PATH . '/public/assets/vendor/fontawesome/css/all.min.css')): ?>
        <link rel="stylesheet" href="<?= asset_url('/assets/vendor/fontawesome/css/all.min.css') ?>">
    <?php endif; ?>
    <?php if (is_file(BASE_PATH . '/public/assets/vendor/roboto/files/roboto-latin-wght-normal.woff2')): ?>
        <link rel="stylesheet" href="<?= asset_url('/assets/vendor/roboto/roboto.css') ?>">
    <?php endif; ?>
    <link rel="stylesheet" href="<?= asset_url('/assets/css/style.css') ?>">
</head>
<body class="bg-zinc-100">
    
<header class="topbar">
    <div class="container topbar__inner">
        <a class="logo" href="<?= url('/admin') ?>"><i class="fa-solid fa-gear"></i> <span>Админка</span></a>
        <nav class="topbar__nav">
            <a class="btn btn--ghost" href="<?= url('/') ?>"><i class="fa-solid fa-arrow-left"></i> На форум</a>
            <span class="topbar__user"><i class="fa-solid fa-user"></i> <?= e(auth_user()['username']) ?></span>
            <form class="inline" method="post" action="<?= url('/logout') ?>">
                <?= csrf_field() ?>
                <button class="btn btn--ghost" type="submit">Выйти</button>
            </form>
        </nav>
    </div>

    <?php $crumbs = $breadcrumbs ?? \App\ViewModels\Breadcrumbs::build(); ?>
    <?php if ($crumbs !== []): ?>
        <div class="container topbar__breadcrumbs">
            <?= \App\Core\View::partial('partials/breadcrumbs', ['crumbs' => $crumbs]) ?>
        </div>
    <?php endif; ?>
</header>

<div class="container admin">
    <aside class="admin__sidebar">
        <?php $current = \App\Core\Request::path(); ?>
        <a class="admin__link <?= $current === '/admin' ? 'is-active' : '' ?>" href="<?= url('/admin') ?>"><i class="fa-solid fa-chart-simple"></i> Сводка</a>
        <?php if (can('admin.users')): ?>
            <a class="admin__link <?= str_starts_with($current, '/admin/users') ? 'is-active' : '' ?>" href="<?= url('/admin/users') ?>"><i class="fa-solid fa-users"></i> Пользователи</a>
        <?php endif; ?>
        <?php if (can('admin.roles')): ?>
            <a class="admin__link <?= str_starts_with($current, '/admin/roles') ? 'is-active' : '' ?>" href="<?= url('/admin/roles') ?>"><i class="fa-solid fa-shield-halved"></i> Роли и права</a>
        <?php endif; ?>
        <?php if (can('admin.structure')): ?>
            <a class="admin__link <?= str_starts_with($current, '/admin/categories') ? 'is-active' : '' ?>" href="<?= url('/admin/categories') ?>"><i class="fa-solid fa-folder-tree"></i> Категории</a>
            <a class="admin__link <?= str_starts_with($current, '/admin/sections') ? 'is-active' : '' ?>" href="<?= url('/admin/sections') ?>"><i class="fa-solid fa-folder"></i> Разделы</a>
        <?php endif; ?>
        <?php if (can('admin.content')): ?>
            <a class="admin__link <?= str_starts_with($current, '/admin/content') ? 'is-active' : '' ?>" href="<?= url('/admin/content') ?>"><i class="fa-solid fa-comments"></i> Темы и сообщения</a>
        <?php endif; ?>
        <?php if (can('admin.mail')): ?>
            <a class="admin__link <?= str_starts_with($current, '/admin/mail') ? 'is-active' : '' ?>" href="<?= url('/admin/mail') ?>"><i class="fa-solid fa-envelope"></i> Почта</a>
        <?php endif; ?>
    </aside>

    <main class="admin__content">
        <?php foreach (\App\Core\Session::pullFlash() as $type => $messages): ?>
            <?php foreach ($messages as $message): ?>
                <div class="alert alert--<?= e($type) ?>"><?= e($message) ?></div>
            <?php endforeach; ?>
        <?php endforeach; ?>

        <?= $content ?>
    </main>
</div>

<footer class="border-t border-zinc-200">
    <div class="flex items-center justify-between gap-4 px-4 max-w-340 h-20 m-auto">
        <span class="text-xs/5 text-black/50">Форум на PHP + MVC · <?= date('Y') ?></span>
    </div>
</footer>

<script defer src="<?= asset_url('/assets/js/tailwind.min.js') ?>"></script>
</body>
</html>