<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Exceptions\RemoteImageException;
use App\Libraries\RemoteImageFetcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * 외부 이미지 가져오기가 내부 주소로 요청하지 않는지 확인한다.
 *
 * @internal
 */
final class RemoteImageFetcherTest extends TestCase
{
    /** 1x1 PNG */
    private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    /**
     * DNS 와 HTTP 를 대신하는 가져오기 도구.
     *
     * @param array<string, list<string>>                                       $dns
     * @param list<array{status: int, redirect: string, body: string}> $responses
     */
    private function fetcher(array $dns = [], array $responses = []): object
    {
        return new class ($dns, $responses) extends RemoteImageFetcher {
            /** @var list<string> */
            public array $requested = [];

            /**
             * @param array<string, list<string>>                                       $dns
             * @param list<array{status: int, redirect: string, body: string}> $responses
             */
            public function __construct(private readonly array $dns, private array $responses)
            {
            }

            protected function resolve(string $host): array
            {
                return $this->dns[$host] ?? [];
            }

            protected function request(string $url, string $host, int $port, string $ip): array
            {
                $this->requested[] = "{$host}:{$port}:{$ip}";

                return array_shift($this->responses);
            }
        };
    }

    /** @return array<string, array{string}> */
    public static function blockedUrlProvider(): array
    {
        return [
            '루프백'          => ['http://127.0.0.1/a.png'],
            '사설 IP'        => ['http://10.0.0.5/a.png'],
            '클라우드 메타데이터'   => ['http://169.254.169.254/latest'],
            '공유 주소 대역'     => ['http://100.64.0.1/a.png'],
            '0.0.0.0'      => ['http://0.0.0.0/a.png'],
            '정수 IP'        => ['http://2130706433/a.png'],
            '16진수 IP'      => ['http://0x7f.0.0.1/a.png'],
            '짧은 IP'        => ['http://127.1/a.png'],
            'IPv6'         => ['http://[::1]/a.png'],
            '점 없는 이름'      => ['http://localhost/a.png'],
            '내부로 조회되는 이름'  => ['http://inside.example.com/a.png'],
            '일부만 내부인 이름'   => ['http://mixed.example.com/a.png'],
            '다른 포트'        => ['http://cdn.example.com:3306/a.png'],
            '계정 정보'        => ['http://cdn.example.com@127.0.0.1/a.png'],
            '역슬래시'         => ['http://cdn.example.com\\@127.0.0.1/a.png'],
            '다른 프로토콜'      => ['file:///etc/passwd'],
        ];
    }

    #[DataProvider('blockedUrlProvider')]
    public function testInternalAddressIsNeverRequested(string $url): void
    {
        $fetcher = $this->fetcher([
            'cdn.example.com'    => ['93.184.216.34'],
            'inside.example.com' => ['192.168.0.10'],
            'mixed.example.com'  => ['93.184.216.34', '127.0.0.1'],
        ]);

        try {
            $fetcher->fetch($url);
            $this->fail('차단되지 않았습니다.');
        } catch (RemoteImageException) {
            $this->assertSame([], $fetcher->requested);
        }
    }

    public function testRedirectToInternalAddressIsBlocked(): void
    {
        $fetcher = $this->fetcher(
            ['cdn.example.com' => ['93.184.216.34']],
            [['status' => 302, 'redirect' => 'http://127.0.0.1/secret', 'body' => '']]
        );

        try {
            $fetcher->fetch('https://cdn.example.com/a.png');
            $this->fail('차단되지 않았습니다.');
        } catch (RemoteImageException) {
            $this->assertSame(['cdn.example.com:443:93.184.216.34'], $fetcher->requested);
        }
    }

    public function testNonImageBodyIsRejected(): void
    {
        $fetcher = $this->fetcher(
            ['cdn.example.com' => ['93.184.216.34']],
            [['status' => 200, 'redirect' => '', 'body' => '{"secret":1}']]
        );

        $this->expectException(RemoteImageException::class);
        $fetcher->fetch('https://cdn.example.com/a.png');
    }

    public function testImageIsReturnedAfterPublicRedirect(): void
    {
        $body    = (string) base64_decode(self::PNG, true);
        $fetcher = $this->fetcher(
            ['cdn.example.com' => ['93.184.216.34'], 'img.example.com' => ['93.184.216.35']],
            [
                ['status' => 301, 'redirect' => 'https://img.example.com/b', 'body' => ''],
                ['status' => 200, 'redirect' => '', 'body' => $body],
            ]
        );

        // 확장자가 달라도 실제 내용의 형식을 따른다.
        $this->assertSame(['body' => $body, 'mime' => 'image/png', 'ext' => 'png'], $fetcher->fetch('http://cdn.example.com/a.jpg'));
    }
}
