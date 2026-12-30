// Реакции: перехват submit форм-тумблеров. Без JS формы работают обычным
// POST (flash + редирект). Здесь — fetch + JSON; при 419 обновляем CSRF через
// /auth/csrf и повторяем один раз. Ошибка сервера (например «приватная реакция»)
// показывается подсказкой без перезагрузки; сетевой сбой — отдаём форму браузеру.
// Закрытие пикера по клику вне и по Esc — ui.js (атрибут data-dropdown).
//
// Запросы одного блока строго последовательны (очередь): двойной клик даёт два
// тумблера в порядке кликов, и ответы рисуются в том же порядке. Без очереди
// быстрый клик по двум чипам мог отрисовать состояние, обратное серверному.
// Тело запроса собирается из текущих значений, а не из DOM-формы: после
// перерисовки чипов прежняя форма отсоединена, и повтор после 419 отправил бы
// устаревший токен из её скрытого поля.
document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('[data-reactions]').forEach((box) => {
        const chips    = box.querySelector('[data-reaction-chips]');
        const action   = box.getAttribute('data-action') || '';
        const csrfUrl  = box.getAttribute('data-csrf-url') || '';
        const returnTo = box.getAttribute('data-return') || '';
        const picker   = box.querySelector('details[data-reaction-picker]');
        if (!chips || !action || !window.fetch) return;
        let token = (box.querySelector('input[name="_token"]') || {}).value || '';
        let queue = Promise.resolve();
        let pending = 0;

        // Клик по пункту пикера закрывает его (в т.ч. гостевые ссылки входа).
        if (picker) {
            picker.addEventListener('click', (e) => {
                if (e.target.closest && e.target.closest('.reaction-picker__item')) picker.open = false;
            });
        }

        const hint = (text) => {
            let el = box.querySelector('[data-reaction-hint]');
            if (!el) {
                el = document.createElement('span');
                el.setAttribute('data-reaction-hint', '');
                // Подсказка об отказе должна быть озвучена скринридером.
                el.setAttribute('role', 'status');
                el.setAttribute('aria-live', 'polite');
                el.className = 'reaction-hint';
                box.appendChild(el);
            }
            el.textContent = text;
            el.hidden = false;
            clearTimeout(el._t);
            el._t = setTimeout(() => { el.hidden = true; }, 2600);
        };

        const render = (items) => {
            // Чипы перерисовываются — тултип над старым узлом должен исчезнуть.
            document.dispatchEvent(new Event('reactions:render'));
            chips.innerHTML = '';
            items.forEach((item) => {
                const form = document.createElement('form');
                form.method = 'post'; form.action = action; form.className = 'inline';
                form.setAttribute('data-reaction-form', '');
                const hidden = (name, value) => {
                    const i = document.createElement('input');
                    i.type = 'hidden'; i.name = name; i.value = value; form.appendChild(i);
                };
                hidden('_token', token); hidden('reaction_id', String(item.id)); hidden('return_to', returnTo);
                hidden('desired', item.mine ? 'off' : 'on');
                const btn = document.createElement('button');
                btn.type = 'submit';
                btn.className = 'reaction-chip' + (item.mine ? ' is-mine' : '');
                btn.setAttribute('aria-pressed', item.mine ? 'true' : 'false');
                btn.title = item.title;
                // Данные тултипа — те же, что сервер кладёт в data-reaction-tip
                // при первом рендере (включая первые имена из JSON тумблера).
                btn.setAttribute('data-reaction-tip', JSON.stringify({
                    id: item.id, title: item.title, url: item.url,
                    count: item.count, users: item.users || [],
                }));
                const img = document.createElement('img');
                img.src = item.url; img.alt = item.title; img.width = 20; img.height = 20; img.loading = 'lazy';
                const count = document.createElement('span');
                count.textContent = String(item.count);
                btn.appendChild(img); btn.appendChild(count);
                form.appendChild(btn); chips.appendChild(form);
            });
        };

        // Пикер чистится по свежему списку id: пока страница была открыта,
        // реакцию могли скрыть, удалить или сделать приватной. Разметку пунктов
        // не пересобираем — её уже отрисовал сервер, лишние только убираем.
        const prunePicker = (ids) => {
            if (!picker) return;
            const keep = new Set(ids.map(String));
            let left = 0;
            picker.querySelectorAll('form[data-reaction-form]').forEach((form) => {
                const input = form.querySelector('input[name="reaction_id"]');
                if (input && keep.has(input.value)) { left++; return; }
                form.remove();
            });
            // Пустой пикер прячем — как это делает партиал при первом рендере.
            picker.hidden = left === 0;
        };

        const refreshToken = async () => {
            if (!csrfUrl) return false;
            try {
                const r = await fetch(csrfUrl, {credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest'}});
                if (!r.ok) return false;
                const d = await r.json().catch(() => null);
                if (!d || !d.token) return false;
                token = String(d.token);
                box.querySelectorAll('input[name="_token"]').forEach((i) => { i.value = token; });
                return true;
            } catch (e) { return false; }
        };

        // Желаемое состояние считается в момент ОТПРАВКИ по текущему DOM: после
        // ответа чипы перерисованы, поэтому второй клик по чипу снимает отметку.
        const desiredFor = (reactionId) => {
            const forms = chips.querySelectorAll('form[data-reaction-form]');
            for (let i = 0; i < forms.length; i++) {
                const input = forms[i].querySelector('input[name="reaction_id"]');
                if (input && input.value === String(reactionId)) {
                    const btn = forms[i].querySelector('button[aria-pressed]');
                    return btn && btn.getAttribute('aria-pressed') === 'true' ? 'off' : 'on';
                }
            }
            return 'on';
        };

        // Поля формы-тумблера те же, что в партиале: _token, reaction_id, return_to, desired.
        const payload = (reactionId, desired) => {
            const fd = new FormData();
            fd.append('_token', token);
            fd.append('reaction_id', String(reactionId));
            fd.append('return_to', returnTo);
            fd.append('desired', desired);
            return fd;
        };

        // Резервный путь: обычный POST формы (flash + редирект). Форма собирается
        // заново — исходная к этому моменту может быть уже отсоединена render().
        const nativeSubmit = (reactionId, desired) => {
            const f = document.createElement('form');
            f.method = 'post'; f.action = action;
            const add = (name, value) => {
                const i = document.createElement('input');
                i.type = 'hidden'; i.name = name; i.value = value; f.appendChild(i);
            };
            add('_token', token); add('reaction_id', String(reactionId)); add('return_to', returnTo);
            // desired обязателен: если первый запрос дошёл до сервера, а ответ
            // потерялся, повтор с тем же desired не инвертирует результат.
            add('desired', desired);
            document.body.appendChild(f);
            f.submit();
        };

        const handle = async (reactionId) => {
            const desired = desiredFor(reactionId);
            const send = () => fetch(action, {method: 'POST', body: payload(reactionId, desired), credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest'}});
            try {
                let response = await send();
                if (response.status === 419 && await refreshToken()) response = await send();
                const data = await response.json().catch(() => null);
                if (data && data.ok && Array.isArray(data.items)) {
                    render(data.items);
                    if (Array.isArray(data.picker_ids)) prunePicker(data.picker_ids);
                    if (picker) picker.open = false;
                } else if (data && data.ok === false && Array.isArray(data.errors)) {
                    hint(String(data.errors[0] || 'Не удалось выполнить действие.'));
                    if (picker) picker.open = false;
                } else if (data && data.redirect) {
                    // Гейт смены пароля и подобные ответы: ведём пользователя
                    // туда, куда сказал сервер, а не повторяем POST вслепую.
                    window.location.href = String(data.redirect);
                } else if (data && data.error) {
                    hint(String(data.error));
                } else {
                    // Ответ не разобран (страница ошибки, прокси): повторный POST
                    // ничего не выяснит, а тумблер мог уже примениться.
                    hint('Не удалось выполнить действие. Обновите страницу и попробуйте снова.');
                }
            } catch (e) { nativeSubmit(reactionId, desired); }
        };

        box.addEventListener('submit', (event) => {
            const form = event.target.closest('form[data-reaction-form]');
            if (!form) return;
            event.preventDefault();
            const input = form.querySelector('input[name="reaction_id"]');
            const reactionId = input ? input.value : '0';
            pending++;
            chips.setAttribute('aria-busy', 'true');
            // .catch не даёт очереди встать, если обработчик всё же бросит.
            queue = queue.then(() => handle(reactionId)).catch(() => {}).then(() => {
                pending--;
                if (pending === 0) chips.removeAttribute('aria-busy');
            });
        });
    });
});

// Тултип чипа реакции и модалка состава отметок.
//
// Тултип: слева увеличенная иконка, справа «имя-1, имя-2, имя-3 добавили
// реакцию название»; при отметках больше трёх — ссылка «и ещё N человек
// добавили реакцию название» открывает модалку. Данные — data-reaction-tip
// чипа и data-details-url блока (серверный рендер + JSON тумблера).
//
// Один общий плавающий элемент на body с position: fixed: карточки ленты
// overflow-hidden, абсолютный тултип внутри чипа обрезался бы. Показ по
// наведению и по фокусу (клавиатура), скрытие — уход курсора/фокуса, Esc,
// скролл, перерисовка чипов (событие reactions:render). Небольшая задержка
// скрытия даёт дотянуться курсором до ссылки.
//
// Модалка — готовый каркас проекта (<dialog> как partials/report/modal.php):
// одно общее окно, ✕, клик по фону, Esc нативно. Слева реакции сообщения,
// справа пользователи выбранной реакции; данные — GET details-адреса,
// переключение слева без повторных запросов.
document.addEventListener('DOMContentLoaded', () => {
    if (!document.querySelector('[data-reactions]')) return;

    // ---------- Тултип ----------

    const tip = document.createElement('div');
    tip.className = 'reaction-tooltip';
    tip.id = 'reaction-tooltip';
    tip.setAttribute('role', 'tooltip');
    tip.hidden = true;
    document.body.appendChild(tip);

    let anchor = null;
    let showTimer = 0;
    let hideTimer = 0;

    const hideTip = () => {
        clearTimeout(showTimer);
        clearTimeout(hideTimer);
        if (anchor) anchor.removeAttribute('aria-describedby');
        anchor = null;
        tip.hidden = true;
    };

    const buildTip = (chip) => {
        let data = null;
        try { data = JSON.parse(chip.getAttribute('data-reaction-tip') || 'null'); } catch (e) { data = null; }
        if (!data) return false;
        const box = chip.closest('[data-reactions]');
        tip.innerHTML = '';
        const img = document.createElement('img');
        img.src = String(data.url || ''); img.alt = String(data.title || '');
        img.width = 40; img.height = 40;
        tip.appendChild(img);
        const text = document.createElement('span');
        const names = (data.users || []).join(', ');
        const verb = data.count === 1 ? 'добавил' : 'добавили';
        const tail = verb + ' реакцию ' + String(data.title || '');
        const rest = Number(data.count) - (data.users || []).length;
        const detailsUrl = box ? (box.getAttribute('data-details-url') || '') : '';
        if (rest > 0 && detailsUrl) {
            text.appendChild(document.createTextNode(names + ' '));
            const a = document.createElement('a');
            a.href = detailsUrl;
            a.setAttribute('data-reactions-open', String(data.id));
            a.textContent = 'и ещё ' + rest + ' человек ' + tail;
            text.appendChild(a);
        } else {
            text.textContent = names + ' ' + tail;
        }
        tip.appendChild(text);
        return true;
    };

    const placeTip = (chip) => {
        tip.hidden = false;
        tip.classList.remove('is-below');
        const r = chip.getBoundingClientRect();
        const w = tip.offsetWidth;
        const h = tip.offsetHeight;
        const vw = document.documentElement.clientWidth;
        let left = Math.round(r.left + r.width / 2 - w / 2);
        left = Math.max(8, Math.min(left, vw - w - 8));
        let top = Math.round(r.top - h - 10);
        if (top < 8) {
            top = Math.round(r.bottom + 10);
            tip.classList.add('is-below');
        }
        tip.style.left = left + 'px';
        tip.style.top = top + 'px';
        // Стрелка смотрит на центр чипа даже после прижатия к краю экрана.
        tip.style.setProperty('--tip-arrow-x', Math.round(r.left + r.width / 2 - left) + 'px');
    };

    const scheduleShow = (chip) => {
        clearTimeout(hideTimer);
        if (anchor === chip && !tip.hidden) return;
        clearTimeout(showTimer);
        showTimer = setTimeout(() => {
            if (!chip.isConnected) return;
            if (buildTip(chip)) {
                anchor = chip;
                chip.setAttribute('aria-describedby', tip.id);
                placeTip(chip);
            }
        }, 100);
    };

    const scheduleHide = () => {
        clearTimeout(showTimer);
        clearTimeout(hideTimer);
        hideTimer = setTimeout(hideTip, 150);
    };

    const chipOf = (node) => (node && node.closest) ? node.closest('[data-reaction-tip]') : null;
    const inTip = (node) => (node && node.closest) ? node.closest('.reaction-tooltip') : null;

    document.addEventListener('mouseover', (e) => {
        const chip = chipOf(e.target);
        if (chip) { scheduleShow(chip); return; }
        if (inTip(e.target)) { clearTimeout(hideTimer); return; }
        if (anchor && !chipOf(e.relatedTarget) && !inTip(e.relatedTarget)) scheduleHide();
    });
    document.addEventListener('mouseout', (e) => {
        if (!anchor) return;
        if (!chipOf(e.target) && !inTip(e.target)) return;
        if (chipOf(e.relatedTarget) || inTip(e.relatedTarget)) return;
        scheduleHide();
    });
    document.addEventListener('focusin', (e) => {
        const chip = chipOf(e.target);
        if (chip) scheduleShow(chip);
    });
    document.addEventListener('focusout', () => {
        if (anchor) scheduleHide();
    });
    tip.addEventListener('click', (e) => {
        if (e.target.closest && e.target.closest('a')) hideTip();
    });
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') hideTip();
    });
    window.addEventListener('scroll', hideTip, {capture: true, passive: true});
    window.addEventListener('resize', hideTip);
    document.addEventListener('reactions:render', hideTip);

    // ---------- Модалка состава («Реакции») ----------

    const dialog = document.querySelector('[data-reactions-modal]');
    if (!dialog || !window.fetch) return;

    const listBox = dialog.querySelector('[data-reactions-list]');
    const usersBox = dialog.querySelector('[data-reactions-users]');
    const statusBox = dialog.querySelector('[data-reactions-status]');
    const userUrl = dialog.getAttribute('data-user-url') || '/user/';
    let items = [];
    let selectedId = 0;
    let seq = 0;

    const setStatus = (text) => {
        statusBox.textContent = text;
        statusBox.hidden = text === '';
    };

    const renderUsers = () => {
        usersBox.innerHTML = '';
        const item = items.find((i) => i.id === selectedId);
        ((item && item.users) || []).forEach((u) => {
            const row = document.createElement('div');
            row.className = 'reaction-user';
            const avatar = document.createElement('span');
            avatar.className = 'reaction-user__avatar';
            // Стиль — серверный avatar_style() (crc32 от имени), не ввод клиента.
            avatar.style.cssText = String(u.avatar || '');
            avatar.textContent = (Array.from(String(u.username || ''))[0] || '—').toUpperCase();
            const meta = document.createElement('div');
            meta.className = 'reaction-user__meta';
            const link = document.createElement('a');
            link.className = 'reaction-user__name';
            link.href = userUrl + encodeURIComponent(String(u.id));
            link.textContent = String(u.username || '—');
            const role = document.createElement('span');
            role.className = 'reaction-user__role';
            role.textContent = String(u.role_label || u.role || '');
            meta.appendChild(link);
            meta.appendChild(role);
            row.appendChild(avatar);
            row.appendChild(meta);
            usersBox.appendChild(row);
        });
    };

    const renderList = () => {
        listBox.innerHTML = '';
        items.forEach((item) => {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'reaction-details__item' + (item.id === selectedId ? ' is-active' : '');
            btn.setAttribute('aria-pressed', item.id === selectedId ? 'true' : 'false');
            btn.title = item.title;
            const img = document.createElement('img');
            img.src = item.url; img.alt = item.title; img.width = 24; img.height = 24;
            const count = document.createElement('span');
            count.textContent = String(item.count);
            btn.appendChild(img);
            btn.appendChild(count);
            btn.addEventListener('click', () => {
                selectedId = item.id;
                renderList();
                renderUsers();
            });
            listBox.appendChild(btn);
        });
    };

    const open = (url, reactionId) => {
        const request = ++seq;
        items = [];
        selectedId = 0;
        listBox.innerHTML = '';
        usersBox.innerHTML = '';
        setStatus('Загрузка…');
        if (!dialog.open) dialog.showModal();
        fetch(url, {credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest'}})
            .then((r) => (r.ok ? r.json() : Promise.reject(new Error('http ' + r.status))))
            .then((data) => {
                // Ответ устаревшего открытия не рисуем: окно могли закрыть
                // и открыть заново для другого сообщения.
                if (request !== seq || !dialog.open) return;
                if (!data || !data.ok || !Array.isArray(data.items) || data.items.length === 0) {
                    setStatus('У сообщения больше нет реакций.');
                    return;
                }
                items = data.items;
                const wanted = Number(reactionId);
                selectedId = items.some((i) => i.id === wanted) ? wanted : items[0].id;
                setStatus('');
                renderList();
                renderUsers();
            })
            .catch(() => {
                if (request !== seq || !dialog.open) return;
                setStatus('Не удалось загрузить реакции. Обновите страницу и попробуйте снова.');
            });
    };

    // Делегирование: ссылка «и ещё N человек…» из тултипа (и любые будущие
    // триггеры data-reactions-open). Модификаторы — пусть ссылка откроется
    // в новой вкладке, как у окна жалобы в ui.js.
    document.addEventListener('click', (e) => {
        if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
        const trigger = e.target.closest ? e.target.closest('[data-reactions-open]') : null;
        if (!trigger) return;
        e.preventDefault();
        hideTip();
        open(trigger.getAttribute('data-reactions-url') || trigger.href, trigger.getAttribute('data-reactions-open'));
    });

    dialog.querySelectorAll('[data-reactions-close]').forEach((button) => {
        button.addEventListener('click', () => { dialog.close(); });
    });
    // Клик по затемнённому фону закрывает окно (Esc — нативно в <dialog>).
    dialog.addEventListener('click', (e) => {
        if (e.target === dialog) dialog.close();
    });
});