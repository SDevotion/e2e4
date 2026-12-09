<?php
/**
 * Хлебные крошки. Цепочку строит App\ViewModels\Breadcrumbs по текущему адресу,
 * рисует её шапка: partials/header.php (форум) и layouts/admin.php (админка).
 * Пустая цепочка — блока нет (главная, корень админки, страницы ошибок).
 *
 * @var array $crumbs список [['title' => название, 'url' => путь|null], ...]
 */
$crumbs = $crumbs ?? [];
if ($crumbs === []) return;
$last = count($crumbs) - 1;
?>
<nav class="breadcrumbs" aria-label="Хлебные крошки">
    <?php foreach ($crumbs as $i => $crumb): ?>
        <?php if ($i > 0): ?>
            <span class="breadcrumbs__sep" aria-hidden="true">›</span>
        <?php endif; ?>
        <?php if ($i === $last || $crumb['url'] === null): ?>
            <span class="breadcrumbs__item breadcrumbs__current" aria-current="page"><?= e($crumb['title']) ?></span>
        <?php else: ?>
            <a class="breadcrumbs__item" href="<?= e(url($crumb['url'])) ?>"><?= e($crumb['title']) ?></a>
        <?php endif; ?>
    <?php endforeach; ?>
</nav>