/**
 * Панель администрации: вкладки категорий на главной (/admin).
 *
 * Разметка работает без JS: список вкладок скрыт, все панели видны одна
 * под другой с заголовками. Скрипт показывает вкладки, оставляет активной
 * одну панель, синхронизирует aria-состояния, поддерживает стрелки/Home/End,
 * хранит выбор в localStorage и в hash (#forum и т.п.) — возврат со страницы
 * раздела открывает ту же категорию.
 */
(function () {
    'use strict';

    var KEY = 'forum:admintab';

    function initAdminTabs() {
        var wrap = document.querySelector('[data-admin-tabs]');
        if (!wrap) return;

        var tablist = wrap.querySelector('[data-admin-tablist]');
        var tabs = Array.prototype.slice.call(wrap.querySelectorAll('[data-admin-tab]'));
        if (!tablist || tabs.length === 0) return;

        var panels = {};
        wrap.querySelectorAll('[data-admin-panel]').forEach(function (panel) {
            panels[panel.getAttribute('data-admin-panel')] = panel;
        });

        function nameOf(tab) { return tab.getAttribute('data-admin-tab'); }

        function tabByName(name) {
            for (var i = 0; i < tabs.length; i++) {
                if (nameOf(tabs[i]) === name) return tabs[i];
            }
            return null;
        }

        var current = null;

        function activate(name, focus) {
            var tab = tabByName(name);
            if (!tab || !panels[name]) return;
            current = name;

            tabs.forEach(function (other) {
                var active = other === tab;
                other.classList.toggle('is-active', active);
                other.setAttribute('aria-selected', active ? 'true' : 'false');
                other.tabIndex = active ? 0 : -1;
            });

            Object.keys(panels).forEach(function (key) {
                panels[key].hidden = key !== name;
            });

            try { localStorage.setItem(KEY, name); } catch (e) {}
            if (window.history && history.replaceState) history.replaceState(null, '', '#' + name);
            if (focus) tab.focus();
        }

        // Стартовая категория: hash → сохранённый выбор → первая вкладка.
        var initial = (window.location.hash || '').replace(/^#/, '');
        if (!tabByName(initial)) {
            try { initial = localStorage.getItem(KEY) || ''; } catch (e) { initial = ''; }
        }
        if (!tabByName(initial)) initial = nameOf(tabs[0]);

        tablist.hidden = false;
        // Название категории уже на вкладке — заголовок панели не нужен.
        wrap.querySelectorAll('[data-admin-panel-title]').forEach(function (title) {
            title.hidden = true;
        });

        tabs.forEach(function (tab) {
            tab.addEventListener('click', function () { activate(nameOf(tab), false); });

            tab.addEventListener('keydown', function (event) {
                var index = tabs.indexOf(tab);
                var next = null;
                if (event.key === 'ArrowRight') next = tabs[(index + 1) % tabs.length];
                else if (event.key === 'ArrowLeft') next = tabs[(index - 1 + tabs.length) % tabs.length];
                else if (event.key === 'Home') next = tabs[0];
                else if (event.key === 'End') next = tabs[tabs.length - 1];
                if (!next) return;
                event.preventDefault();
                activate(nameOf(next), true);
            });
        });

        window.addEventListener('hashchange', function () {
            var name = (window.location.hash || '').replace(/^#/, '');
            if (tabByName(name) && name !== current) activate(name, false);
        });

        activate(initial, false);
    }

    document.addEventListener('DOMContentLoaded', initAdminTabs);
})();