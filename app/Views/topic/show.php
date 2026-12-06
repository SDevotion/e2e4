<?php $canDeleteTopic = can_for('topic.delete', (int)$topic['author_id']); ?>

<nav class="breadcrumbs">
    <a href="<?= url('/') ?>">Форум</a> <span>›</span>
    <a href="<?= url('/section/' . $section['id']) ?>"><?= e($section['title']) ?></a> <span>›</span>
    <?= e($topic['title']) ?>
</nav>

<div class="page-head">
    <div>
        <h1 class="page-title"><?= e($topic['title']) ?></h1>
        <p class="muted">
            Автор: <?= e($users[(int)$topic['author_id']]['username'] ?? '—') ?>
            · <?= format_date((int)$topic['created_at']) ?>
            · Просмотров: <?= (int)$views ?>
            <?php if (!empty($topic['is_closed'])): ?> · <span class="badge">🔒 закрыта</span><?php endif; ?>
            <?php if (auth_check() && can('report.create') && auth_id() !== (int)$topic['author_id']): ?>
                · <a href="<?= url('/report/topic/' . $topic['id']) ?>">Пожаловаться</a>
            <?php endif; ?>
        </p>
    </div>

    <?php if (can('topic.pin') || can('topic.close') || can('topic.move') || $canDeleteTopic): ?>
        <div class="mod-actions">
            <?php if (can('topic.pin')): ?>
                <form method="post" action="<?= url('/topic/' . $topic['id'] . '/pin') ?>" class="inline">
                    <?= csrf_field() ?>
                    <button class="btn btn--ghost" type="submit"><?= empty($topic['is_pinned']) ? '📌 Закрепить' : 'Открепить' ?></button>
                </form>
            <?php endif; ?>
            <?php if (can('topic.close')): ?>
                <form method="post" action="<?= url('/topic/' . $topic['id'] . '/close') ?>" class="inline">
                    <?= csrf_field() ?>
                    <button class="btn btn--ghost" type="submit"><?= empty($topic['is_closed']) ? '🔒 Закрыть' : '🔓 Открыть' ?></button>
                </form>
            <?php endif; ?>
            <?php if (can('topic.move')): ?>
                <form method="post" action="<?= url('/topic/' . $topic['id'] . '/move') ?>" class="inline-form">
                    <?= csrf_field() ?>
                    <select name="section_id" required>
                        <?php foreach ($moveCategories as $cat): ?>
                            <optgroup label="<?= e($cat['title']) ?>">
                                <?php foreach ($moveSections[$cat['id']] ?? [] as $s): ?>
                                    <option value="<?= (int)$s['id'] ?>" <?= (int)$s['id'] === (int)$topic['section_id'] ? 'disabled' : '' ?>>
                                        <?= e($s['title']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </optgroup>
                        <?php endforeach; ?>
                    </select>
                    <button class="btn btn--ghost" type="submit">Переместить</button>
                </form>
            <?php endif; ?>
            <?php if ($canDeleteTopic): ?>
                <form method="post" action="<?= url('/topic/' . $topic['id'] . '/delete') ?>" class="inline"
                      onsubmit="return confirm('Удалить тему целиком вместе с сообщениями (<?= (int)$topic['posts_count'] ?> шт.)? Действие необратимо.')">
                    <?= csrf_field() ?>
                    <button class="btn btn--danger" type="submit">🗑 Удалить тему</button>
                </form>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>

<?= paginate_links($pagination) ?>

<div class="posts">
    <?php foreach ($posts as $i => $post):
        $author = $users[(int)$post['author_id']] ?? null;
        $isFirstPost = ((int)$pagination['page'] === 1 && $i === 0);
    ?>
    <article class="post card" id="post-<?= (int)$post['id'] ?>">
        <aside class="post__author">
            <a class="post__author-link" href="<?= url('/user/' . (int)$post['author_id']) ?>" title="Профиль пользователя">
                <div class="avatar" style="<?= avatar_style($author['username'] ?? '?') ?>">
                    <?= e(mb_strtoupper(mb_substr($author['username'] ?? '?', 0, 1))) ?>
                </div>
                <div class="post__username"><?= e($author['username'] ?? 'Неизвестный') ?></div>
            </a>
            <?php if ($author !== null): ?>
                <?php $roleName = (string)($author['role'] ?? 'user'); ?>
                <span class="badge badge--role badge--role-<?= e($roleName) ?>"><?= e(role_label($roleName)) ?></span>
            <?php endif; ?>
        </aside>
        <div class="post__content">
            <header class="post__meta muted">
                <span>#<?= ($pagination['page'] - 1) * \App\Core\Paginator::PER_PAGE + $i + 1 ?></span>
                <time><?= format_date((int)$post['created_at']) ?></time>
                <?php if (!empty($post['updated_at'])): ?>
                    <span title="Редактировал: <?= e($users[(int)($post['updated_by'] ?? 0)]['username'] ?? '—') ?>">
                        изменено <?= format_date((int)$post['updated_at']) ?>
                    </span>
                <?php endif; ?>
                <span class="post__actions">
                    <?php if (can_for('post.edit', (int)$post['author_id'])): ?>
                        <a class="post__action" href="<?= url('/topic/' . $topic['id'] . '/post/' . $post['id'] . '/edit') ?>">Изменить</a>
                    <?php endif; ?>
                    <?php if (!$isFirstPost && can_for('post.delete', (int)$post['author_id'])): ?>
                        <form method="post" action="<?= url('/topic/' . $topic['id'] . '/post/' . $post['id'] . '/delete') ?>" class="inline"
                              onsubmit="return confirm('Удалить сообщение?')">
                            <?= csrf_field() ?>
                            <button class="post__action post__action--danger" type="submit">Удалить</button>
                        </form>
                    <?php endif; ?>
                    <?php if (auth_check() && can('report.create') && auth_id() !== (int)$post['author_id']): ?>
                        <a class="post__action" href="<?= url('/report/post/' . $topic['id'] . '/' . $post['id']) ?>">Пожаловаться</a>
                    <?php endif; ?>
                    <a class="post__permalink" href="#post-<?= (int)$post['id'] ?>" title="Ссылка на сообщение">¶</a>
                </span>
            </header>
            <div class="markdown"><?= $post['html'] ?></div>
        </div>
    </article>
    <?php endforeach; ?>
</div>

<?= paginate_links($pagination) ?>

<?php if (!auth_check()): ?>
    <div class="card empty">
        <a href="<?= url('/login') ?>">Войдите</a> или <a href="<?= url('/register') ?>">зарегистрируйтесь</a>, чтобы отвечать в темах.
    </div>
<?php elseif (!can('post.create')): ?>
    <div class="card empty">Ваша роль не позволяет писать сообщения.</div>
<?php elseif (!empty($topic['is_closed'])): ?>
    <div class="card empty">Тема закрыта — новые ответы недоступны.</div>
<?php else: ?>
    <section class="card reply-box" id="reply">
        <h2>Ответить</h2>
        <form method="post" action="<?= url('/topic/' . $topic['id'] . '/reply') ?>" data-editor-form>
            <?= csrf_field() ?>
            <div class="field">
                <textarea id="body" name="body" data-easymde placeholder="Ваш ответ в формате Markdown…"><?= old('body') ?></textarea>
                <small class="muted">Максимум <?= (int)\App\Models\Post::MAX_BODY ?> символов.</small>
            </div>
            <div class="form-actions">
                <button type="submit" class="btn btn--primary">Отправить</button>
                <span class="muted">Ctrl+Enter — быстрая отправка</span>
            </div>
        </form>
    </section>
<?php endif; ?>

<?php if (!empty($landing)): ?>
<script>
(function () {
    var target = <?= json_encode(url(topic_url((int)$topic['id'], (int)$pagination['page'], !empty($anchorPost) ? 'post-' . (int)$anchorPost : '')), JSON_UNESCAPED_SLASHES) ?>;
    if (window.history && history.replaceState) history.replaceState(null, '', target);
    <?php if (!empty($anchorPost)): ?>
    var el = document.getElementById('post-<?= (int)$anchorPost ?>');
    if (el && el.scrollIntoView) el.scrollIntoView({block: 'start'});
    <?php endif; ?>
})();
</script>
<?php endif; ?>

<?php if (!auth_check()): ?>
<script>
(function () {
    var id = <?= (int)$topic['id'] ?>;
    var ttl = 1800000; // 30 минут
    var now = Date.now();
    var store = {};
    try { store = JSON.parse(localStorage.getItem('vt') || '{}') || {}; } catch (e) { store = {}; }
    if (now - (parseInt(store[id], 10) || 0) < ttl) return;

    store[id] = now;
    // не раздуваем localStorage: оставляем 40 свежих меток
    var keys = Object.keys(store);
    if (keys.length > 40) {
        keys.sort(function (a, b) { return (store[a] || 0) - (store[b] || 0); });
        keys.slice(0, keys.length - 40).forEach(function (k) { delete store[k]; });
    }
    try { localStorage.setItem('vt', JSON.stringify(store)); } catch (e) {}

    var u = <?= json_encode(url('/topic/' . $topic['id'] . '/view'), JSON_UNESCAPED_SLASHES) ?>;
    if (window.fetch) {
        fetch(u, {method: 'GET', cache: 'no-store', keepalive: true, credentials: 'omit'}).catch(function () {});
    } else {
        var img = new Image();
        img.src = u;
    }
})();
</script>
<?php endif; ?>