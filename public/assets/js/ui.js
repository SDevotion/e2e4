/**
 * UI каркаса: dropdown-меню, сворачивание категорий, посадка на непрочитанное,
 * подсветка целевого сообщения и модальные окна входа/регистрации.
 *
 * Разметка работает и без JS (<details>, :target). Скрипт добавляет:
 *  - одновременно открыто одно меню, закрытие по клику вне и по Esc;
 *  - состояние категорий в localStorage, категория текущего раздела раскрыта;
 *  - лендинг: адрес корректируется history.replaceState, сообщение подсвечивается
 *    классом .is-target и скроллится (replaceState НЕ обновляет :target);
 *  - подсветка любого #post-N на загрузке и при hashchange;
 *  - фейд у обрезанных по высоте превью сообщений в ленте;
 *  - вход/регистрация в <dialog>: ссылки data-auth-open открывают модалку,
 *    форма уходит fetch'ем, ошибки показываются в окне (без JS ссылки ведут
 *    на запасные страницы /login и /register).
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

    /**
     * Модальные окна входа и регистрации (partials/auth/modals.php, только гости).
     *
     * Клик по data-auth-open="login|register" открывает <dialog>; без JS ссылка
     * остаётся обычной и ведёт на страницу /login или /register. Отправка формы —
     * fetch с X-Requested-With: сервер отвечает JSON'ом, ошибки рендерятся
     * в окне, успех — переход по адресу из ответа (страница перезагружается
     * уже с новым состоянием входа). Не-JSON ответ (например, страница ошибки) —
     * запасная обычная отправка формы.
     *
     * CSRF-токен запрашивается лениво при первом открытии (GET /auth/csrf):
     * гостевые страницы кэшируются без сессии, csrf_field() в разметке модалок
     * стартовал бы сессию и Set-Cookie на каждом гостевом хите.
     */
    function initAuthModals() {
        var wrap = document.querySelector('[data-auth-modals]');
        if (!wrap) return;

        var csrfUrl = wrap.getAttribute('data-csrf-url') || '';
        var modals = {};
        wrap.querySelectorAll('[data-auth-modal]').forEach(function (dialog) {
            modals[dialog.getAttribute('data-auth-modal')] = dialog;
        });

        var token = '';
        var tokenRequest = null;

        function applyToken(value) {
            token = value;
            wrap.querySelectorAll('[data-auth-token]').forEach(function (input) {
                input.value = value;
            });
        }

        function ensureToken() {
            if (token) return Promise.resolve(token);
            if (!tokenRequest) {
                tokenRequest = fetch(csrfUrl, {
                    credentials: 'same-origin',
                    headers: {'X-Requested-With': 'XMLHttpRequest'}
                }).then(function (response) {
                    if (!response.ok) throw new Error('csrf http ' + response.status);
                    return response.json();
                }).then(function (data) {
                    if (!data || !data.token) throw new Error('csrf empty');
                    applyToken(String(data.token));
                    return token;
                }).catch(function (error) {
                    tokenRequest = null; // разрешаем повторную попытку при следующем открытии
                    throw error;
                });
            }
            return tokenRequest;
        }

        function clearErrors(dialog) {
            var box = dialog.querySelector('[data-auth-errors]');
            if (box) { box.innerHTML = ''; box.hidden = true; }
        }

        function showErrors(dialog, messages) {
            var box = dialog.querySelector('[data-auth-errors]');
            if (!box) return;
            box.innerHTML = '';
            if (!messages || !messages.length) messages = ['Не удалось выполнить запрос. Попробуйте ещё раз.'];
            messages.forEach(function (message) {
                var p = document.createElement('p');
                p.className = 'alert alert--error';
                p.textContent = String(message);
                box.appendChild(p);
            });
            box.hidden = false;
        }

        function open(name) {
            var dialog = modals[name];
            if (!dialog) return;
            Object.keys(modals).forEach(function (key) {
                if (modals[key].open) modals[key].close();
            });
            clearErrors(dialog);
            dialog.showModal();
            var first = dialog.querySelector('input[name="username"]');
            if (first) first.focus();
            ensureToken().catch(function () {
                showErrors(dialog, ['Не удалось загрузить форму. Обновите страницу или откройте страницу входа по ссылке.']);
            });
        }

        // Делегирование: шапка, ссылки в темах/разделах/опросах и переключатели
        // «Зарегистрируйтесь»/«Войти» внутри самих окон
        document.addEventListener('click', function (event) {
            // Модификаторы/средняя кнопка — пусть ссылка откроется в новой вкладке
            if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
            var trigger = event.target.closest ? event.target.closest('[data-auth-open]') : null;
            if (!trigger) return;
            var name = trigger.getAttribute('data-auth-open');
            if (!modals[name]) return; // модалки нет — ссылка работает как обычная
            event.preventDefault();
            open(name);
        });

        Object.keys(modals).forEach(function (name) {
            var dialog = modals[name];

            dialog.querySelectorAll('[data-auth-close]').forEach(function (button) {
                button.addEventListener('click', function () { dialog.close(); });
            });

            // Клик по затемнённому фону закрывает окно (Esc — нативно в <dialog>)
            dialog.addEventListener('click', function (event) {
                if (event.target === dialog) dialog.close();
            });

            var form = dialog.querySelector('[data-auth-form]');
            if (!form) return;

            var submit = form.querySelector('button[type="submit"]');
            var submitLabel = submit ? submit.textContent : '';
            var busy = false;

            function setBusy(on) {
                busy = on;
                if (submit) {
                    submit.disabled = on;
                    submit.textContent = on ? 'Подождите…' : submitLabel;
                }
            }

            form.addEventListener('submit', function (event) {
                event.preventDefault(); // нативная валидация required/minlength уже прошла
                if (busy) return;
                clearErrors(dialog);
                setBusy(true);

                ensureToken().then(function () {
                    var body = new FormData(form);
                    // После входа остаёмся на странице, с которой открыли модалку
                    body.set('return', window.location.pathname + window.location.search + window.location.hash);
                    return fetch(form.action, {
                        method: 'POST',
                        body: body,
                        credentials: 'same-origin',
                        headers: {'X-Requested-With': 'XMLHttpRequest'}
                    });
                }).then(function (response) {
                    if (response.status === 419) {
                        // Сессия формы устарела: обновляем токен и просим повторить
                        applyToken('');
                        tokenRequest = null;
                        return ensureToken().then(function () {
                            setBusy(false);
                            showErrors(dialog, ['Сессия формы устарела. Попробуйте ещё раз.']);
                            return null;
                        });
                    }
                    var type = response.headers.get('Content-Type') || '';
                    if (type.indexOf('application/json') === -1) {
                        // Не JSON (страница ошибки и т.п.) — обычная отправка формы
                        form.submit();
                        return null;
                    }
                    return response.json();
                }).then(function (data) {
                    if (!data) return;
                    if (data.redirect) {
                        window.location.assign(String(data.redirect));
                        return; // страница перезагрузится, flash покажется на ней
                    }
                    setBusy(false);
                    if (data.old) {
                        Object.keys(data.old).forEach(function (key) {
                            var input = form.elements[key];
                            if (input && input.type !== 'password') input.value = String(data.old[key]);
                        });
                    }
                    showErrors(dialog, data.errors);
                }).catch(function () {
                    setBusy(false);
                    showErrors(dialog, ['Ошибка сети. Проверьте соединение и попробуйте ещё раз.']);
                });
            });
        });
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

        initAuthModals();
    });
})();