<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Libraries\PG\InicisAdapter;
use App\Libraries\PG\NicePayAdapter;
use CodeIgniter\Test\CIUnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * 나이스페이·이니시스 승인 응답 검증.
 *
 * @internal
 */
final class PgConfirmVerificationTest extends CIUnitTestCase
{
    /** @param array<string, mixed> $response */
    private function nicepay(array $response): NicePayAdapter
    {
        return new class ($response) extends NicePayAdapter {
            /** @var list<string> */
            public array $paths = [];

            /** @var list<array<string, mixed>> */
            public array $bodies = [];

            /** @param array<string, mixed> $response */
            public function __construct(private readonly array $response)
            {
                parent::__construct();
            }

            protected function request(string $method, string $path, array $body = []): array
            {
                $this->paths[]  = $path;
                $this->bodies[] = $body;

                return $this->response;
            }
        };
    }

    /** @param array<string, mixed> $response */
    private function inicis(array $response): InicisAdapter
    {
        return new class ($response) extends InicisAdapter {
            /** @param array<string, mixed> $response */
            public function __construct(private readonly array $response)
            {
                parent::__construct();
            }

            protected function request(string $method, string $path, array $body = []): array
            {
                return $this->response;
            }
        };
    }

    /**
     * @param  array<string, mixed> $override
     * @return array<string, mixed>
     */
    private static function niceResponse(array $override = []): array
    {
        return $override + [
            'resultCode' => '0000', 'status' => 'paid', 'tid' => 'UT0000113m01012111051714341073',
            'orderId' => 'ORD-1', 'amount' => 1000, 'payMethod' => 'card',
        ];
    }

    public function testNicepayPaidResponseSucceedsWithOrderNumber(): void
    {
        $adapter = $this->nicepay(self::niceResponse());
        $result  = $adapter->confirm('UT0000113m01012111051714341073', 1000);

        $this->assertTrue($result['success']);
        $this->assertSame('ORD-1', $result['order_number']);
        $this->assertSame(['/payments/UT0000113m01012111051714341073'], $adapter->paths);
    }

    /** @return array<string, array{string}> */
    public static function malformedTidProvider(): array
    {
        return [
            '경로 구분자' => ['T1/x'], '상위 경로' => ['../x'], '쿼리' => ['T1?x=1'],
            '인코딩' => ['T1%2Fx'], '줄바꿈' => ["T1\n"], '빈 값' => [''],
        ];
    }

    /** 형식이 다른 tid 는 PG 로 요청 자체를 보내지 않는다. */
    #[DataProvider('malformedTidProvider')]
    public function testNicepayRejectsMalformedTidWithoutRequest(string $tid): void
    {
        $adapter = $this->nicepay(self::niceResponse());

        $this->assertFalse($adapter->confirm($tid, 1000)['success']);
        $this->assertSame([], $adapter->paths);
    }

    /** @return array<string, array{string|null}> */
    public static function unpaidStatusProvider(): array
    {
        return ['가상계좌 발급' => ['ready'], '취소됨' => ['cancelled'], '실패' => ['failed'], '상태 없음' => [null]];
    }

    #[DataProvider('unpaidStatusProvider')]
    public function testNicepayRejectsUnpaidStatus(?string $status): void
    {
        $result = $this->nicepay(self::niceResponse(['status' => $status]))->confirm('T1', 1000);

        $this->assertFalse($result['success']);
        $this->assertLogContains('critical', '나이스페이 미결제 상태');
    }

    /** 응답에 주문번호가 없으면 빈 값으로 넘겨 호출부의 대조에서 거부되게 한다. */
    public function testNicepayMissingOrderIdNeverMatches(): void
    {
        $this->assertSame('', $this->nicepay(self::niceResponse(['orderId' => null]))->confirm('T1', 1000)['order_number']);
    }

    /** 취소 규격: reason·orderId 필수, 금액을 비우면 전액취소. 취소 요청번호는 재사용할 수 없다. */
    public function testNicepayCancelSendsRequiredFieldsWithFreshRequestNumber(): void
    {
        $adapter = $this->nicepay(['resultCode' => '0000', 'status' => 'cancelled']);

        $this->assertTrue($adapter->cancel('T1', 1000, str_repeat('가', 50))['success']);
        $adapter->cancel('T1', 1000, '주문 취소');

        [$first, $second] = $adapter->bodies;
        $this->assertSame(['/payments/T1/cancel', '/payments/T1/cancel'], $adapter->paths);
        $this->assertSame(['reason', 'orderId'], array_keys($first));
        $this->assertSame(str_repeat('가', 33), $first['reason'], '100바이트를 넘거나 글자가 깨지면 안 된다.');
        $this->assertMatchesRegularExpression('/\A[A-Za-z0-9-]{1,64}\z/', $first['orderId']);
        $this->assertNotSame($first['orderId'], $second['orderId']);
    }

    public function testNicepayCancelFailureReturnsPgMessage(): void
    {
        $result = $this->nicepay(['resultCode' => 'U112', 'resultMsg' => '이미 사용된 OrderId 입니다.'])->cancel('T1', 1000, '취소');

        $this->assertSame(['success' => false, 'message' => '이미 사용된 OrderId 입니다.'], $result);
    }

    public function testInicisRejectsVirtualAccount(): void
    {
        $response = ['resultCode' => '0000', 'tid' => 'T1', 'amt' => 1000, 'payMethod' => 'VBank', 'MOID' => 'ORD-1'];

        $this->assertFalse($this->inicis($response)->confirm('token', 1000)['success']);
        $this->assertLogContains('critical', '이니시스 가상계좌');
    }

    public function testInicisReturnsOrderNumberWhenPresent(): void
    {
        $response = ['resultCode' => '0000', 'tid' => 'T1', 'amt' => 1000, 'payMethod' => 'Card'];

        $this->assertSame('ORD-1', $this->inicis($response + ['MOID' => 'ORD-1'])->confirm('token', 1000)['order_number']);

        $without = $this->inicis($response)->confirm('token', 1000);
        $this->assertTrue($without['success']);
        $this->assertArrayNotHasKey('order_number', $without);
    }
}
