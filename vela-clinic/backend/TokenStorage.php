<?php

declare(strict_types=1);

namespace VelaClinic\AmoCrm;

use RuntimeException;

/**
 * Потокобезопасное файловое хранилище OAuth2-токенов AmoCRM.
 * Использует эксклюзивную блокировку (LOCK_EX) и атомарную замену файла,
 * чтобы параллельные HTTP-запросы не повредили refresh_token.
 */
final class TokenStorage
{
    private readonly string $lockPath;

    public function __construct(
        private readonly string $storagePath,
    ) {
        $this->lockPath = $this->storagePath . '.lock';
    }

    /**
     * Загрузить текущую пару токенов (access_token, refresh_token, expires_at).
     *
     * @return array{access_token: string, refresh_token: string, expires_at: int, token_type?: string}|null
     */
    public function load(): ?array
    {
        if (!is_file($this->storagePath)) {
            return null;
        }

        $raw = file_get_contents($this->storagePath);
        if ($raw === false || trim($raw) === '') {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || empty($decoded['access_token']) || empty($decoded['refresh_token'])) {
            return null;
        }

        return [
            'access_token'  => (string) $decoded['access_token'],
            'refresh_token' => (string) $decoded['refresh_token'],
            'expires_at'    => (int) ($decoded['expires_at'] ?? 0),
            'token_type'    => (string) ($decoded['token_type'] ?? 'Bearer'),
        ];
    }

    /**
     * Атомарно сохранить обновлённую пару токенов на диск.
     *
     * @param array<string, mixed> $tokenPayload
     */
    public function save(array $tokenPayload): void
    {
        $dir = dirname($this->storagePath);
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException("Не удалось создать директорию для хранения токенов: {$dir}");
        }

        $expiresIn = (int) ($tokenPayload['expires_in'] ?? 86400);
        $record = [
            'token_type'    => (string) ($tokenPayload['token_type'] ?? 'Bearer'),
            'access_token'  => (string) ($tokenPayload['access_token'] ?? ''),
            'refresh_token' => (string) ($tokenPayload['refresh_token'] ?? ''),
            'expires_at'    => (int) ($tokenPayload['expires_at'] ?? (time() + $expiresIn)),
            'updated_at'    => gmdate('c'),
        ];

        if ($record['access_token'] === '' || $record['refresh_token'] === '') {
            throw new RuntimeException('Попытка сохранить неполный ответ OAuth2 (отсутствует access_token или refresh_token).');
        }

        $json = json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $tmpPath = $this->storagePath . '.tmp.' . bin2hex(random_bytes(6));

        if (file_put_contents($tmpPath, $json, LOCK_EX) === false) {
            throw new RuntimeException("Не удалось записать временный файл токенов: {$tmpPath}");
        }

        @chmod($tmpPath, 0600);
        if (!rename($tmpPath, $this->storagePath)) {
            @unlink($tmpPath);
            throw new RuntimeException("Не удалось атомарно обновить файл токенов: {$this->storagePath}");
        }
    }

    /**
     * Проверить, истёк ли access_token (с буфером 90 секунд до реального срока).
     *
     * @param array{access_token: string, refresh_token: string, expires_at: int} $tokens
     */
    public function isExpired(array $tokens, int $leewaySeconds = 90): bool
    {
        return ($tokens['expires_at'] ?? 0) <= (time() + $leewaySeconds);
    }

    /**
     * Выполнить критическую секцию обновления токена под файловой блокировкой,
     * исключая гонку (single-use refresh_token в AmoCRM).
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function withRefreshLock(callable $callback): mixed
    {
        $dir = dirname($this->lockPath);
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException("Не удалось создать директорию для lock-файла: {$dir}");
        }

        $handle = fopen($this->lockPath, 'c+');
        if ($handle === false) {
            throw new RuntimeException("Не удалось открыть lock-файл: {$this->lockPath}");
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                throw new RuntimeException('Не удалось получить эксклюзивную блокировку обновления OAuth2-токена.');
            }
            return $callback();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
