<nav class="breadcrumbs"><a href="<?= url('/') ?>">Форум</a> <span>›</span> <?= e($section['title']) ?></nav>

<div class="page-head">
    <div>
        <h1 class="page-title"><?= e($section['title']) ?></h1>
        <p class="muted"><?= e($section['description'] ?? '') ?></p>
    </div>
    <?php if (!auth_check()): ?>
        <a class="btn btn--ghost" href="<?= url('/login') ?>">Войдите, чтобы создать тему</a>
    <?php elseif (can('topic.create') && can('post.create')): ?>
        <a class="btn btn--primary" href="<?= url('/section/' . $section['id'] . '/new-topic') ?>">＋ Создать тему</a>
    <?php endif; ?>
</div>

<div class="card">
    <?php if (!$topics): ?>
        <div class="empty">В этом разделе пока нет тем. Будьте первым!</div>
    <?php else: ?>
        <?php foreach ($topics as $t):
            $authorId = (int)$t['author_id'];
            $author = $users[$authorId] ?? null;
            $lastUserId = (int)$t['last_post_user_id'];
            $lastUser = $users[$lastUserId] ?? null;
            $isUnread = auth_check() && \App\Models\Reads::isUnread($t, $reads, (int)($readsBaseline ?? 0));
        ?>
        <div class="topic-row">
            <div class="topic-row__main">
                <?php if (!empty($t['is_pinned'])): ?><span class="badge badge--pin" title="Закреплена">📌</span><?php endif; ?>
                <?php if (!empty($t['is_closed'])): ?><span class="badge" title="Закрыта">🔒</span><?php endif; ?>
                <?php if ($isUnread): ?><span class="badge badge--unread" title="Есть непрочитанные сообщения">новые</span><?php endif; ?>
                <a class="topic-row__title" href="<?= url('/topic/' . $t['id']) ?>"><?= e($t['title']) ?></a>
                <div class="muted">
                    от
                    <?php if ($author): ?>
                        <a href="<?= url('/user/' . $authorId) ?>"><?= e($author['username']) ?></a>
                    <?php else: ?>
                        —
                    <?php endif; ?>
                    · <?= format_date((int)$t['created_at']) ?>
                </div>
            </div>
            <div class="topic-row__count">
                <b><?= max(0, (int)$t['posts_count'] - 1) ?></b>
                <span class="muted">ответов</span>
            </div>
            <div class="topic-row__last muted">
                <?= format_date((int)$t['last_post_at']) ?><br>
                <?php if ($lastUser): ?>
                    <a class="user-chip" href="<?= url('/user/' . $lastUserId) ?>" title="Профиль пользователя">
                        <span class="avatar avatar--sm" style="<?= avatar_style($lastUser['username']) ?>">
                            <?= e(mb_strtoupper(mb_substr($lastUser['username'], 0, 1))) ?>
                        </span>
                        <span class="user-chip__name"><?= e($lastUser['username']) ?></span>
                    </a>
                <?php else: ?>
                    —
                <?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>
    <?php endif; ?>
</div>

<?= paginate_links($pagination) ?>