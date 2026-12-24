<?php

declare(strict_types=1);

namespace App\Libraries;

/**
 * settings 테이블에 저장하는 API 키·비밀번호의 암호화.
 *
 * .env 의 encryption.key 로 암호화하므로 DB 나 백업 파일만으로는 값을 알 수 없다.
 * 키가 설정되지 않은 서버에서는 기존처럼 평문으로 저장한다.
 */
final class SettingCipher
{
    /** 암호화해서 저장하는 설정 키 */
    public const array SECRET_KEYS = [
        'groq_api_key',
        'anthropic_api_key',
        'openrouter_api_key',
        'naver_shopping_client_secret',
        'clipdrop_api_key',
        'smtp_pass',
    ];

    private const string PREFIX = 'enc:v1:';

    public static function isAvailable(): bool
    {
        return (string) config('Encryption')->key !== '';
    }

    public static function isSecret(string $key): bool
    {
        return in_array($key, self::SECRET_KEYS, true);
    }

    public static function isEncrypted(string $value): bool
    {
        return str_starts_with($value, self::PREFIX);
    }

    public static function encrypt(string $value): string
    {
        if ($value === '' || ! self::isAvailable()) {
            return $value;
        }

        return self::PREFIX . base64_encode(service('encrypter')->encrypt($value));
    }

    /** @return string|null 암호화한 뒤 encryption.key 가 바뀌었거나 없어져 풀 수 없으면 null */
    public static function decrypt(string $value): ?string
    {
        if (! self::isEncrypted($value)) {
            return $value;
        }

        try {
            return (string) service('encrypter')->decrypt((string) base64_decode(substr($value, strlen(self::PREFIX)), true));
        } catch (\Throwable $e) {
            log_message('error', '암호화된 설정을 풀 수 없습니다. encryption.key 를 확인하세요: ' . $e->getMessage());

            return null;
        }
    }
}
