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
                <a class="last-topic" href="<?= url('/topic/' . $last['id']) ?>"><?= e($last['title']) ?></a>
                <div class="muted">
                    <?= e($users[(int)$last['last_post_user_id']]['username'] ?? '—') ?>
                    · <?= format_date((int)$last['last_post_at']) ?>
                </div>
            <?php else: ?>
                <span class="muted">Пока нет тем</span>
            <?php endif; ?>
        </div>
    </div>
    <?php endforeach; ?>
</section>
<?php endforeach; ?>
