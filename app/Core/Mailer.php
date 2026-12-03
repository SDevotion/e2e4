<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Минимальный SMTP-клиент без внешних зависимостей.
 * Шифрование: ssl (implicit TLS, обычно 465), tls (STARTTLS, обычно 587), none (25).
 * Авторизация AUTH LOGIN. Письмо — text/plain UTF-8 в base64
 * (base64 не содержит точек, dot-stuffing не нужен).
 */
final class Mailer
{
    private const TIMEOUT = 15;

    /** @return array{ok: bool, error: string} */
    public static function send(array $settings, string $to, string $subject, string $body): array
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

            if (!self::command($socket, 'MAIL FROM:<' . $from . '>', [250], $error))      return self::fail($error);
            if (!self::command($socket, 'RCPT TO:<' . $to . '>', [250, 251], $error))     return self::fail($error);
            if (!self::command($socket, 'DATA', [354], $error))                           return self::fail($error);
            if (!self::command($socket, self::compose($settings, $to, $subject, $body) . "\r\n.", [250], $error)) {
                return self::fail($error);
            }

            $ignored = '';
            self::command($socket, 'QUIT', [221], $ignored);
            return ['ok' => true, 'error' => ''];
        } catch (\Throwable $e) {
            return self::fail('Ошибка SMTP-сессии: ' . $e->getMessage());
        } finally {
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

    /** Читает (возможно многострочный) ответ SMTP и сверяет код */
    private static function expect($socket, array $expectedCodes, ?string &$error): bool
    {
        $response = '';
        while (($line = fgets($socket, 515)) !== false) {
            $response .= $line;
            if (isset($line[3]) && $line[3] === ' ') break; // последняя строка ответа: "250 OK"
        }
        $code = (int)substr($response, 0, 3);
        if (in_array($code, $expectedCodes, true)) return true;

        $error = 'SMTP: ' . trim($response !== '' ? $response : 'нет ответа сервера (таймаут)');
        return false;
    }

    private static function ehloName(): string
    {
        $host = preg_replace('/[^a-z0-9.\-]/i', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
        return $host !== '' ? $host : 'localhost';
    }

    /** @return array{ok: bool, error: string} */
    private static function fail(string $error): array
    {
        return ['ok' => false, 'error' => $error];
    }
}