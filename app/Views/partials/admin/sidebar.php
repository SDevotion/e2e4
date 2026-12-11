<?php
/**
 * Левое меню панели администратора. Пункты показываются по правам,
 * активный подсвечивается по текущему адресу.
 */
$current = \App\Core\Request::path();
?>
<aside class="flex flex-col gap-4 col-span-1">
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
