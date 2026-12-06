/**
 * UI каркаса: dropdown-меню (шапка + действия сообщений) и сворачивание
 * категорий в правой колонке.
 *
 * Разметка работает и без JS (<details>): скрипт только добавляет удобство —
 *  - одновременно открыто одно меню, закрытие по клику вне и по Esc;
 *  - состояние категорий запоминается в localStorage;
 *  - категория текущего раздела всегда раскрыта.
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
    });
})();