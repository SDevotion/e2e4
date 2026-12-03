<div class="page-head">
    <div>
        <h1 class="page-title">Непрочитанные темы</h1>
        <p class="muted">Темы, где есть сообщения, которые вы ещё не читали. Клик по теме ведёт на первое непрочитанное сообщение.</p>
    </div>
    <?php if ($total > 0): ?>
        <div class="row-actions">
            <span class="badge badge--unread">тем: <?= (int)$total ?></span>
            <form method="post" action="<?= url('/unread/mark-all') ?>" class="inline">
                <?= csrf_field() ?>
                <button class="btn btn--ghost" type="submit">✓ Отметить всё прочитанным</button>
            </form>
        </div>
    <?php endif; ?>
</div>

<div class="card">
    <?php if (!$topics): ?>
        <div class="empty">Всё прочитано — непрочитанных тем нет 🎉</div>
    <?php else: ?>
        <?php foreach ($topics as $t):
            $authorId = (int)$t['author_id'];
            $author = $users[$authorId] ?? null;
            $lastUserId = (int)$t['last_post_user_id'];
            $lastUser = $users[$lastUserId] ?? null;
            $topicSection = $sections[(int)$t['section_id']] ?? null;
        ?>
        <div class="topic-row">
            <div class="topic-row__main">
                <?php if (!empty($t['is_pinned'])): ?><span class="badge badge--pin" title="Закреплена">📌</span><?php endif; ?>
                <?php if (!empty($t['is_closed'])): ?><span class="badge" title="Закрыта">🔒</span><?php endif; ?>
                <span class="badge badge--unread" title="Есть непрочитанные сообщения">новые</span>
                <a class="topic-row__title" href="<?= url('/topic/' . $t['id']) ?>"><?= e($t['title']) ?></a>
                <div class="muted">
                    <?php if ($topicSection): ?>
                        <a href="<?= url('/section/' . (int)$topicSection['id']) ?>"><?= e($topicSection['title']) ?></a> ·
                    <?php endif; ?>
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
