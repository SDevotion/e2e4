<?php
/**
 * Модальное окно «Реакции» — состав отметок сообщения. Рендерится в
 * layouts/main.php, когда на странице есть блоки data-reactions (гостям тоже:
 * счётчики и состав публичные). Одно общее окно на все чипы: ссылку
 * «и ещё N человек…» из тултипа открывает reactions.js, он же грузит данные
 * GET-запросом /topic/{t}/post/{p}/reactions и переключает реакции слева.
 * Форма и CSRF здесь не нужны — только чтение, сессия гостя не стартует
 * (гостевой micro-cache страницы не ломается Set-Cookie).
 *
 * Каркас — как у готового окна жалобы (partials/report/modal.php): <dialog>,
 * шапка с ✕, клик по затемнённому фону закрывает, Esc — нативно.
 * m-auto обязателен: preflight Tailwind обнуляет margin, из-за чего
 * <dialog> открылся бы в левом верхнем углу.
 *
 * data-user-url — база ссылок на профили (JS достраивает id, не зная basePath).
 */
?>
<dialog data-reactions-modal data-user-url="<?= e(url('/user/')) ?>" aria-labelledby="reactions-modal-title"
        class="w-full max-w-110 rounded-xl shadow-sm bg-white m-auto backdrop:bg-black/50">
    <div class="flex items-center justify-between gap-4 p-4 border-b border-zinc-200">
        <h2 id="reactions-modal-title" class="text-sm/5 font-medium text-black/75">Реакции</h2>
        <button type="button" class="rounded-full border border-zinc-200 cursor-pointer text-xs/5 text-black/75 min-h-7 min-w-7 hover:border-yellow-500" data-reactions-close aria-label="Закрыть">✕</button>
    </div>

    <div class="flex items-stretch overflow-hidden" style="max-height: 60vh">
        <div class="w-36 shrink-0 border-r border-zinc-200 overflow-y-auto p-2 flex flex-col gap-1"
             data-reactions-list aria-label="Реакции сообщения"></div>
        <div class="flex-1 min-w-0 overflow-y-auto p-2" data-reactions-users aria-label="Пользователи, поставившие реакцию"></div>
    </div>

    <p class="px-4 py-3 text-xs/5 text-black/50 border-t border-zinc-200" data-reactions-status hidden></p>
</dialog>
