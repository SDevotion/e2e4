<h1 class="page-title">Форум</h1>

<?php foreach ($categories as $category): ?>
<section class="card category">
    <header class="category__head">
        <h2><?= e($category['title']) ?></h2>
        <?php if (!empty($category['description'])): ?>
            <p class="muted"><?= e($category['description']) ?></p>
        <?php endif; ?>
    </header>

    <?php foreach ($sections[$category['id']] ?? [] as $section):
        $stat = $stats[$section['id']] ?? ['topics' => 0, 'posts' => 0, 'last' => null];
        $last = $stat['last'];
    ?>
    <div class="section-row">
        <div class="section-row__icon">📁</div>
        <div class="section-row__main">
            <a class="section-row__title" href="<?= url('/section/' . $section['id']) ?>"><?= e($section['title']) ?></a>
            <div class="muted"><?= e($section['description'] ?? '') ?></div>
        </div>
        <div class="section-row__stats">
            <span><b><?= (int)$stat['topics'] ?></b> тем</span>
            <span><b><?= (int)$stat['posts'] ?></b> сообщений</span>
        </div>
        <div class="section-row__last">
            <?php if ($last): ?>
                <?php
                $lastUserId = (int)$last['last_post_user_id'];
                $lastUser = $users[$lastUserId] ?? null;
                ?>
                <a class="last-topic" href="<?= url('/topic/' . $last['id']) ?>"><?= e($last['title']) ?></a>
                <div class="last-post muted">
                    <?php if ($lastUser): ?>
                        <a class="user-chip" href="<?= url('/user/' . $lastUserId) ?>" title="Профиль пользователя">
                            <span class="avatar avatar--sm" style="<?= avatar_style($lastUser['username']) ?>">
                                <?= e(mb_strtoupper(mb_substr($lastUser['username'], 0, 1))) ?>
                            </span>
                            <span class="user-chip__name"><?= e($lastUser['username']) ?></span>
                        </a>
                    <?php else: ?>
                        <span>—</span>
                    <?php endif; ?>
                    <span class="last-post__date">· <?= format_date((int)$last['last_post_at']) ?></span>
                </div>
            <?php else: ?>
                <span class="muted">Пока нет тем</span>
            <?php endif; ?>
        </div>
    </div>
    <?php endforeach; ?>
</section>
<?php endforeach; ?>