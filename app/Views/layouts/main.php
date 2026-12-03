<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($title ?? 'Форум') ?> · Форум</title>
    <link rel="stylesheet" href="<?= url('/assets/vendor/easymde/easymde.min.css') ?>">
    <link rel="stylesheet" href="<?= url('/assets/css/style.css') ?>">
</head>
<body>
<header class="topbar">
    <div class="container topbar__inner">
        <a class="logo" href="<?= url('/') ?>">💬 <span>Форум</span></a>
        <nav class="topbar__nav">
            <?php if (auth_check()): ?>
                <a class="btn btn--ghost" href="<?= url('/unread') ?>">📬 Непрочитанные</a>
                <?php if (can('moderation.access')): ?>
                    <a class="btn btn--ghost" href="<?= url('/moderation') ?>">🛡 Модерация</a>
                <?php endif; ?>
                <?php if (can('admin.access')): ?>
                    <a class="btn btn--ghost" href="<?= url('/admin') ?>">⚙ Админка</a>
                <?php endif; ?>
                <a class="topbar__user" href="<?= url('/profile') ?>" title="Мой профиль">👤 <?= e(auth_user()['username']) ?></a>
                <form class="inline" method="post" action="<?= url('/logout') ?>">
                    <?= csrf_field() ?>
                    <button class="btn btn--ghost" type="submit">Выйти</button>
                </form>
            <?php else: ?>
                <a class="btn btn--ghost" href="<?= url('/login') ?>">Войти</a>
                <a class="btn btn--primary" href="<?= url('/register') ?>">Регистрация</a>
            <?php endif; ?>
        </nav>
    </div>
</header>

<main class="container main">
    <?php foreach (\App\Core\Session::pullFlash() as $type => $messages): ?>
        <?php foreach ($messages as $message): ?>
            <div class="alert alert--<?= e($type) ?>"><?= e($message) ?></div>
        <?php endforeach; ?>
    <?php endforeach; ?>

    <?= $content ?>
</main>

<footer class="footer">
    <div class="container muted">Форум на файловой БД · PHP + MVC · <?= date('Y') ?></div>
</footer>

<script src="<?= url('/assets/vendor/easymde/easymde.min.js') ?>"></script>
<script src="<?= url('/assets/js/app.js') ?>"></script>
</body>
</html>