<?php
$isSelf = auth_check() && auth_id() === (int)$profile['id'];
$roleName = (string)($profile['role'] ?? 'user');
?>

<div class="page-head">
    <h1 class="page-title">Профиль пользователя</h1>
    <?php if ($isSelf): ?>
        <a class="btn btn--primary" href="<?= url('/profile') ?>">Редактировать профиль</a>
    <?php elseif (auth_check() && can('report.create')): ?>
        <a class="btn btn--ghost" href="<?= url('/report/user/' . $profile['id']) ?>"
           data-report-open data-report-label="<?= e(\App\Models\Report::TYPES['user'] . ' — «' . $profile['username'] . '»') ?>">Пожаловаться</a>
    <?php endif; ?>
</div>

<section class="card profile-card">
    <div class="profile-head">
        <div class="avatar avatar--xl" style="<?= avatar_style($profile['username']) ?>">
            <?= e(mb_strtoupper(mb_substr($profile['username'], 0, 1))) ?>
        </div>
        <div>
            <div class="profile-name"><?= e($profile['username']) ?></div>
            <div class="profile-badges">
                <span class="badge badge--role badge--role-<?= e($roleName) ?>"><?= e(role_label($roleName)) ?></span>
                <?php if (!empty($profile['is_blocked'])): ?><span class="badge badge--blocked">заблокирован</span><?php endif; ?>
            </div>
            <div class="muted">На форуме с <?= format_date((int)$profile['created_at']) ?></div>
        </div>
        <div class="profile-stats">
            <div><b><?= (int)($profile['topics_count'] ?? 0) ?></b><span class="muted">тем</span></div>
            <div><b><?= (int)($profile['posts_count'] ?? 0) ?></b><span class="muted">сообщений</span></div>
        </div>
    </div>

    <?php if (!empty($profile['location']) || !empty($profile['website']) || $canSeeEmail): ?>
        <table class="profile-info">
            <?php if (!empty($profile['location'])): ?>
                <tr><td class="muted">Город</td><td><?= e($profile['location']) ?></td></tr>
            <?php endif; ?>
            <?php if (!empty($profile['website'])): ?>
                <tr><td class="muted">Сайт</td><td><a href="<?= e($profile['website']) ?>" target="_blank" rel="nofollow noopener"><?= e($profile['website']) ?></a></td></tr>
            <?php endif; ?>
            <?php if ($canSeeEmail): ?>
                <tr><td class="muted">E-mail</td><td><?= e($profile['email']) ?></td></tr>
            <?php endif; ?>
        </table>
    <?php endif; ?>

    <?php if (!empty($profile['about'])): ?>
        <div class="profile-about">
            <div class="muted profile-about__title">О себе</div>
            <?= nl2br(e($profile['about'])) ?>
        </div>
    <?php endif; ?>
</section>