<?php
/** @var string $content */
$needEditor = str_contains($content, 'data-easymde');
?>
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($title ?? 'Форум') ?> · Форум</title>
    <?php if (!empty($canonical)): ?>
        <link rel="canonical" href="<?= e(url($canonical)) ?>">
    <?php endif; ?>
    <link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'%3E%3Ctext y='.9em' font-size='90'%3E%F0%9F%92%AC%3C/text%3E%3C/svg%3E">
    <?php if ($needEditor): ?>
        <link rel="stylesheet" href="<?= asset_url('/assets/vendor/easymde/easymde.min.css') ?>">
    <?php endif; ?>
    <link rel="stylesheet" href="<?= asset_url('/assets/css/style.css') ?>">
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

<?php if ($needEditor): ?>
    <script defer src="<?= asset_url('/assets/vendor/easymde/easymde.min.js') ?>"></script>
<?php endif; ?>
<script defer src="<?= asset_url('/assets/js/app.js') ?>"></script>
</body>
</html>