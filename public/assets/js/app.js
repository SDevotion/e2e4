document.addEventListener('DOMContentLoaded', () => {
    const editors = new Map();

    // Если easymde.min.js не установлен — остаётся обычная textarea (форма работает)
    if (typeof EasyMDE !== 'undefined') {
        document.querySelectorAll('textarea[data-easymde]').forEach((el) => {
            const mde = new EasyMDE({
                element: el,
                autoDownloadFontAwesome: false, // FontAwesome подключён локально (bin/fetch-assets.php)
                spellChecker: false,
                status: false,
                minHeight: '220px',
                placeholder: el.getAttribute('placeholder') || 'Текст в Markdown…',
                renderingConfig: { singleLineBreaks: true }, // совпадает с серверным рендером
                toolbar: [
                    { name: 'bold',          action: EasyMDE.toggleBold,            className: 'fa-solid fa-bold',          title: 'Жирный' },
                    { name: 'italic',        action: EasyMDE.toggleItalic,          className: 'fa-solid fa-italic',        title: 'Курсив' },
                    { name: 'strikethrough', action: EasyMDE.toggleStrikethrough,   className: 'fa-solid fa-strikethrough', title: 'Зачёркнутый' },
                    '|',
                    { name: 'heading',       action: EasyMDE.toggleHeadingSmaller,  className: 'fa-solid fa-heading',       title: 'Заголовок' },
                    { name: 'quote',         action: EasyMDE.toggleBlockquote,      className: 'fa-solid fa-quote-left',    title: 'Цитата' },
                    { name: 'code',          action: EasyMDE.toggleCodeBlock,       className: 'fa-solid fa-code',          title: 'Блок кода' },
                    '|',
                    { name: 'ul',            action: EasyMDE.toggleUnorderedList,    className: 'fa-solid fa-list-ul',       title: 'Список' },
                    { name: 'ol',            action: EasyMDE.toggleOrderedList,      className: 'fa-solid fa-list-ol',       title: 'Нумерованный список' },
                    { name: 'link',         action: EasyMDE.drawLink,               className: 'fa-solid fa-link',          title: 'Ссылка' },
                    { name: 'image',         action: EasyMDE.drawImage,              className: 'fa-solid fa-image',         title: 'Картинка' },
                    '|',
                    { name: 'preview',       action: EasyMDE.togglePreview,          className: 'fa-solid fa-eye no-disable', title: 'Предпросмотр' },
                    { name: 'side-by-side',  action: EasyMDE.toggleSideBySide,       className: 'fa-solid fa-table-columns no-disable no-mobile', title: 'Режим «рядом»' },
                ],
            });
            editors.set(el, mde);
        });
    }

    // Быстрая публикация: строка «Что нового?» — поле заголовка. Фокус/клик по нему
    // раскрывает остальные поля; отправка свёрнутой формы (клик по «Опубликовать»,
    // Enter, Ctrl+Enter) тоже раскрывает её и ведёт к тексту сообщения.
    // Сворачивание — клик вне формы или Esc (как у формы ответа), текст сохраняется.
    // Форма отдаётся свёрнутой (JS обязателен), раскрытием управляет этот код.
    document.querySelectorAll('[data-composer]').forEach((box) => {
        const fields = box.querySelector('[data-composer-fields]');
        const title  = box.querySelector('[data-composer-title]');
        const select = box.querySelector('select[name="section_id"]');

        const setOpen = (open) => {
            box.classList.toggle('is-open', open);
            fields.hidden = !open;
            // Свёрнутый селект не должен блокировать валидацию невидимым required
            if (select) select.disabled = !open;
            if (open) {
                // CodeMirror не рисуется в display:none — перерисовываем при раскрытии
                box.querySelectorAll('textarea[data-easymde]').forEach((el) => {
                    const mde = editors.get(el);
                    if (mde) mde.codemirror.refresh();
                });
            }
        };

        // Сервер оставляет блок раскрытым после ошибки валидации (is-open)
        setOpen(box.classList.contains('is-open'));

        title.addEventListener('focus', () => setOpen(true));

        // Клик вне формы — свернуть (содержимое сохраняется)
        document.addEventListener('click', (event) => {
            if (box.classList.contains('is-open') && !box.contains(event.target)) setOpen(false);
        });

        // Esc — тоже сворачиваем
        box.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && box.classList.contains('is-open')) setOpen(false);
        });

        // Перехватываем на фазе capture — раньше обработчиков самой формы
        box.addEventListener('submit', (event) => {
            if (box.classList.contains('is-open')) return;
            event.preventDefault();
            event.stopPropagation();
            setOpen(true);
            const ta = box.querySelector('textarea[data-easymde]');
            const mde = ta ? editors.get(ta) : null;
            if (mde) mde.codemirror.focus(); else if (ta) ta.focus();
        }, true);
    });

    // Липкая форма ответа: свёрнута в строку «Ответ...», клик раскрывает редактор.
    // Клик вне формы сворачивает её, НЕ удаляя набранный текст.
    // Форма отдаётся свёрнутой (JS обязателен), раскрытием управляет этот код.
    document.querySelectorAll('[data-reply]').forEach((box) => {
        const trigger = box.querySelector('[data-reply-trigger]');
        const body    = box.querySelector('[data-reply-body]');
        const ta      = box.querySelector('textarea[data-easymde]');

        const setOpen = (open) => {
            box.classList.toggle('is-open', open);
            body.hidden = !open;
            trigger.hidden = open;
            if (open) {
                // CodeMirror не рисуется в display:none — перерисовываем при раскрытии
                const mde = ta ? editors.get(ta) : null;
                if (mde) { mde.codemirror.refresh(); mde.codemirror.focus(); }
                else if (ta) ta.focus();
            }
        };

        // Сервер оставляет форму раскрытой после ошибки валидации (is-open)
        setOpen(box.classList.contains('is-open'));

        trigger.addEventListener('click', () => setOpen(true));

        // Клик вне формы — свернуть (набранный текст сохраняется)
        document.addEventListener('click', (event) => {
            if (box.classList.contains('is-open') && !box.contains(event.target)) setOpen(false);
        });

        // Esc — тоже сворачиваем
        box.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && box.classList.contains('is-open')) setOpen(false);
        });
    });

    document.querySelectorAll('form[data-editor-form]').forEach((form) => {
        // Проверка пустого сообщения (textarea скрыта редактором — required не работает)
        form.addEventListener('submit', (event) => {
            const ta = form.querySelector('textarea[data-easymde]');
            const mde = ta ? editors.get(ta) : null;
            const value = mde ? mde.value() : (ta ? ta.value : '');
            if (!value.trim()) {
                event.preventDefault();
                alert('Напишите текст сообщения.');
                if (mde) mde.codemirror.focus();
            }
        });

        // Ctrl+Enter — отправка (не из открытого модального окна опроса/планировщика/вложений)
        form.addEventListener('keydown', (event) => {
            if (form.querySelector('dialog[open]')) return;
            if ((event.ctrlKey || event.metaKey) && event.key === 'Enter') {
                event.preventDefault();
                form.requestSubmit();
            }
        });
    });

    // ---- Опросы ----
    // Варианты ответа: «Добавить вариант» показывает следующую строку,
    // крестик убирает её и сдвигает значения вверх (пустые сервер отбросит).
    // Список «сколько вариантов можно выбрать» всегда равен числу заполненных
    // вариантов: 4 варианта → выбор от 1 до 4.
    document.querySelectorAll('[data-poll-options]').forEach((list) => {
        const rows   = Array.from(list.querySelectorAll('[data-poll-option]'));
        const add    = list.parentElement.querySelector('[data-poll-option-add]');
        const scope  = list.closest('form') || document;
        const select = scope.querySelector('[data-poll-max-select]');
        const input  = (row) => row.querySelector('input');
        const shown  = () => rows.filter((row) => !row.hidden);
        const filled = () => shown().map((row) => input(row).value.trim()).filter((value) => value !== '');

        const syncMax = () => {
            if (!select) return;
            const count   = Math.max(1, filled().length);
            const current = parseInt(select.value, 10) || 1;
            select.innerHTML = '';
            for (let n = 1; n <= count; n++) {
                const option = document.createElement('option');
                option.value = String(n);
                option.textContent = String(n);
                select.appendChild(option);
            }
            select.value = String(Math.min(current, count));
        };

        const sync = () => {
            if (add) add.hidden = shown().length >= rows.length;
            syncMax();
        };

        if (add) {
            add.addEventListener('click', () => {
                const next = rows.find((row) => row.hidden);
                if (!next) return;
                next.hidden = false;
                input(next).focus();
                sync();
            });
        }

        rows.forEach((row) => {
            input(row).addEventListener('input', syncMax);

            const remove = row.querySelector('[data-poll-option-remove]');
            if (!remove) return;
            remove.addEventListener('click', () => {
                const values = shown().filter((other) => other !== row).map((other) => input(other).value);
                rows.forEach((other, index) => {
                    if (index < values.length) { input(other).value = values[index]; other.hidden = false; }
                    else { input(other).value = ''; other.hidden = true; }
                });
                sync();
            });
        });

        sync();
    });

    // Лимит выбора нужен только для опроса с несколькими вариантами.
    document.querySelectorAll('[data-poll-max]').forEach((box) => {
        const scope  = box.closest('form') || document;
        const radios = Array.from(scope.querySelectorAll('[data-poll-type]'));
        const sync   = () => { box.hidden = !radios.some((radio) => radio.checked && radio.value === 'multiple'); };
        radios.forEach((radio) => radio.addEventListener('change', sync));
        sync();
    });

    // Модальное окно опроса внутри формы создания темы. <dialog> — потомок
    // формы, поэтому поля уходят вместе с темой; прикрепляет их кнопка «Готово»
    // (скрытый poll_enabled + <fieldset disabled> до этого момента).
    document.querySelectorAll('[data-poll-modal]').forEach((modal) => {
        const form     = modal.closest('form');
        const open     = form ? form.querySelector('[data-poll-open]') : null;
        const fields   = modal.querySelector('[data-poll-fields]');
        const enabled  = form ? form.querySelector('[data-poll-enabled]') : null;
        const label    = form ? form.querySelector('[data-poll-label]') : null;
        const error    = modal.querySelector('[data-poll-error]');
        const save     = modal.querySelector('[data-poll-save]');
        const remove   = modal.querySelector('[data-poll-remove]');
        const question = modal.querySelector('[data-poll-question]');
        if (!open || !fields || !enabled || !save || !question) return;

        let saved = false;

        const optionValues = () => Array.from(modal.querySelectorAll('[data-poll-option]'))
            .filter((row) => !row.hidden)
            .map((row) => row.querySelector('input').value.trim())
            .filter((value) => value !== '');

        const setEnabled = (on) => {
            enabled.value = on ? '1' : '0';
            fields.disabled = !on;
            if (label) label.textContent = on ? 'Изменить опрос' : 'Опрос';
        };

        const validate = () => {
            if (question.value.trim().length < 3) return 'Напишите вопрос: от 3 символов.';
            const values = optionValues();
            if (values.length < 2) return 'Нужно минимум два варианта ответа.';
            if (new Set(values).size !== values.length) return 'Варианты ответа не должны повторяться.';
            const max = modal.querySelector('[data-poll-max-select]');
            const box = modal.querySelector('[data-poll-max]');
            if (box && !box.hidden && max && parseInt(max.value, 10) > values.length) {
                return 'Выбирать можно не больше вариантов, чем их в опросе.';
            }
            return '';
        };

        open.addEventListener('click', () => {
            fields.disabled = false;
            if (error) error.hidden = true;
            saved = false;
            modal.showModal();
            question.focus();
        });

        save.addEventListener('click', () => {
            const message = validate();
            if (message) {
                if (error) { error.textContent = message; error.hidden = false; }
                return;
            }
            saved = true;
            setEnabled(true);
            modal.close();
        });

        modal.querySelectorAll('[data-poll-close]').forEach((button) => {
            button.addEventListener('click', () => modal.close());
        });

        if (remove) {
            remove.addEventListener('click', () => {
                question.value = '';
                modal.querySelectorAll('[data-poll-option] input').forEach((input) => { input.value = ''; });
                setEnabled(false);
                modal.close();
            });
        }

        // Клик по затемнённому фону закрывает окно
        modal.addEventListener('click', (event) => { if (event.target === modal) modal.close(); });

        // Закрытие без «Готово» (Отмена, Esc, фон) — опрос не прикрепляем,
        // черновик остаётся в полях до следующего открытия.
        modal.addEventListener('close', () => {
            if (!saved) setEnabled(false);
            saved = false;
        });

        setEnabled(enabled.value === '1');
    });

    // ---- Отложенная публикация ----
    // Модальное окно выбора даты/времени внутри формы создания темы и формы
    // правки отложенной публикации (data-schedule-required: время обязательно,
    // расписание нельзя снять, «Отмена» возвращает прежнее время).
    // <dialog> — потомок формы: publish_at уезжает на сервер вместе с темой;
    // прикрепляет расписание «Готово» (скрытый schedule_enabled +
    // <fieldset disabled> до этого момента).
    // Время — в часовом поясе форума: min задаёт сервер (data-min-base),
    // здесь он сдвигается на время, прошедшее с загрузки страницы.
    // Строки datetime-local сравниваются лексикографически, поэтому
    // часовой пояс браузера на проверку не влияет.
    document.querySelectorAll('[data-schedule-modal]').forEach((modal) => {
        const form    = modal.closest('form');
        const open    = form ? form.querySelector('[data-schedule-open]') : null;
        const fields  = modal.querySelector('[data-schedule-fields]');
        const enabled = form ? form.querySelector('[data-schedule-enabled]') : null;
        const label   = form ? form.querySelector('[data-schedule-label]') : null;
        const input   = modal.querySelector('[data-schedule-input]');
        const error   = modal.querySelector('[data-schedule-error]');
        const save    = modal.querySelector('[data-schedule-save]');
        const remove  = modal.querySelector('[data-schedule-remove]');
        if (!open || !fields || !enabled || !input || !save) return;

        const loadedAt = Date.now();
        const minBase  = modal.getAttribute('data-min-base') || '';
        const maxBase  = modal.getAttribute('data-max-base') || '';
        const required = modal.hasAttribute('data-schedule-required'); // правка: время обязательно
        let saved = false;
        let confirmed = input.value; // последнее подтверждённое время (режим правки)

        const pad = (n) => String(n).padStart(2, '0');
        const fmt = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
        const fmtRu = (value) => {
            const m = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})/.exec(value || '');
            return m ? `${m[3]}.${m[2]}.${m[1]} ${m[4]}:${m[5]}` : (value || '');
        };
        const refreshMin = () => {
            const base = new Date(minBase);
            if (!minBase || isNaN(base.getTime())) return;
            // «сейчас + минута» на момент открытия, а не на момент загрузки
            input.min = fmt(new Date(base.getTime() + (Date.now() - loadedAt)));
        };

        const setEnabled = (on) => {
            on = on || required; // правка отложенной публикации: расписание снято быть не может
            enabled.value = on ? '1' : '0';
            fields.disabled = !on;
            if (label) label.textContent = on ? 'Публикация: ' + fmtRu(input.value) : 'Отложенная публикация';
        };

        open.addEventListener('click', () => {
            refreshMin();
            if (maxBase) input.max = maxBase;
            fields.disabled = false;
            if (error) error.hidden = true;
            saved = false;
            modal.showModal();
            input.focus();
        });

        save.addEventListener('click', () => {
            const value = input.value;
            let message = '';
            if (!value) message = 'Выберите дату и время публикации.';
            else if (value < input.min) message = 'Время публикации должно быть в будущем — минимум через минуту.';
            else if (input.max && value > input.max) message = 'Планировать публикацию можно не дальше чем на год вперёд.';
            if (message) {
                if (error) { error.textContent = message; error.hidden = false; }
                return;
            }
            saved = true;
            confirmed = input.value;
            setEnabled(true);
            modal.close();
        });

        modal.querySelectorAll('[data-schedule-close]').forEach((button) => {
            button.addEventListener('click', () => modal.close());
        });

        if (remove) {
            remove.addEventListener('click', () => {
                setEnabled(false);
                modal.close();
            });
        }

        // Клик по затемнённому фону закрывает окно
        modal.addEventListener('click', (event) => { if (event.target === modal) modal.close(); });

        // Закрытие без «Готово» (Отмена, Esc, фон) — расписание не прикрепляем,
        // выбранное время остаётся в поле до следующего открытия.
        // В режиме правки расписание остаётся прикреплённым, а поле
        // возвращается к последнему подтверждённому времени.
        modal.addEventListener('close', () => {
            if (!saved) {
                if (required) input.value = confirmed;
                setEnabled(false);
            }
            if (required) {
                // Границы живут только в открытой модалке: закрытое поле
                // с просроченным временем не должно молча блокировать отправку
                // формы нативной проверкой min/max — время проверит сервер.
                input.removeAttribute('min');
                input.removeAttribute('max');
            }
            saved = false;
        });

        setEnabled(enabled.value === '1');
    });

    // ---- Вложения ----
    // Модалка внутри формы (composer/ответ): файлы загружаются сразу
    // (fetch /attachment/upload), их id живут скрытыми attachment_ids[]
    // и уезжают на сервер вместе с сообщением. Крестик удаляет черновик сразу,
    // а привязанный к сообщению файл лишь помечает на удаление (применится при
    // сохранении формы). «Вставить» добавляет markdown картинки в редактор.
    //
    // Preflight: перед отправкой байтов считаем SHA-256 файла (AttachmentDedup)
    // и спрашиваем тот же /attachment/upload полем sha256. Сервер ответил
    // «есть» — вложение готово, файл по сети не уходит; промах/сбой/нет HTTPS —
    // грузим обычным способом. Запрос идёт через postJson: единый CSRF-токен
    // и повтор при 419, как у остальных действий модалки.
    document.querySelectorAll('[data-attachment-modal]').forEach((modal) => {
        const form = modal.closest('form');
        if (!form) return;
        const open      = form.querySelector('[data-attachment-open]');
        const label     = form.querySelector('[data-attachment-label]');
        const inputs    = form.querySelector('[data-attachment-inputs]');
        const list      = modal.querySelector('[data-attachment-list]');
        const drop      = modal.querySelector('[data-attachment-drop]');
        const fileInput = modal.querySelector('[data-attachment-file]');
        const errorBox  = modal.querySelector('[data-attachment-error]');
        const emptyNote = modal.querySelector('[data-attachment-empty]');
        const note      = modal.querySelector('[data-attachment-note]');
        const removeInputs = form.querySelector('[data-attachment-remove-inputs]');
        if (!open || !inputs || !list || !drop || !fileInput) return;

        let limits = {};
        let items = [];
        try { limits = JSON.parse(modal.getAttribute('data-limits') || '{}'); } catch (e) { limits = {}; }
        try { items = JSON.parse(modal.getAttribute('data-initial') || '[]'); } catch (e) { items = []; }
        const uploadUrl  = modal.getAttribute('data-upload-url') || '';
        const deleteBase = modal.getAttribute('data-delete-url') || '';
        let busy = false;
        // Отложенное удаление привязанных файлов (форма правки): id копятся здесь
        // и уезжают скрытыми attachment_remove_ids[] — сервер удалит их при сохранении.
        let removeIds = [];

        const token = () => {
            const input = form.querySelector('input[name="_token"]');
            return input ? input.value : '';
        };
        const fmtSize = (bytes) => {
            if (bytes >= 1048576) {
                // Единый формат с PHP Attachment::formatSize: запятая, без «,0».
                const mb = (bytes / 1048576).toFixed(1).replace('.', ',').replace(/0+$/, '').replace(/,$/, '');
                return mb + ' МБ';
            }
            return Math.max(1, Math.round(bytes / 1024)) + ' КБ';
        };
        const showError = (message) => {
            if (!errorBox) return;
            errorBox.textContent = message;
            errorBox.hidden = false;
        };
        const clearError = () => { if (errorBox) errorBox.hidden = true; };
        const totalSize = () => items.reduce((sum, item) => sum + item.size, 0);

        // Общий POST-хелпер (как ensureToken/419-refresh в ui.js): шлёт FormData
        // с текущим токеном; при 419 обновляет токен (GET /auth/csrf) и повторяет
        // запрос один раз. makeBody строит тело заново — повтор берёт свежий токен.
        const csrfUrl = modal.getAttribute('data-csrf-url') || '';
        const refreshToken = async () => {
            if (!csrfUrl) return false;
            try {
                const r = await fetch(csrfUrl, {credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest'}});
                if (!r.ok) return false;
                const d = await r.json().catch(() => null);
                if (!d || !d.token) return false;
                const input = form.querySelector('input[name="_token"]');
                if (input) input.value = String(d.token);
                return true;
            } catch (e) { return false; }
        };
        const postJson = async (url, makeBody) => {
            const send = () => fetch(url, {method: 'POST', body: makeBody(), credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest'}});
            let response = await send();
            if (response.status === 419 && await refreshToken()) response = await send();
            const data = await response.json().catch(() => null);
            return {status: response.status, data};
        };

        const syncInputs = () => {
            inputs.innerHTML = '';
            items.forEach((item) => {
                const hidden = document.createElement('input');
                hidden.type = 'hidden';
                hidden.name = 'attachment_ids[]';
                hidden.value = String(item.id);
                inputs.appendChild(hidden);
            });
            if (removeInputs) {
                removeInputs.innerHTML = '';
                removeIds.forEach((id) => {
                    const hidden = document.createElement('input');
                    hidden.type = 'hidden';
                    hidden.name = 'attachment_remove_ids[]';
                    hidden.value = String(id);
                    removeInputs.appendChild(hidden);
                });
            }
            if (label) label.textContent = items.length ? 'Вложения (' + items.length + ')' : 'Вложения';
            if (emptyNote) emptyNote.hidden = items.length > 0;
        };

        const insertMarkdown = (item) => {
            const md = item.thumb_url && item.thumb_url !== item.url
                ? '[![' + item.name + '](' + item.thumb_url + ')](' + item.url + ')'
                : '![' + item.name + '](' + item.url + ')';
            const ta = form.querySelector('textarea[data-easymde]');
            const mde = ta ? editors.get(ta) : null;
            if (mde) {
                mde.codemirror.replaceSelection(md);
                mde.codemirror.focus();
            } else if (ta) {
                const pos = ta.selectionStart || ta.value.length;
                ta.value = ta.value.slice(0, pos) + md + ta.value.slice(pos);
                ta.focus();
            }
        };

        const removeItem = (item) => {
            // Привязанный к сообщению файл не удаляем сразу: помечаем на удаление,
            // которое применится только при сохранении формы (отмена — без потерь).
            if (item.bound) {
                if (removeIds.indexOf(item.id) === -1) removeIds.push(item.id);
                items = items.filter((other) => other.id !== item.id);
                if (note) note.hidden = false;
                render();
                return;
            }
            postJson(deleteBase + '/' + item.id + '/delete', () => {
                const body = new FormData();
                body.append('_token', token());
                return body;
            }).then(({data}) => {
                if (!data || data.ok === false) {
                    showError(data && data.errors ? data.errors.join(' ') : 'Не удалось удалить файл.');
                    return;
                }
                items = items.filter((other) => other.id !== item.id);
                render();
            }).catch(() => showError('Ошибка сети. Попробуйте ещё раз.'));
        };

        const render = () => {
            list.innerHTML = '';
            items.forEach((item) => {
                const row = document.createElement('div');
                row.className = 'flex items-center gap-2 px-4 py-2 border-t border-zinc-200 text-xs/5 text-black/75';

                const icon = document.createElement('i');
                icon.className = item.is_image ? 'fa-solid fa-image text-black/50' : 'fa-solid fa-file text-black/50';
                icon.setAttribute('aria-hidden', 'true');
                row.appendChild(icon);

                const name = document.createElement('span');
                name.className = 'truncate';
                name.textContent = item.name;
                row.appendChild(name);

                const size = document.createElement('span');
                size.className = 'text-black/50 whitespace-nowrap';
                size.textContent = fmtSize(item.size);
                row.appendChild(size);

                if (item.is_image) {
                    const insert = document.createElement('button');
                    insert.type = 'button';
                    insert.className = 'rounded-full border border-zinc-200 text-xs/5 px-3 py-1 text-black/75 cursor-pointer hover:border-yellow-500 whitespace-nowrap ml-auto';
                    insert.textContent = 'Вставить';
                    insert.addEventListener('click', () => insertMarkdown(item));
                    row.appendChild(insert);
                }

                if (item.can_delete !== false) {
                    const remove = document.createElement('button');
                    remove.type = 'button';
                    remove.className = 'rounded-full border border-zinc-200 cursor-pointer text-xs/5 text-black/75 min-h-7 min-w-7 hover:border-yellow-500' + (item.is_image ? '' : ' ml-auto');
                    remove.setAttribute('aria-label', 'Удалить');
                    remove.textContent = '✕';
                    remove.addEventListener('click', () => removeItem(item));
                    row.appendChild(remove);
                }

                list.appendChild(row);
            });
            syncInputs();
        };

        const validate = (file) => {
            const maxFiles = limits.max_files || 5;
            if (items.length >= maxFiles) return 'Достигнут лимит: не больше ' + maxFiles + ' файлов.';
            if (limits.max_file_bytes && file.size > limits.max_file_bytes) {
                return 'Файл «' + file.name + '» больше допустимого размера (' + fmtSize(limits.max_file_bytes) + ').';
            }
            if (limits.max_total_bytes && totalSize() + file.size > limits.max_total_bytes) {
                return 'Превышен суммарный размер вложений (' + fmtSize(limits.max_total_bytes) + ').';
            }
            const ext = (file.name.split('.').pop() || '').toLowerCase();
            if ((limits.extensions || []).indexOf(ext) === -1) {
                return 'Формат «' + ext + '» не разрешён. Доступны: ' + (limits.extensions || []).join(', ') + '.';
            }
            return '';
        };

        // Пробник по хэшу: готовое вложение (байты не отправлялись), null —
        // промах/недоступен/сбой (грузим файл обычно), false — сервер отверг
        // файл и ошибка уже показана (повторять её обычной загрузкой незачем).
        const probeFile = async (file) => {
            if (!window.AttachmentDedup || !uploadUrl) return null;

            let hash = null;
            try { hash = await window.AttachmentDedup.hash(file, limits); } catch (e) { return null; }
            if (!hash) return null;

            try {
                const {data} = await postJson(uploadUrl, () => {
                    const body = new FormData();
                    body.append('_token', token());
                    body.append('sha256', hash);
                    body.append('name', file.name);
                    body.append('size', String(file.size));
                    return body;
                });
                if (data && data.ok && data.attachment) {
                    const reused = data.attachment;
                    reused.bound = false;
                    reused.can_delete = true;
                    return reused;
                }
                if (data && data.ok === false && data.errors) {
                    showError(data.errors.join(' '));
                    return false;
                }
            } catch (e) { /* сеть/парсинг — тихо падаем в обычную загрузку */ }
            return null;
        };

        const uploadFiles = async (files) => {
            if (busy) return;
            busy = true;
            clearError();
            try {
                for (const file of Array.from(files)) {
                    const problem = validate(file);
                    if (problem) { showError(problem); continue; }

                    // Такой файл уже есть на сервере — ссылаемся, байты не шлём.
                    const reused = await probeFile(file);
                    if (reused === false) continue;
                    if (reused) { items.push(reused); render(); continue; }

                    let data = null;
                    let status = 0;
                    try {
                        const result = await postJson(uploadUrl, () => {
                            const body = new FormData();
                            body.append('_token', token());
                            body.append('file', file);
                            return body;
                        });
                        status = result.status;
                        data = result.data;
                    } catch (e) {
                        showError('Ошибка сети. Проверьте соединение и попробуйте ещё раз.');
                        break;
                    }

                    if (status === 419) {
                        showError('Сессия формы устарела. Обновите страницу и попробуйте ещё раз.');
                        break;
                    }
                    if (!data || data.ok === false || !data.attachment) {
                        showError(data && data.errors ? data.errors.join(' ') : 'Не удалось загрузить файл «' + file.name + '».');
                        continue;
                    }
                    const uploaded = data.attachment;
                    uploaded.bound = false;
                    uploaded.can_delete = true;
                    items.push(uploaded);
                    render();
                }
            } finally {
                busy = false;
                fileInput.value = '';
            }
        };

        open.addEventListener('click', () => { clearError(); modal.showModal(); });
        modal.querySelectorAll('[data-attachment-close]').forEach((button) => {
            button.addEventListener('click', () => modal.close());
        });
        // Клик по затемнённому фону закрывает окно (Esc — нативно в <dialog>).
        // Закрытие не снимает файлы: они уже загружены и уедут с формой.
        modal.addEventListener('click', (event) => { if (event.target === modal) modal.close(); });

        drop.addEventListener('click', () => fileInput.click());
        fileInput.addEventListener('change', () => uploadFiles(fileInput.files));
        ['dragenter', 'dragover'].forEach((name) => drop.addEventListener(name, (event) => {
            event.preventDefault();
            drop.classList.add('border-yellow-500');
        }));
        ['dragleave', 'drop'].forEach((name) => drop.addEventListener(name, (event) => {
            event.preventDefault();
            drop.classList.remove('border-yellow-500');
        }));
        drop.addEventListener('drop', (event) => {
            if (event.dataTransfer && event.dataTransfer.files) uploadFiles(event.dataTransfer.files);
        });

        render();
    });
});