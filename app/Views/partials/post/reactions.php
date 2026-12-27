<?php
/**
 * Реакции под сообщением: чипы со счётчиками (каждый — форма-тумблер) и
 * пикер доступных. Без JS формы работают обычным POST; reactions.js
 * перехватывает submit и обновляет чипы из JSON. Гостям видны только счётчики.
 *
 * @var array $topic
 * @var array $post
 */
$topicId = (int)$topic['id'];
$postId  = (int)$post['id'];
$panel = \App\Models\Reaction::panelForPost($topicId, $postId, (int)$post['author_id'], !empty($topic['is_closed']));
if (!$panel['enabled'] || ($panel['items'] === [] && !$panel['can_add'])) return;
$page   = max(1, (int)($_GET['page'] ?? 1));
$action = url('/topic/' . $topicId . '/post/' . $postId . '/react');
$return = topic_url($topicId, $page, 'post-' . $postId);
?>
<div class="flex flex-wrap items-center gap-2 px-4 pb-4" data-reactions
     data-action="<?= e($action) ?>" data-return="<?= e($return) ?>" data-csrf-url="<?= e(url('/auth/csrf')) ?>">
    <span class="flex flex-wrap items-center gap-2" data-reaction-chips>
        <?php foreach ($panel['items'] as $item): ?>
            <form method="post" action="<?= e($action) ?>" class="inline" data-reaction-form>
                <?= csrf_field() ?>
                <input type="hidden" name="reaction_id" value="<?= (int)$item['id'] ?>">
                <input type="hidden" name="return_to" value="<?= e($return) ?>">
                <button type="submit" class="reaction-chip<?= $item['mine'] ? ' is-mine' : '' ?>"
                        aria-pressed="<?= $item['mine'] ? 'true' : 'false' ?>" title="<?= e($item['title']) ?>">
                    <img src="<?= e($item['url']) ?>" alt="<?= e($item['title']) ?>" width="20" height="20" loading="lazy">
                    <span><?= (int)$item['count'] ?></span>
                </button>
            </form>
        <?php endforeach; ?>
    </span>
    <?php if ($panel['can_add'] && $panel['picker'] !== []): ?>
        <details class="reaction-picker" data-reaction-picker>
            <summary class="reaction-chip" title="Добавить реакцию"><i class="fa-regular fa-face-smile" aria-hidden="true"></i>+</summary>
            <div class="reaction-picker__pop">
                <?php foreach ($panel['picker'] as $r): ?>
                    <form method="post" action="<?= e($action) ?>" data-reaction-form>
                        <?= csrf_field() ?>
                        <input type="hidden" name="reaction_id" value="<?= (int)$r['id'] ?>">
                        <input type="hidden" name="return_to" value="<?= e($return) ?>">
                        <button type="submit" class="reaction-picker__item" title="<?= e($r['title']) ?>">
                            <img src="<?= e($r['url']) ?>" alt="<?= e($r['title']) ?>" width="24" height="24" loading="lazy">
                        </button>
                    </form>
                <?php endforeach; ?>
            </div>
        </details>
    <?php endif; ?>
</div>