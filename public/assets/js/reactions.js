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
                const btn = document.createElement('button');
                btn.type = 'submit';
                btn.className = 'reaction-chip' + (item.mine ? ' is-mine' : '');
                btn.setAttribute('aria-pressed', item.mine ? 'true' : 'false');
                btn.title = item.title;
                const img = document.createElement('img');
                img.src = item.url; img.alt = item.title; img.width = 20; img.height = 20; img.loading = 'lazy';
                const count = document.createElement('span');
                count.textContent = String(item.count);
                btn.appendChild(img); btn.appendChild(count);
                form.appendChild(btn); chips.appendChild(form);
            });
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

        // Поля формы-тумблера те же, что в партиале: _token, reaction_id, return_to.
        const payload = (reactionId) => {
            const fd = new FormData();
            fd.append('_token', token);
            fd.append('reaction_id', String(reactionId));
            fd.append('return_to', returnTo);
            return fd;
        };

        // Резервный путь: обычный POST формы (flash + редирект). Форма собирается
        // заново — исходная к этому моменту может быть уже отсоединена render().
        const nativeSubmit = (reactionId) => {
            const f = document.createElement('form');
            f.method = 'post'; f.action = action;
            const add = (name, value) => {
                const i = document.createElement('input');
                i.type = 'hidden'; i.name = name; i.value = value; f.appendChild(i);
            };
            add('_token', token); add('reaction_id', String(reactionId)); add('return_to', returnTo);
            document.body.appendChild(f);
            f.submit();
        };

        const handle = async (reactionId) => {
            const send = () => fetch(action, {method: 'POST', body: payload(reactionId), credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest'}});
            try {
                let response = await send();
                if (response.status === 419 && await refreshToken()) response = await send();
                const data = await response.json().catch(() => null);
                if (data && data.ok && Array.isArray(data.items)) {
                    render(data.items);
                    if (picker) picker.open = false;
                } else if (data && data.ok === false && Array.isArray(data.errors)) {
                    hint(String(data.errors[0] || 'Не удалось выполнить действие.'));
                    if (picker) picker.open = false;
                } else {
                    nativeSubmit(reactionId);
                }
            } catch (e) { nativeSubmit(reactionId); }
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