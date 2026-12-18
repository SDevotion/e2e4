<?php
declare(strict_types=1);

namespace App\Core;

use App\Models\Settings;

/**
 * Минимальный SMTP-клиент без внешних зависимостей.
 *
 * v3.8: ЯВНЫЙ API вместо угадывания контекста по URL.
 *   - queue()   — поставить письмо в очередь и отправить ПОСЛЕ ответа (веб-путь).
 *   - sendNow() — синхронная отправка с реальным результатом (воркер, админ-тест).
 *   - send()    — @deprecated алиас queue() для совместимости.
 *   Мост isSyncContext()/SYNC_PATHS удалён: контроллеры вызывают нужный метод сами.
 *
 * Очередь БЕЗ СЕКРЕТОВ: в payload только to/subject/body; SMTP-настройки
 * резолвятся в момент отправки из settings/mail.json (поддерживает ротацию пароля).
 * Legacy-задачи с payload['settings'] продолжают работать.
 *
 * Шифрование: ssl (465), tls (STARTTLS, 587), none (25). AUTH LOGIN. text/plain base64.
 */
final class Mailer
{
    private const TIMEOUT = 5;          // connect и чтение ответа (было 15)
    private const SESSION_DEADLINE = 10; // общий лимит SMTP-сессии, сек (#1)

    private static ?float $deadline = null;

    /** @var array<int, array> */
    private static array $deferred = [];
    private static bool $flushRegistered = false;

    /** Payload очереди — БЕЗ настроек и секретов. */
    public static function buildPayload(string $to, string $subject, string $body): array
    {
        return ['to' => $to, 'subject' => $subject, 'body' => $body];
    }

    /** Настройки для отправки: актуальные из хранилища; legacy payload — как есть. */
    public static function resolveSettings(array $payload): array
    {
        if (isset($payload['settings']) && is_array($payload['settings'])) {
            return $payload['settings'];
        }
        return Settings::mail();
    }

    /**
     * Отложенная отправка: письмо ставится в очередь и уходит после ответа клиенту.
     * ok=true означает «принято к отправке», а не «доставлено».
     * @return array{ok: bool, error: string}
     */
    public static function queue(array $settings, string $to, string $subject, string $body): array
    {
        if (!Settings::mailReady($settings)) {
            return self::fail('Почтовый сервер не настроен.');
        }

        $payload = self::buildPayload($to, $subject, $body);
        $id = Queue::enqueue('mail.send', $payload);
        self::$deferred[] = ['id' => $id, 'payload' => $payload];

        if (!self::$flushRegistered) {
            self::$flushRegistered = true;
            register_shutdown_function([self::class, 'flush']);
        }
        return ['ok' => true, 'error' => ''];
    }

    /**
     * @deprecated используй queue() (веб) или sendNow() (воркер/тест).
     * @return array{ok: bool, error: string}
     */
    public static function send(array $settings, string $to, string $subject, string $body): array
    {
        return self::queue($settings, $to, $subject, $body);
    }

    /** Отправка отложенных писем после отдачи ответа. */
    public static function flush(): void
    {
        if (self::$deferred === []) return;
        $jobs = self::$deferred;
        self::$deferred = [];

        if (session_status() === PHP_SESSION_ACTIVE) @session_write_close();
        $isWeb = PHP_SAPI !== 'cli';
        $canDefer = $isWeb && function_exists('fastcgi_finish_request');
        if ($canDefer) @fastcgi_finish_request();

        // На non-FPM веб (mod_php/CGI) ответ ещё не отдан — не блокируем
        // пользователя серией писем: шлём не более одного, остальные остаются
        // в очереди для cron/воркера. FPM (ответ отдан) и CLI (воркер) шлют все.
        if ($isWeb && !$canDefer) {
            $jobs = array_slice($jobs, 0, 1);
        }

        foreach ($jobs as $job) {
            $p = $job['payload'];
            $result = self::sendNow(
                self::resolveSettings($p),
                (string)$p['to'],
                (string)$p['subject'],
                (string)$p['body']
            );
            if ($result['ok']) {
                Queue::complete((int)$job['id']);
            } else {
                Queue::fail([
                    'id' => (int)$job['id'],
                    'type' => 'mail.send',
                    'payload' => $p,
                    'attempts' => 0,
                ], $result['error']);
                error_log('[mailer] deferred send failed: ' . $result['error']);
            }
        }
    }

