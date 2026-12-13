/**
 * UI каркаса: dropdown-меню, сворачивание категорий, посадка на непрочитанное,
 * подсветка целевого сообщения, модальные окна авторизации, жалобы и смены роли.
 *
 * Разметка работает и без JS (<details>, :target). Скрипт добавляет:
 *  - одновременно открыто одно меню, закрытие по клику вне и по Esc;
 *  - состояние категорий в localStorage, категория текущего раздела раскрыта;
 *  - лендинг: адрес корректируется history.replaceState, сообщение подсвечивается
 *    классом .is-target и скроллится (replaceState НЕ обновляет :target);
 *  - подсветка любого #post-N на загрузке и при hashchange;
 *  - фейд у обрезанных по высоте превью сообщений в ленте;
 *  - вход/регистрация/восстановление/активация/сброс в <dialog>: ссылки
 *    data-auth-open открывают модалку, форма уходит fetch'ем, ошибки и
 *    уведомления показываются в окне (без JS ссылки ведут на запасные страницы).
 *    Запасная страница (data-auth-page) открывает своё окно сразу и переносит
 *    в него flash-сообщения страницы;
 *  - жалоба в <dialog>: ссылки data-report-open открывают общее окно жалобы,
 *    адрес и подпись объекта берутся из ссылки, ответ показывается в окне;
 *  - смена роли в <dialog> (админка): кнопки data-role-open открывают общее окно,
 *    адрес/имя/текущая роль берутся из кнопки; без JS работает запасная select+OK.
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
     * Модальные окна авторизации (partials/auth/modals.php, только гости).
     *
     * Клик по data-auth-open="login|register|forgot|activate" открывает <dialog>;
     * без JS ссылка остаётся обычной и ведёт на запасную страницу. Отправка
     * формы — fetch с X-Requested-With: сервер отвечает JSON'ом, ошибки и
     * уведомления рендерятся в окне, успех — переход по адресу из ответа либо
     * переключение на другое окно (switch). Не-JSON ответ (страница ошибки) —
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

        // Запасная страница помечена data-auth-page: с JS её окно открывается
        // сразу, а flash-сообщения страницы переезжают в окно.
        var pageMarker = document.querySelector('[data-auth-page]');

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

        function messagesBox(dialog) {
            return dialog.querySelector('[data-auth-messages]');
        }

        function clearMessages(dialog) {
            var box = messagesBox(dialog);
            if (box) { box.innerHTML = ''; box.hidden = true; }
        }

        function appendAlert(dialog, text, kind) {
            var box = messagesBox(dialog);
            if (!box) return;
            var p = document.createElement('p');
            p.className = 'alert alert--' + kind;
            p.textContent = String(text);
            box.appendChild(p);
            box.hidden = false;
        }

        function showErrors(dialog, messages) {
            if (!messages || !messages.length) messages = ['Не удалось выполнить запрос. Попробуйте ещё раз.'];
            messages.forEach(function (message) { appendAlert(dialog, message, 'error'); });
        }

        function showNotice(dialog, message, ok) {
            appendAlert(dialog, message, ok ? 'success' : 'error');
        }

        function fillOld(form, old) {
            if (!form || !old) return;
            Object.keys(old).forEach(function (key) {
                var input = form.elements[key];
                if (input && input.type !== 'password') input.value = String(old[key]);
            });
        }

        function open(name) {
            var dialog = modals[name];
            if (!dialog) return;
            Object.keys(modals).forEach(function (key) {
                if (modals[key].open) modals[key].close();
            });
            clearMessages(dialog);
            dialog.showModal();
            var first = dialog.querySelector('input:not([type="hidden"])');
            if (first) first.focus();
            ensureToken().catch(function () {
                showErrors(dialog, ['Не удалось загрузить форму. Обновите страницу или откройте страницу входа по ссылке.']);
            });
        }

        // Делегирование: шапка, ссылки в темах/разделах/опросах и переключатели
        // между окнами («Зарегистрируйтесь», «Забыли пароль?» и т.п.)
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
                clearMessages(dialog);
                setBusy(true);

                ensureToken().then(function () {
                    var body = new FormData(form);
                    // На запасных страницах return не шлём: после входа уходим на
                    // intended или главную, а не обратно на /reset-password/{token}
                    if (!pageMarker) {
                        body.set('return', window.location.pathname + window.location.search + window.location.hash);
                    }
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
                    if (data.switch && modals[data.switch]) {
                        // Например, регистрация → активация: открываем другое окно
                        setBusy(false);
                        var target = modals[data.switch];
                        open(data.switch);
                        if (data.message) showNotice(target, data.message, data.ok !== false);
                        fillOld(target.querySelector('[data-auth-form]'), data.old);
                        return;
                    }
                    if (data.redirect) {
                        window.location.assign(String(data.redirect));
                        return; // страница перезагрузится, flash покажется на ней
                    }
                    setBusy(false);
                    fillOld(form, data.old);
                    if (data.message) {
                        showNotice(dialog, data.message, data.ok !== false);
                        return;
                    }
                    showErrors(dialog, data.errors);
                }).catch(function () {
                    setBusy(false);
                    showErrors(dialog, ['Ошибка сети. Проверьте соединение и попробуйте ещё раз.']);
                });
            });
        });

        // Автооткрытие на запасной странице + перенос flash-сообщений в окно
        if (pageMarker) {
            var pageName = pageMarker.getAttribute('data-auth-page');
            if (modals[pageName]) {
                open(pageName);
                var box = messagesBox(modals[pageName]);
                if (box) {
                    document.querySelectorAll('main .alert').forEach(function (alert) {
                        box.appendChild(alert);
                        box.hidden = false;
                    });
                }
            }
        }
    }

    /**
     * Модальное окно жалобы (partials/report/modal.php, вошедшие с report.create).
     *
     * Одно общее окно на все типы жалоб: клик по data-report-open подставляет
     * адрес отправки (href ссылки) и подпись объекта (data-report-label).
     * Отправка — fetch с X-Requested-With: ошибки и уведомление об успехе
     * показываются в окне. Без JS ссылка ведёт на запасную страницу /report/...
     * Запасная страница (data-report-page) открывает окно сразу с готовой формой.
     * CSRF-токен вшит в форму (страницы вошедших не кэшируются гостевым кэшем).
     */
    function initReportModal() {
        var dialog = document.querySelector('[data-report-modal]');
        if (!dialog) return;

        var form = dialog.querySelector('[data-report-form]');
        if (!form) return;
        var context = dialog.querySelector('[data-report-context]');
        var box = dialog.querySelector('[data-report-messages]');
        var reason = form.elements['reason'];
        var submit = form.querySelector('button[type="submit"]');
        var submitLabel = submit ? submit.textContent : '';
        var busy = false;
        var pageMarker = document.querySelector('[data-report-page]');

        function clearMessages() {
            if (box) { box.innerHTML = ''; box.hidden = true; }
        }

        function appendAlert(text, kind) {
            if (!box) return;
            var p = document.createElement('p');
            p.className = 'alert alert--' + kind;
            p.textContent = String(text);
            box.appendChild(p);
            box.hidden = false;
        }

        function showErrors(messages) {
            if (!messages || !messages.length) messages = ['Не удалось отправить жалобу. Попробуйте ещё раз.'];
            messages.forEach(function (message) { appendAlert(message, 'error'); });
        }

        function setBusy(on) {
            busy = on;
            if (submit) {
                submit.disabled = on;
                submit.textContent = on ? 'Подождите…' : submitLabel;
            }
        }

        function open(actionUrl, label) {
            if (actionUrl) form.action = actionUrl;
            if (context && label) {
                context.textContent = 'Вы жалуетесь на: ' + label;
                context.hidden = false;
            }
            clearMessages();
            dialog.showModal();
            if (reason) reason.focus();
        }

        // Делегирование: «Пожаловаться» в тулбаре темы, меню сообщения, профиле
        document.addEventListener('click', function (event) {
            if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
            var trigger = event.target.closest ? event.target.closest('[data-report-open]') : null;
            if (!trigger) return;
            event.preventDefault();
            var menu = trigger.closest('details[data-dropdown]');
            if (menu) menu.open = false; // закрываем dropdown сообщения
            open(trigger.href, trigger.getAttribute('data-report-label') || '');
        });

        dialog.querySelectorAll('[data-report-close]').forEach(function (button) {
            button.addEventListener('click', function () { dialog.close(); });
        });

        // Клик по затемнённому фону закрывает окно (Esc — нативно в <dialog>)
        dialog.addEventListener('click', function (event) {
            if (event.target === dialog) dialog.close();
        });

        form.addEventListener('submit', function (event) {
            event.preventDefault(); // нативная валидация required/minlength уже прошла
            if (busy) return;
            clearMessages();
            setBusy(true);

            fetch(form.action, {
                method: 'POST',
                body: new FormData(form),
                credentials: 'same-origin',
                headers: {'X-Requested-With': 'XMLHttpRequest'}
            }).then(function (response) {
                if (response.status === 419) {
                    // Сессия формы устарела: обновляем токен и просим повторить
                    return fetch(dialog.getAttribute('data-csrf-url') || '', {
                        credentials: 'same-origin',
                        headers: {'X-Requested-With': 'XMLHttpRequest'}
                    }).then(function (r) { return r.ok ? r.json() : null; }).then(function (t) {
                        if (t && t.token && form.elements['_token']) form.elements['_token'].value = String(t.token);
                        setBusy(false);
                        showErrors(['Сессия формы устарела. Попробуйте ещё раз.']);
                        return null;
                    });
                }
                var type = response.headers.get('Content-Type') || '';
                if (type.indexOf('application/json') === -1) {
                    form.submit(); // страница ошибки и т.п. — обычная отправка
                    return null;
                }
                return response.json();
            }).then(function (data) {
                if (!data) return;
                if (data.redirect) {
                    window.location.assign(String(data.redirect));
                    return;
                }
                setBusy(false);
                if (data.old && reason && data.old.reason != null) reason.value = String(data.old.reason);
                if (data.message) {
                    appendAlert(data.message, data.ok !== false ? 'success' : 'error');
                    if (data.ok !== false && reason) reason.value = ''; // успех — очищаем поле
                    return;
                }
                showErrors(data.errors);
            }).catch(function () {
                setBusy(false);
                showErrors(['Ошибка сети. Проверьте соединение и попробуйте ещё раз.']);
            });
        });

        // Автооткрытие на запасной странице жалобы + перенос flash-сообщений
        if (pageMarker) {
            open(null, null);
            if (box) {
                document.querySelectorAll('main .alert').forEach(function (alert) {
                    box.appendChild(alert);
                    box.hidden = false;
                });
            }
        }
    }

    /**
     * Модальное окно смены роли (partials/admin/role-modal.php, /admin/users).
     *
     * Кнопки data-role-open в строках таблицы открывают общее окно: адрес
     * отправки, имя пользователя и текущая роль берутся из data-атрибутов.
     * С JS запасная форма select+«OK» (data-role-fallback) прячется, вместо неё
     * показывается кнопка «Роль»; без JS работает запасная форма.
     * Отправка — fetch с X-Requested-With: успех перезагружает список (роль в
     * таблице обновится), ошибки показываются в окне. CSRF вшит в форму.
     */
    function initRoleModal() {
        var dialog = document.querySelector('[data-role-modal]');
        if (!dialog) return;

        var form = dialog.querySelector('[data-role-form]');
        if (!form) return;
        var select = form.elements['role'];
        var context = dialog.querySelector('[data-role-context]');
        var box = dialog.querySelector('[data-role-messages]');
        var submit = form.querySelector('button[type="submit"]');
        var submitLabel = submit ? submit.textContent : '';
        var busy = false;

        // С JS показываем кнопку «Роль» и прячем запасную форму select+«OK»
        document.querySelectorAll('[data-role-open]').forEach(function (button) {
            button.hidden = false;
            var wrap = button.parentElement;
            var fallback = wrap ? wrap.querySelector('[data-role-fallback]') : null;
            if (fallback) fallback.hidden = true;
        });

        function clearMessages() {
            if (box) { box.innerHTML = ''; box.hidden = true; }
        }

        function appendAlert(text, kind) {
            if (!box) return;
            var p = document.createElement('p');
            p.className = 'alert alert--' + kind;
            p.textContent = String(text);
            box.appendChild(p);
            box.hidden = false;
        }

        function showErrors(messages) {
            if (!messages || !messages.length) messages = ['Не удалось сменить роль. Попробуйте ещё раз.'];
            messages.forEach(function (message) { appendAlert(message, 'error'); });
        }

        function setBusy(on) {
            busy = on;
            if (submit) {
                submit.disabled = on;
                submit.textContent = on ? 'Подождите…' : submitLabel;
            }
        }

        function open(actionUrl, username, current) {
            if (actionUrl) form.action = actionUrl;
            if (context) {
                context.textContent = 'Пользователь: ' + username;
                context.hidden = false;
            }
            if (select && current) select.value = current;
            clearMessages();
            dialog.showModal();
            if (select) select.focus();
        }

        document.addEventListener('click', function (event) {
            if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
            var trigger = event.target.closest ? event.target.closest('[data-role-open]') : null;
            if (!trigger) return;
            event.preventDefault();
            open(
                trigger.getAttribute('data-role-action'),
                trigger.getAttribute('data-role-user') || '',
                trigger.getAttribute('data-role-current') || ''
            );
        });

        dialog.querySelectorAll('[data-role-close]').forEach(function (button) {
            button.addEventListener('click', function () { dialog.close(); });
        });

        dialog.addEventListener('click', function (event) {
            if (event.target === dialog) dialog.close();
        });

        form.addEventListener('submit', function (event) {
            event.preventDefault();
            if (busy) return;
            clearMessages();
            setBusy(true);

            fetch(form.action, {
                method: 'POST',
                body: new FormData(form),
                credentials: 'same-origin',
                headers: {'X-Requested-With': 'XMLHttpRequest'}
            }).then(function (response) {
                if (response.status === 419) {
                    return fetch(dialog.getAttribute('data-csrf-url') || '', {
                        credentials: 'same-origin',
                        headers: {'X-Requested-With': 'XMLHttpRequest'}
                    }).then(function (r) { return r.ok ? r.json() : null; }).then(function (t) {
                        if (t && t.token && form.elements['_token']) form.elements['_token'].value = String(t.token);
                        setBusy(false);
                        showErrors(['Сессия формы устарела. Попробуйте ещё раз.']);
                        return null;
                    });
                }
                var type = response.headers.get('Content-Type') || '';
                if (type.indexOf('application/json') === -1) {
                    form.submit();
                    return null;
                }
                return response.json();
            }).then(function (data) {
                if (!data) return;
                if (data.redirect) {
                    window.location.assign(String(data.redirect));
                    return;
                }
                setBusy(false);
                if (data.message) {
                    appendAlert(data.message, data.ok !== false ? 'success' : 'error');
                    return;
                }
                showErrors(data.errors);
            }).catch(function () {
                setBusy(false);
                showErrors(['Ошибка сети. Проверьте соединение и попробуйте ещё раз.']);
            });
        });
    }

    /**
     * Модальное окно удаления пользователя (partials/admin/delete-modal.php).
     * Кнопки data-delete-open открывают общее окно: адрес, имя и счётчики — из
     * data-атрибутов. С JS запасная форма select+«OK» (data-delete-fallback)
     * прячется, вместо неё показывается кнопка «Удалить»; без JS — запасная форма.
     * Режим по умолчанию — анонимизация; предупреждение обновляется при смене.
     */
    function initDeleteModal() {
        var dialog = document.querySelector('[data-delete-modal]');
        if (!dialog) return;

        var form = dialog.querySelector('[data-delete-form]');
        if (!form) return;
        var select = form.elements['mode'];
        var context = dialog.querySelector('[data-delete-context]');
        var warning = dialog.querySelector('[data-delete-warning]');
        var box = dialog.querySelector('[data-delete-messages]');
        var submit = form.querySelector('button[type="submit"]');
        var submitLabel = submit ? submit.textContent : '';
        var busy = false;

        document.querySelectorAll('[data-delete-open]').forEach(function (button) {
            button.hidden = false;
            var wrap = button.parentElement;
            var fallback = wrap ? wrap.querySelector('[data-delete-fallback]') : null;
            if (fallback) fallback.hidden = true;
        });

        function clearMessages() { if (box) { box.innerHTML = ''; box.hidden = true; } }
        function appendAlert(text, kind) {
            if (!box) return;
            var p = document.createElement('p');
            p.className = 'alert alert--' + kind;
            p.textContent = String(text);
            box.appendChild(p);
            box.hidden = false;
        }
        function showErrors(messages) {
            if (!messages || !messages.length) messages = ['Не удалось выполнить действие. Попробуйте ещё раз.'];
            messages.forEach(function (message) { appendAlert(message, 'error'); });
        }
        function setBusy(on) {
            busy = on;
            if (submit) { submit.disabled = on; submit.textContent = on ? 'Подождите…' : submitLabel; }
        }
        function updateWarning() {
            if (!warning || !select) return;
            warning.textContent = select.value === 'purge'
                ? 'Режим «Удалить с контентом»: темы и сообщения пользователя будут удалены; тела попадут в корзину на 7 дней.'
                : 'Режим «Анонимизировать»: контент останется, имя и личные данные обезличатся, аккаунт будет заблокирован.';
        }
        if (select) select.addEventListener('change', updateWarning);

        function open(actionUrl, username, topics, posts) {
            if (actionUrl) form.action = actionUrl;
            if (context) {
                context.textContent = 'Пользователь: ' + username + ' · тем: ' + topics + ' · сообщений: ' + posts;
                context.hidden = false;
            }
            if (select) select.value = 'anonymize';
            updateWarning();
            clearMessages();
            dialog.showModal();
            if (select) select.focus();
        }

        document.addEventListener('click', function (event) {
            if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
            var trigger = event.target.closest ? event.target.closest('[data-delete-open]') : null;
            if (!trigger) return;
            event.preventDefault();
            open(
                trigger.getAttribute('data-delete-action'),
                trigger.getAttribute('data-delete-user') || '',
                trigger.getAttribute('data-delete-topics') || '0',
                trigger.getAttribute('data-delete-posts') || '0'
            );
        });

        dialog.querySelectorAll('[data-delete-close]').forEach(function (button) {
            button.addEventListener('click', function () { dialog.close(); });
        });
        dialog.addEventListener('click', function (event) {
            if (event.target === dialog) dialog.close();
        });

        form.addEventListener('submit', function (event) {
            event.preventDefault();
            if (busy) return;
            clearMessages();
            setBusy(true);

            fetch(form.action, {
                method: 'POST',
                body: new FormData(form),
                credentials: 'same-origin',
                headers: {'X-Requested-With': 'XMLHttpRequest'}
            }).then(function (response) {
                if (response.status === 419) {
                    return fetch(dialog.getAttribute('data-csrf-url') || '', {
                        credentials: 'same-origin',
                        headers: {'X-Requested-With': 'XMLHttpRequest'}
                    }).then(function (r) { return r.ok ? r.json() : null; }).then(function (t) {
                        if (t && t.token && form.elements['_token']) form.elements['_token'].value = String(t.token);
                        setBusy(false);
                        showErrors(['Сессия формы устарела. Попробуйте ещё раз.']);
                        return null;
                    });
                }
                var type = response.headers.get('Content-Type') || '';
                if (type.indexOf('application/json') === -1) { form.submit(); return null; }
                return response.json();
            }).then(function (data) {
                if (!data) return;
                if (data.redirect) { window.location.assign(String(data.redirect)); return; }
                setBusy(false);
                if (data.message) { appendAlert(data.message, data.ok !== false ? 'success' : 'error'); return; }
                showErrors(data.errors);
            }).catch(function () {
                setBusy(false);
                showErrors(['Ошибка сети. Проверьте соединение и попробуйте ещё раз.']);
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
        initReportModal();
        initRoleModal();
        initDeleteModal();
    });
})();