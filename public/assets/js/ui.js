/**
 * UI каркаса: dropdown-меню, сворачивание категорий, посадка на непрочитанное
 * и подсветка целевого сообщения.
 *
 * Разметка работает и без JS (<details>, :target). Скрипт добавляет:
 *  - одновременно открыто одно меню, закрытие по клику вне и по Esc;
 *  - состояние категорий в localStorage, категория текущего раздела раскрыта;
 *  - лендинг: адрес корректируется history.replaceState, сообщение подсвечивается
 *    классом .is-target и скроллится (replaceState НЕ обновляет :target);
 *  - подсветка любого #post-N на загрузке и при hashchange;
 *  - фейд у обрезанных по высоте превью сообщений в ленте.
 */
(function () {
    'use strict';

    var KEY = 'forum:sidecats';

    function readState() {
        try { return JSON.parse(localStorage.getItem(KEY) || '{}') || {}; } catch (e) { return {}; }
    }

    function writeState(state) {
        try { localStorage.setItem(KEY, JSON.stringify(state)); } catch (e) {}
    }

    /** Ставит .is-target на сообщение из #post-N, возвращает его (или null). */
    function markTarget() {
        document.querySelectorAll('.is-target').forEach(function (el) {
            el.classList.remove('is-target');
        });

        var match = /^#post-(\d+)$/.exec(window.location.hash || '');
        if (!match) return null;

        var el = document.getElementById('post-' + match[1]);
        if (el) el.classList.add('is-target');
        return el;
    }

    /** Посадка на первое непрочитанное: адрес, подсветка, скролл. */
    function applyLanding() {
        var landing = document.querySelector('[data-landing]');
        if (!landing) return false;

        var url = landing.getAttribute('data-landing-url');
        if (url && window.history && history.replaceState) history.replaceState(null, '', url);

        var target = markTarget();
        if (target && target.scrollIntoView) target.scrollIntoView({block: 'start'});
        return true;
    }

    document.addEventListener('DOMContentLoaded', function () {
        var menus = document.querySelectorAll('[data-dropdown]');

        menus.forEach(function (menu) {
            menu.addEventListener('toggle', function () {
                if (!menu.open) return;
                menus.forEach(function (other) { if (other !== menu) other.open = false; });
            });

            // выбор пункта закрывает меню (в т.ч. перед отправкой формы)
            menu.addEventListener('click', function (event) {
                var item = event.target.closest ? event.target.closest('.menu__item') : null;
                if (item) menu.open = false;
            });
        });

        if (menus.length) {
            document.addEventListener('click', function (event) {
                menus.forEach(function (menu) {
                    if (menu.open && !menu.contains(event.target)) menu.open = false;
                });
            });

            document.addEventListener('keydown', function (event) {
                if (event.key !== 'Escape') return;
                menus.forEach(function (menu) {
                    if (!menu.open) return;
                    menu.open = false;
                    var summary = menu.querySelector('summary');
                    if (summary) summary.focus();
                });
            });
        }

        var sidebar = document.querySelector('[data-current-category]');
        var currentId = sidebar ? sidebar.getAttribute('data-current-category') : '0';
        var state = readState();

        document.querySelectorAll('[data-cat]').forEach(function (block) {
            var id = block.getAttribute('data-cat');

            if (id === currentId && currentId !== '0') {
                block.open = true;
            } else if (Object.prototype.hasOwnProperty.call(state, id)) {
                block.open = !!state[id];
            }

            block.addEventListener('toggle', function () {
                var next = readState();
                next[id] = block.open;
                writeState(next);
            });
        });

        // Превью сообщения в ленте: фейд снизу, только если текст обрезан по высоте.
        // Повторяем на load — картинки могут дорисоваться позже и изменить высоту.
        function markClamped() {
            document.querySelectorAll('.feed-item__text').forEach(function (el) {
                el.classList.toggle('is-clamped', el.scrollHeight > el.clientHeight + 1);
            });
        }
        markClamped();
        window.addEventListener('load', markClamped);

        if (!applyLanding()) markTarget();
        window.addEventListener('hashchange', markTarget);
    });
})();