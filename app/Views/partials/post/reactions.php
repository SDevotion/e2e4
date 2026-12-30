<?php
/**
 * Реакции под сообщением и в карточке ленты: чипы со счётчиками и пикер.
 * Авторизованный с правом reaction.use — формы-тумблеры (reactions.js
 * перехватывает submit и обновляет чипы из JSON; без JS — обычный POST).
 * Без права reaction.use — неинтерактивные span: сервер тумблер отклонит,
 * предлагать его не нужно. Гость — клик открывает окно входа (data-auth-open,
 * как везде на форуме). Чужих приватных реакций в пикере нет вовсе — их
 * отсекает модель; иконки уже стоящих отметок рисуются как обычно.
 *
 * Тултип при наведении/фокусе рисует reactions.js из data-reaction-tip чипа
 * (иконка, название, счётчик, первые имена) — одинаково для всех трёх видов
 * чипов. data-details-url блока — адрес модалки состава отметок.
 *
 * @var array       $topic
 * @var array       $post
 * @var string|null $returnTo необязательный адрес возврата (лента шлёт корень темы)
 */
$topicId = (int)$topic['id'];
$postId  = (int)$post['id'];
$panel = \App\Models\Reaction::panelForPost($topicId, $postId, (int)$post['author_id'], !empty($topic['is_closed']));
$isGuest = !empty($panel['guest']);
$canUse  = !empty($panel['can_use']);
$showPicker = ($panel['can_add'] || $isGuest) && $panel['picker'] !== [];
if (!$panel['enabled'] || ($panel['items'] === [] && !$showPicker)) return;
$page   = max(1, (int)($_GET['page'] ?? 1));
$action = url('/topic/' . $topicId . '/post/' . $postId . '/react');
$return = $returnTo ?? topic_url($topicId, $page, 'post-' . $postId);
$loginUrl = url('/login');
$detailsUrl = url('/topic/' . $topicId . '/post/' . $postId . '/reactions');
// Данные тултипа — JSON в атрибуте: json_encode делает строку целостной,
// e() экранирует её для HTML-атрибута (двойной контекст, как confirm_attr).
$tipAttr = static function (array $item): string {
    return e(json_encode([
        'id'    => (int)$item['id'],
        'title' => (string)$item['title'],
        'url'   => (string)$item['url'],
        'count' => (int)$item['count'],
        'users' => array_values($item['users'] ?? []),
    ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE));
};
?>
<div class="flex flex-wrap items-center gap-2 px-4 pb-4" data-reactions
     data-action="<?= e($action) ?>" data-return="<?= e($return) ?>" data-csrf-url="<?= e(url('/auth/csrf')) ?>"
     data-details-url="<?= e($detailsUrl) ?>">
    <span class="flex flex-wrap items-center gap-2" data-reaction-chips aria-live="polite">
        <?php foreach ($panel['items'] as $item): ?>
            <?php if ($isGuest): ?>
                <a class="reaction-chip" href="<?= e($loginUrl) ?>" data-auth-open="login" title="<?= e($item['title']) ?>"
                   data-reaction-tip="<?= $tipAttr($item) ?>">
                    <img src="<?= e($item['url']) ?>" alt="<?= e($item['title']) ?>" width="20" height="20" loading="lazy">
                    <span><?= (int)$item['count'] ?></span>
                </a>
            <?php elseif ($canUse): ?>
                <form method="post" action="<?= e($action) ?>" class="inline" data-reaction-form>
                    <?= csrf_field() ?>
                    <input type="hidden" name="reaction_id" value="<?= (int)$item['id'] ?>">
                    <input type="hidden" name="return_to" value="<?= e($return) ?>">
                    <input type="hidden" name="desired" value="<?= $item['mine'] ? 'off' : 'on' ?>">
                    <button type="submit" class="reaction-chip<?= $item['mine'] ? ' is-mine' : '' ?>"
                            aria-pressed="<?= $item['mine'] ? 'true' : 'false' ?>" title="<?= e($item['title']) ?>"
                            data-reaction-tip="<?= $tipAttr($item) ?>">
                        <img src="<?= e($item['url']) ?>" alt="<?= e($item['title']) ?>" width="20" height="20" loading="lazy">
                        <span><?= (int)$item['count'] ?></span>
                    </button>
                </form>
            <?php else: ?>
                <span class="reaction-chip<?= $item['mine'] ? ' is-mine' : '' ?>" title="<?= e($item['title']) ?>"
                      data-reaction-tip="<?= $tipAttr($item) ?>">
                    <img src="<?= e($item['url']) ?>" alt="<?= e($item['title']) ?>" width="20" height="20" loading="lazy">
                    <span><?= (int)$item['count'] ?></span>
                </span>
            <?php endif; ?>
        <?php endforeach; ?>
    </span>
    <?php if ($showPicker): ?>
        <?php if ($isGuest): ?>
            <a class="reaction-chip" href="<?= e($loginUrl) ?>" data-auth-open="login" title="Добавить реакцию"><i class="fa-regular fa-face-smile" aria-hidden="true"></i>+</a>
        <?php else: ?>
            <details class="reaction-picker" data-reaction-picker data-dropdown>
                <summary class="reaction-chip" title="Добавить реакцию"><i class="fa-regular fa-face-smile" aria-hidden="true"></i>+</summary>
                <div class="reaction-picker__pop">
                    <?php foreach ($panel['picker'] as $r): ?>
                        <form method="post" action="<?= e($action) ?>" data-reaction-form>
                            <?= csrf_field() ?>
                            <input type="hidden" name="reaction_id" value="<?= (int)$r['id'] ?>">
                            <input type="hidden" name="return_to" value="<?= e($return) ?>">
                            <input type="hidden" name="desired" value="on">
                            <button type="submit" class="reaction-picker__item" title="<?= e($r['title']) ?>">
                                <img src="<?= e($r['url']) ?>" alt="<?= e($r['title']) ?>" width="24" height="24" loading="lazy">
                            </button>
                        </form>
                    <?php endforeach; ?>
                </div>
            </details>
        <?php endif; ?>
    <?php endif; ?>
</div>