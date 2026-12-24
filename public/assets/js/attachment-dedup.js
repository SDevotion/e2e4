/**
 * Preflight вложений: считаем SHA-256 файла в браузере, чтобы спросить сервер,
 * есть ли уже такое содержимое. Есть — вложение создаётся по одному хэшу,
 * и байты по сети не отправляются вообще.
 *
 * Здесь только хэширование: сам запрос отправляет загрузчик модалки своим
 * postJson() — единый путь CSRF-токена и повтора при 419, без второго fetch.
 *
 * Ограничения безопасности и совместимости:
 *  - только защищённый контекст (crypto.subtle требует HTTPS);
 *  - файлы больше лимита не хэшируем (память вкладки) — обычная загрузка;
 *  - флаг доступности и потолок приезжают с сервера в Attachment::jsLimits();
 *  - любой сбой → null, вызывающий код грузит файл как раньше.
 *
 * Подключение: <script src="/assets/js/attachment-dedup.js" defer></script>
 * (выводится один раз в partials/attachment/button.php).
 */
(function () {
    'use strict';

    const DEFAULT_HASH_CAP = 32 * 1024 * 1024; // 32 МиБ

    function available(limits) {
        return !!(limits && limits.dedup_probe
            && window.isSecureContext
            && window.crypto && window.crypto.subtle
            && typeof File !== 'undefined');
    }

    /**
     * SHA-256 файла в hex или null (пробник недоступен/файл велик/сбой чтения).
     * @param {File} file
     * @param {object} limits Attachment::jsLimits() из data-limits
     * @returns {Promise<string|null>}
     */
    async function hash(file, limits) {
        if (!available(limits) || !file) return null;

        const cap = Number(limits.probe_hash_max_bytes) || DEFAULT_HASH_CAP;
        if (!(file.size > 0) || file.size > cap) return null;

        try {
            const buf = await file.arrayBuffer();
            const digest = await window.crypto.subtle.digest('SHA-256', buf);
            return Array.from(new Uint8Array(digest))
                .map((b) => b.toString(16).padStart(2, '0'))
                .join('');
        } catch (e) {
            return null; // чтение/хэширование не удалось — обычная загрузка
        }
    }

    window.AttachmentDedup = { available: available, hash: hash };
})();