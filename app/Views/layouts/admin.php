<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($title ?? 'Админка') ?> · Админка</title>
    <link rel="stylesheet" href="<?= url('/assets/css/style.css') ?>">
</head>
<body>
<header class="topbar">
    <div class="container topbar__inner">
        <a class="logo" href="<?= url('/admin') ?>">⚙️ <span>Админка</span></a>
        <nav class="topbar__nav">
            <a class="btn btn--ghost" href="<?= url('/') ?>">← На форум</a>
            <span class="topbar__user">👤 <?= e(auth_user()['username']) ?></span>
            <form class="inline" method="post" action="<?= url('/logout') ?>">
                <?= csrf_field() ?>
                <button class="btn btn--ghost" type="submit">Выйти</button>
            </form>
        </nav>
    </div>
</header>

<div class="container admin">
    <aside class="admin__sidebar">
        <?php $current = \App\Core\Request::path(); ?>
        <a class="admin__link <?= $current === '/admin' ? 'is-active' : '' ?>" href="<?= url('/admin') ?>">📊 Сводка</a>
        <?php if (can('admin.users')): ?>
            <a class="admin__link <?= str_starts_with($current, '/admin/users') ? 'is-active' : '' ?>" href="<?= url('/admin/users') ?>">👥 Пользователи</a>
        <?php endif; ?>
        <?php if (can('admin.roles')): ?>
            <a class="admin__link <?= str_starts_with($current, '/admin/roles') ? 'is-active' : '' ?>" href="<?= url('/admin/roles') ?>">🛡 Роли и права</a>
        <?php endif; ?>
        <?php if (can('admin.structure')): ?>
            <a class="admin__link <?= str_starts_with($current, '/admin/categories') ? 'is-active' : '' ?>" href="<?= url('/admin/categories') ?>">🗂 Категории</a>
            <a class="admin__link <?= str_starts_with($current, '/admin/sections') ? 'is-active' : '' ?>" href="<?= url('/admin/sections') ?>">📁 Разделы</a>
        <?php endif; ?>
        <?php if (can('admin.mail')): ?>
            <a class="admin__link <?= str_starts_with($current, '/admin/mail') ? 'is-active' : '' ?>" href="<?= url('/admin/mail') ?>">✉️ Почта</a>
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
</body>
</html>