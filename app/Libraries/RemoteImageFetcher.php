<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Exceptions\RemoteImageException;

/**
 * 외부 URL 의 이미지를 내려받는다.
 *
 * 서버가 대신 요청하므로 주소를 그대로 믿으면 내부망 자원을 읽게 된다. 매 이동(리다이렉트)마다
 * 호스트를 직접 조회해 공인 IP 인지 확인하고, 확인한 그 IP 로만 접속한다.
 */
class RemoteImageFetcher
{
    private const int MAX_BYTES     = 10 * 1024 * 1024;
    private const int MAX_REDIRECTS = 3;

    /** @var array<string, string> 저장을 허용하는 형식과 확장자 */
    private const array EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/gif'  => 'gif',
        'image/webp' => 'webp',
    ];

    /**
     * @return array{body: string, mime: string, ext: string}
     *
     * @throws RemoteImageException
     */
    public function fetch(string $url): array
    {
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $target   = $this->target($url);
            $response = $this->request($url, $target['host'], $target['port'], $target['ip']);

            if ($response['redirect'] !== '') {
                $url = $response['redirect'];

                continue;
            }

            if ($response['status'] !== 200) {
                throw new RemoteImageException('이미지 다운로드에 실패했습니다.');
            }

            // 서버가 보낸 Content-Type 이나 URL 확장자가 아니라 실제 내용으로 판단한다.
            $info = $response['body'] === '' ? false : getimagesizefromstring($response['body']);
            $mime = $info === false ? '' : $info['mime'];
            if (! isset(self::EXTENSIONS[$mime])) {
                throw new RemoteImageException('지원하지 않는 이미지 형식입니다.');
            }

            return ['body' => $response['body'], 'mime' => $mime, 'ext' => self::EXTENSIONS[$mime]];
        }

        throw new RemoteImageException('이미지 주소의 이동 횟수가 너무 많습니다.');
    }

    /**
     * 접속해도 되는 주소인지 확인하고 접속할 IP 를 정한다.
     *
     * @return array{host: string, port: int, ip: string}
     */
    private function target(string $url): array
    {
        // 공백·제어문자·역슬래시·계정 정보는 파서마다 호스트를 다르게 해석할 수 있어 받지 않는다.
        $parts = preg_match('/[\s\\\\\x00-\x1F\x7F]/', $url) === 1 ? false : parse_url($url);
        if ($parts === false || isset($parts['user']) || isset($parts['pass'])) {
            throw new RemoteImageException('유효하지 않은 URL입니다.');
        }

        $scheme = strtolower($parts['scheme'] ?? '');
        $host   = strtolower($parts['host'] ?? '');
        $port   = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);

        // 마지막 구간이 숫자로 시작하는 이름(0x7f.1 등)은 IP 의 다른 표기일 수 있다.
        $isIp   = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
        $isName = preg_match('/\A(?:[a-z0-9_-]+\.)+[a-z][a-z0-9-]*\z/', $host) === 1;

        if (! in_array($scheme, ['http', 'https'], true) || ! in_array($port, [80, 443], true) || (! $isIp && ! $isName)) {
            throw new RemoteImageException('유효하지 않은 URL입니다.');
        }

        $ips = $isIp ? [$host] : $this->resolve($host);
        foreach ($ips as $ip) {
            if (! $this->isAllowedIp($ip)) {
                throw new RemoteImageException('접속할 수 없는 주소입니다.');
            }
        }

        if ($ips === []) {
            throw new RemoteImageException('이미지 다운로드에 실패했습니다.');
        }

        return ['host' => $host, 'port' => $port, 'ip' => $ips[0]];
    }

    /** @return list<string> IPv4 주소 목록. IPv6 는 사설 대역을 감싸는 표기가 많아 쓰지 않는다. */
    protected function resolve(string $host): array
    {
        return gethostbynamel($host) ?: [];
    }

    protected function isAllowedIp(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE) !== false;
    }

    /**
     * 확인한 IP 로만 접속해 한 번 요청한다. 이동은 따라가지 않는다.
     *
     * @return array{status: int, redirect: string, body: string}
     */
    protected function request(string $url, string $host, int $port, string $ip): array
    {
        $body = '';
        $ch   = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_PROTOCOLS_STR  => 'http,https',
            CURLOPT_RESOLVE        => ["{$host}:{$port}:{$ip}"],
            // 프록시를 거치면 프록시가 주소를 다시 조회하므로 확인한 IP 가 무의미해진다.
            CURLOPT_PROXY          => '',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_WRITEFUNCTION  => static function (\CurlHandle $handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > self::MAX_BYTES) {
                    return -1;
                }
                $body .= $chunk;

                return strlen($chunk);
            },
        ]);

        if (curl_exec($ch) === false) {
            throw new RemoteImageException('이미지 다운로드에 실패했습니다.');
        }

        return [
            'status'   => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE),
            'redirect' => (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL),
            'body'     => $body,
        ];
    }
}
