<?php
/**
 * Универсальный каркас: публичные страницы и панель администратора.
 * Шапка одна и та же (partials/header.php) — ссылки в ней не зависят от режима.
 * Тело ветвится: публичная сетка (контент + правый сайдбар + футер + модалки)
 * или админ-контент на всю ширину (без сайдбара). Режим определяется по адресу /admin….
 *
 * @var string $content
 */
$isAdmin    = str_starts_with(\App\Core\Request::path(), '/admin');
$needEditor = str_contains($content, 'data-easymde');
$needReactions = str_contains($content, 'data-reactions');
$hasFa      = is_file(BASE_PATH . '/public/assets/vendor/fontawesome/css/all.min.css');
$hasRoboto  = is_file(BASE_PATH . '/public/assets/vendor/roboto/files/roboto-latin-wght-normal.woff2');
$siteName   = $isAdmin ? 'Админка' : 'Форум';
?>
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($title ?? $siteName) ?> · <?= $siteName ?></title>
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
    <?php if ($needReactions): ?>
        <link rel="stylesheet" href="<?= asset_url('/assets/css/reactions.css') ?>">
    <?php endif; ?>
</head>
<body class="bg-zinc-100">

<?= \App\Core\View::partial('partials/header', [
    'user'   => $layoutUser ?? null,
    'unread' => (int)($layoutUnread ?? 0),
    'crumbs' => $breadcrumbs ?? $layoutBreadcrumbs ?? [],
]) ?>

<?php if ($isAdmin): ?>

    <div class="p-4 max-w-340 m-auto">
        <main>
            <?php foreach (\App\Core\Session::pullFlash() as $type => $messages): ?>
                <?php foreach ($messages as $message): ?>
                    <div class="alert alert--<?= e($type) ?>"><?= e($message) ?></div>
                <?php endforeach; ?>
            <?php endforeach; ?>

            <?= $content ?>
        </main>
    </div>

<?php else: ?>

    <div class="grid grid-cols-4 gap-4 p-4 max-w-340 m-auto">
        <main class="col-span-3">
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

    <?php if (($layoutUser ?? null) === null): ?>
        <?= \App\Core\View::partial('partials/auth/modals', [
            'resetToken'    => $resetToken ?? null,
            'resetUsername' => $resetUsername ?? '',
        ]) ?>
    <?php endif; ?>

    <?php if (($layoutUser ?? null) !== null && can('report.create')): ?>
        <?= \App\Core\View::partial('partials/report/modal', [
            'reportAction'  => $reportAction ?? null,
            'reportContext' => $reportContext ?? '',
        ]) ?>
    <?php endif; ?>

    <?php if ($needReactions): ?>
        <?= \App\Core\View::partial('partials/reactions/modal') ?>
    <?php endif; ?>

<?php endif; ?>

<footer class="border-t border-zinc-200">
    <div class="flex items-center justify-between gap-4 px-4 max-w-340 h-20 m-auto">
        <span class="text-xs/5 text-black/50">Форум · <?= date('Y') ?></span>
    </div>
</footer>

<?php if ($needEditor): ?>
    <script defer src="<?= asset_url('/assets/vendor/easymde/easymde.min.js') ?>"></script>
<?php endif; ?>
<script defer src="<?= asset_url('/assets/js/app.js') ?>"></script>
<script defer src="<?= asset_url('/assets/js/ui.js') ?>"></script>
<?php if ($needReactions): ?>
    <script defer src="<?= asset_url('/assets/js/reactions.js') ?>"></script>
<?php endif; ?>
<script defer src="<?= asset_url('/assets/js/tailwind.min.js') ?>"></script>
</body>
</html>