<?php
/**
 * Тема: первое сообщение — отдельная карточка (как в ленте на главной),
 * видно на любой странице; остальные — комментарии внутри одного блока.
 * Действия над сообщениями спрятаны в dropdown справа от автора.
 *
 * Посадка на непрочитанное и подсветка сообщения — в ui.js: инлайн-скрипт
 * исполнялся раньше defer-бандла, а :target не обновляется при replaceState.
 */
$page        = (int)$pagination['page'];
$isFirstPage = $page === 1;
$leadPost    = $leadPost ?? null;
$leadId      = $leadPost !== null ? (int)$leadPost['id'] : 0;
$comments    = array_values(array_filter($posts, static fn (array $p): bool => (int)$p['id'] !== $leadId));
$offset      = ($page - 1) * \App\Core\Paginator::PER_PAGE + ($isFirstPage ? 1 : 0);
$replies     = max(0, (int)$topic['posts_count'] - 1);

$canDeleteTopic = can_for('topic.delete', (int)$topic['author_id']);
$canReportTopic = auth_check() && can('report.create') && auth_id() !== (int)$topic['author_id'];
$hasToolbar     = can('topic.pin') || can('topic.close') || can('topic.news') || can('topic.move') || $canDeleteTopic || $canReportTopic;

// Реакции страницы — одним батчем (агрегаты + метаданные), без N+1.
\App\Models\Reaction::primeForPosts((int)$topic['id'], array_map(
    static fn (array $p): int => (int)$p['id'],
    array_merge($leadPost !== null ? [$leadPost] : [], $posts)
));
?>

<?php if (!empty($landing)): ?>
    <div hidden data-landing
         data-landing-url="<?= e(url(topic_url((int)$topic['id'], $page, !empty($anchorPost) ? 'post-' . (int)$anchorPost : ''))) ?>"
         data-landing-post="<?= (int)($anchorPost ?? 0) ?>"></div>
<?php endif; ?>

<?php if ($hasToolbar): ?>
    <div class="mod-actions topic-toolbar">
        <?php if (can('topic.pin')): ?>
            <form method="post" action="<?= url('/topic/' . $topic['id'] . '/pin') ?>" class="inline">
                <?= csrf_field() ?>
                <button class="btn btn--ghost" type="submit"><?= empty($topic['is_pinned']) ? '<i class="fa-solid fa-thumbtack"></i> Закрепить' : 'Открепить' ?></button>
            </form>
        <?php endif; ?>
        <?php if (can('topic.close')): ?>
            <form method="post" action="<?= url('/topic/' . $topic['id'] . '/close') ?>" class="inline">
                <?= csrf_field() ?>
                <button class="btn btn--ghost" type="submit"><?= empty($topic['is_closed']) ? '<i class="fa-solid fa-lock"></i> Закрыть' : '<i class="fa-solid fa-lock-open"></i> Открыть' ?></button>
            </form>
        <?php endif; ?>
        <?php if (can('topic.news')): ?>
            <form method="post" action="<?= url('/topic/' . $topic['id'] . '/news') ?>" class="inline">
                <?= csrf_field() ?>
                <button class="btn btn--ghost" type="submit"><?= empty($topic['is_news']) ? '<i class="fa-solid fa-bullhorn"></i> Сделать новостью' : 'Снять статус новости' ?></button>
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
        <?php if ($canReportTopic): ?>
            <a class="btn btn--ghost" href="<?= url('/report/topic/' . $topic['id']) ?>"
               data-report-open data-report-label="<?= e(\App\Models\Report::TYPES['topic'] . ' — «' . $topic['title'] . '»') ?>"><i class="fa-solid fa-flag"></i> Пожаловаться</a>
        <?php endif; ?>
        <?php if ($canDeleteTopic): ?>
            <form method="post" action="<?= url('/topic/' . $topic['id'] . '/delete') ?>" class="inline"
                  onsubmit="return confirm('Удалить тему целиком вместе с сообщениями (<?= (int)$topic['posts_count'] ?> шт.)? Действие необратимо.')">
                <?= csrf_field() ?>
                <button class="btn btn--danger" type="submit"><i class="fa-solid fa-trash"></i> Удалить тему</button>
            </form>
        <?php endif; ?>
    </div>
<?php endif; ?>

<?= \App\Core\View::partial('partials/post/lead', [
    'topic'      => $topic,
    'post'       => $leadPost,
    'users'      => $users,
    'views'      => (int)$views,
    'section'    => $section,
    'isRepeated' => !$isFirstPage,
    'poll'       => $poll ?? null,
]) ?>

<?= paginate_links($pagination) ?>

<section class="flex flex-col bg-white border border-zinc-200 rounded-xl shadow-sm shadow-zinc-200/60 w-full overflow-visible">
    <header class="p-4 text-sm/5 font-medium border-b border-zinc-200">
        <span>Ответы</span>
    </header>

    <?php if ($comments === []): ?>
        <div class="p-4 text-center text-xs/5 text-black/75">Ответов пока нет — будьте первым.</div>
    <?php else: ?>
        <?php foreach ($comments as $i => $post): ?>
            <?= \App\Core\View::partial('partials/post/comment', [
                'topic'  => $topic,
                'post'   => $post,
                'users'  => $users,
                'number' => $offset + $i + 1,
            ]) ?>
        <?php endforeach; ?>
    <?php endif; ?>

    <?php if (!auth_check()): ?>
        <div class="p-4 text-center text-xs/5 text-black/75">
            <a class="text-yellow-500 hover:underline" href="<?= url('/login') ?>" data-auth-open="login">Войдите</a> или <a class="text-yellow-500 hover:underline" href="<?= url('/register') ?>" data-auth-open="register">зарегистрируйтесь</a>, чтобы отвечать в темах.
        </div>
    <?php elseif (!can('post.create')): ?>
        <div class="p-4 text-center text-xs/5 text-black/75">Ваша роль не позволяет писать сообщения.</div>
    <?php elseif (!empty($topic['is_closed'])): ?>
        <div class="p-4 text-center text-xs/5 text-black/75">Тема закрыта — новые ответы недоступны.</div>
    <?php else: ?>
        <?php $replyOpen = old('body') !== ''; ?>
        <div class="reply-box<?= $replyOpen ? ' is-open' : '' ?>" id="reply" data-reply>
            <form method="post" action="<?= url('/topic/' . $topic['id'] . '/reply') ?>" data-editor-form>
                <?= csrf_field() ?>
                <button type="button" class="reply-box__trigger" data-reply-trigger<?= $replyOpen ? ' hidden' : '' ?>>Ответ...</button>
                <div class="reply-box__body" data-reply-body<?= $replyOpen ? '' : ' hidden' ?>>
                    <div class="field">
                        <textarea id="body" name="body" data-easymde placeholder="Ваш ответ в формате Markdown…"><?= old('body') ?></textarea>
                        <small class="muted"><?php $minBody = (int)\App\Models\Post::minBody(); ?><?= $minBody > 0 ? 'От ' . $minBody . ' до ' : 'Максимум ' ?><?= (int)\App\Models\Post::maxBody() ?> символов.</small>
                    </div>
                    <div class="form-actions">
                        <?= \App\Core\View::partial('partials/attachment/button') ?>
                        <?= \App\Core\View::partial('partials/schedule/picker') ?>
                        <button type="submit" class="btn btn--primary">Отправить</button>
                        <span class="muted">Ctrl+Enter — быстрая отправка</span>
                    </div>
                </div>
            </form>
        </div>
    <?php endif; ?>
</section>

<?= paginate_links($pagination) ?>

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