    /** Синхронная отправка. @return array{ok: bool, error: string} */
    public static function sendNow(array $settings, string $to, string $subject, string $body): array
    {
        $host = (string)($settings['host'] ?? '');
        $from = (string)($settings['from_email'] ?? '');

        if ($host === '' || !preg_match('/^[a-zA-Z0-9.\-]+$/', $host)) return self::fail('Не указан корректный SMTP-сервер.');
        if (!filter_var($from, FILTER_VALIDATE_EMAIL)) return self::fail('Не указан корректный адрес отправителя.');
        if (!filter_var($to, FILTER_VALIDATE_EMAIL))   return self::fail('Некорректный адрес получателя.');

        $port = max(1, min(65535, (int)($settings['port'] ?? 465)));
        $encryption = (string)($settings['encryption'] ?? 'ssl');
        $address = ($encryption === 'ssl' ? 'ssl' : 'tcp') . '://' . $host . ':' . $port;

        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client($address, $errno, $errstr, self::TIMEOUT);
        if ($socket === false) {
            return self::fail('Не удалось подключиться к ' . $address . ': ' . ($errstr !== '' ? $errstr : 'ошибка ' . $errno));
        }
        stream_set_timeout($socket, self::TIMEOUT);
        self::$deadline = microtime(true) + self::SESSION_DEADLINE;

        try {
            $error = '';
            if (!self::expect($socket, [220], $error)) return self::fail($error);

            $ehlo = self::ehloName();
            if (!self::command($socket, 'EHLO ' . $ehlo, [250], $error)) return self::fail($error);

            if ($encryption === 'tls') {
                if (!self::command($socket, 'STARTTLS', [220], $error)) return self::fail($error);
                $crypto = @stream_socket_enable_crypto(
                    $socket,
                    true,
                    STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT
                );
                if ($crypto !== true) return self::fail('Не удалось установить шифрование (STARTTLS).');
                if (!self::command($socket, 'EHLO ' . $ehlo, [250], $error)) return self::fail($error);
            }

            $username = (string)($settings['username'] ?? '');
            if ($username !== '') {
                if (!self::command($socket, 'AUTH LOGIN', [334], $error)) return self::fail('Сервер не принял AUTH LOGIN: ' . $error);
                if (!self::command($socket, base64_encode($username), [334], $error)) return self::fail($error);
                if (!self::command($socket, base64_encode((string)($settings['password'] ?? '')), [235], $error)) {
                    return self::fail('Авторизация отклонена (проверьте логин и пароль): ' . $error);
                }
            }

            if (!self::command($socket, 'MAIL FROM:<' . $from . '>', [250], $error))  return self::fail($error);
            if (!self::command($socket, 'RCPT TO:<' . $to . '>', [250, 251], $error)) return self::fail($error);
            if (!self::command($socket, 'DATA', [354], $error))                      return self::fail($error);
            if (!self::command($socket, self::compose($settings, $to, $subject, $body) . "\r\n.", [250], $error)) {
                return self::fail($error);
            }

            $ignored = '';
            self::command($socket, 'QUIT', [221], $ignored);
            return ['ok' => true, 'error' => ''];
        } catch (\Throwable $e) {
            return self::fail('Ошибка SMTP-сессии: ' . $e->getMessage());
        } finally {
            self::$deadline = null;
            fclose($socket);
        }
    }

    private static function compose(array $settings, string $to, string $subject, string $body): string
    {
        $subject = str_replace(["\r", "\n"], ' ', $subject);
        $fromName = trim((string)($settings['from_name'] ?? ''));
        $fromHeader = $fromName !== ''
            ? mb_encode_mimeheader($fromName, 'UTF-8', 'B') . ' <' . $settings['from_email'] . '>'
            : (string)$settings['from_email'];

        $headers = [
            'Date: ' . date('r'),
            'From: ' . $fromHeader,
            'To: <' . $to . '>',
            'Subject: ' . mb_encode_mimeheader($subject, 'UTF-8', 'B'),
            'Message-ID: <' . bin2hex(random_bytes(16)) . '@' . self::ehloName() . '>',
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
        ];

        $body = str_replace(["\r\n", "\r"], "\n", $body);
        $encoded = rtrim(chunk_split(base64_encode($body), 76, "\r\n"));

        return implode("\r\n", $headers) . "\r\n\r\n" . $encoded;
    }

    /** @param resource $socket */
    private static function command($socket, string $command, array $expectedCodes, ?string &$error): bool
    {
        fwrite($socket, $command . "\r\n");
        return self::expect($socket, $expectedCodes, $error);
    }

    /** @param resource $socket */
    private static function expect($socket, array $expectedCodes, ?string &$error): bool
    {
        // Общий дедлайн сессии: каждое чтение не дольше оставшегося времени.
        if (self::$deadline !== null) {
            $remaining = self::$deadline - microtime(true);
            if ($remaining <= 0) { $error = 'SMTP: превышен общий лимит времени сессии'; return false; }
            stream_set_timeout($socket, (int)max(1, min(self::TIMEOUT, ceil($remaining))));
        }
        $response = '';
        while (($line = fgets($socket, 515)) !== false) {
            $response .= $line;
            if (isset($line[3]) && $line[3] === ' ') break;
            if (self::$deadline !== null && microtime(true) >= self::$deadline) {
                $error = 'SMTP: превышен общий лимит времени сессии';
                return false;
            }
        }
        $code = (int)substr($response, 0, 3);
        if (in_array($code, $expectedCodes, true)) return true;

        $error = 'SMTP: ' . trim($response !== '' ? $response : 'нет ответа сервера (таймаут)');
        return false;
    }

    private static function ehloName(): string
    {
        // Имя для EHLO/Message-ID берём из настроенного адреса форума, а не из
        // Host запроса (подделываем). Нет настройки — нейтральный localhost.
        $host = (string)parse_url((string)(Settings::mail()['site_url'] ?? ''), PHP_URL_HOST);
        $host = preg_replace('/[^a-z0-9.\-]/i', '', $host);
        return $host !== '' ? $host : 'localhost';
    }

    /** @return array{ok: bool, error: string} */
    private static function fail(string $error): array
    {
        return ['ok' => false, 'error' => $error];
    }
}