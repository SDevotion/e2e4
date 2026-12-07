<?php
/** @var string $content */
$needEditor = str_contains($content, 'data-easymde');
$hasFa     = is_file(BASE_PATH . '/public/assets/vendor/fontawesome/css/all.min.css');
$hasRoboto = is_file(BASE_PATH . '/public/assets/vendor/roboto/files/roboto-latin-wght-normal.woff2');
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
    <?php if ($hasFa): ?>
        <link rel="stylesheet" href="<?= asset_url('/assets/vendor/fontawesome/css/all.min.css') ?>">
    <?php endif; ?>
    <?php if ($hasRoboto): ?>
        <link rel="stylesheet" href="<?= asset_url('/assets/vendor/roboto/roboto.css') ?>">
    <?php endif; ?>
    <link rel="stylesheet" href="<?= asset_url('/assets/css/style.css') ?>">
    <link rel="stylesheet" href="<?= asset_url('/assets/css/layout.css') ?>">
</head>
<body>

<?= \App\Core\View::partial('partials/header', [
    'user'   => $layoutUser ?? null,
    'unread' => (int)($layoutUnread ?? 0),
]) ?>

<div class="container layout">
    <main class="layout__content">
        <?php foreach (\App\Core\Session::pullFlash() as $type => $messages): ?>
            <?php foreach ($messages as $message): ?>
                <div class="alert alert--<?= e($type) ?>"><?= e($message) ?></div>
            <?php endforeach; ?>
        <?php endforeach; ?>

        <?= $content ?>
    </main>

    <?= \App\Core\View::partial('partials/sidebar', [
        'nav'             => $layoutNav ?? [],
        'authors'         => $layoutAuthors ?? [],
        'currentSection'  => (int)($layoutSection ?? 0),
        'currentCategory' => (int)($layoutCategory ?? 0),
    ]) ?>
</div>

<footer class="footer">
    <div class="container muted">Форум на файловой БД · PHP + MVC · <?= date('Y') ?></div>
</footer>

<?php if ($needEditor): ?>
    <script defer src="<?= asset_url('/assets/vendor/easymde/easymde.min.js') ?>"></script>
<?php endif; ?>
<script defer src="<?= asset_url('/assets/js/app.js') ?>"></script>
<script defer src="<?= asset_url('/assets/js/ui.js') ?>"></script>
</body>
</html>
