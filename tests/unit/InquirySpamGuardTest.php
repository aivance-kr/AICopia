<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Libraries\InquirySpamGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class InquirySpamGuardTest extends TestCase
{
    private const NOW = 1_800_000_000;

    private InquirySpamGuard $guard;

    protected function setUp(): void
    {
        $this->guard = new InquirySpamGuard('test-secret');
    }

    /**
     * 3초 이상 지난 유효 토큰을 포함한 입력을 만든다.
     *
     * @param array<string, string> $fields
     *
     * @return array<string, string>
     */
    private function submission(array $fields, int $age = 10): array
    {
        return $fields + [InquirySpamGuard::TOKEN_FIELD => $this->guard->issueToken(self::NOW - $age)];
    }

    /** @return array<string, string> 2026-12-16 실제 유입 스팸 샘플 */
    private static function spamSample(): array
    {
        return [
            'name'    => 'LfbDjrOpTvnsosnODLMkYm',
            'email'   => 'bot@example.com',
            'phone'   => '2631256443',
            'subject' => 'GjZqmwzBaVxGEAKOSXhxiSzm',
            'message' => 'YswtHwSuMrQpEGBo',
        ];
    }

    public function testSpamSampleHitsAllFourSignalsAndIsRejected(): void
    {
        $this->assertSame(4, $this->guard->heuristicSignals(self::spamSample()));
        $this->assertSame('heuristic:4', $this->guard->judge($this->submission(self::spamSample()), '185.220.101.25', self::NOW));
    }

    /** @return array<string, array{array<string, string>}> */
    public static function legitimateProvider(): array
    {
        return [
            '정상 한글 문의' => [[
                'name'    => '홍길동',
                'email'   => 'hong@example.kr',
                'phone'   => '010-1234-5678',
                'subject' => '견적 문의드립니다',
                'message' => '쇼핑몰 구축 비용과 일정이 궁금합니다. 회신 부탁드립니다.',
            ]],
            '정상 한글 문의(연락처·제목 없음)' => [[
                'name'    => '김영희',
                'email'   => 'kim@example.kr',
                'phone'   => '',
                'subject' => '',
                'message' => '제품 도입을 검토 중입니다. 상담 가능한 시간을 알려주세요.',
            ]],
            '공백 있는 정상 영문 문의' => [[
                'name'    => 'John Smith',
                'email'   => 'john@example.com',
                'phone'   => '',
                'subject' => 'Pricing question',
                'message' => 'Hello, we would like to know more about your enterprise plan.',
            ]],
            '해외 번호 영문 문의(연락처 신호 1개)' => [[
                'name'    => 'Emily Johnson',
                'email'   => 'emily@example.com',
                'phone'   => '+1 415 555 0132',
                'subject' => 'Partnership',
                'message' => 'We are interested in a reseller partnership with your team.',
            ]],
            '+82 국제 표기 한국 번호' => [[
                'name'    => '박민수',
                'email'   => 'park@example.kr',
                'phone'   => '+82 10-9876-5432',
                'subject' => '도입 문의',
                'message' => '도입 절차를 알고 싶습니다. 감사합니다 담당자님.',
            ]],
        ];
    }

    /** @param array<string, string> $fields */
    #[DataProvider('legitimateProvider')]
    public function testLegitimateInquiryPasses(array $fields): void
    {
        $this->assertLessThan(InquirySpamGuard::HEURISTIC_THRESHOLD, $this->guard->heuristicSignals($fields));
        $this->assertNull($this->guard->judge($this->submission($fields), '203.0.113.5', self::NOW));
    }

    public function testSingleOrTwoSignalsAreNeverRejected(): void
    {
        // 영문 단일 토큰 이름 + 해외 번호 = 신호 2개 → 통과해야 한다
        $fields = [
            'name'    => 'Christopherwilliamson',
            'email'   => 'c@example.com',
            'phone'   => '+44 20 7946 0958',
            'subject' => 'Hello there',
            'message' => 'Please contact me about the product demo.',
        ];

        $this->assertSame(2, $this->guard->heuristicSignals($fields));
        $this->assertNull($this->guard->judge($this->submission($fields), '203.0.113.5', self::NOW));
    }

    public function testHoneypotFilledIsSpam(): void
    {
        $fields = $this->submission([
            'name' => '홍길동', 'email' => 'a@b.kr', 'message' => '정상적인 내용의 문의입니다 확인 바랍니다',
            InquirySpamGuard::HONEYPOT_FIELD => 'http://spam.example',
        ]);

        $this->assertSame('honeypot', $this->guard->judge($fields, '203.0.113.5', self::NOW));
    }

    public function testSubmitUnderThreeSecondsIsTooFast(): void
    {
        $fields = ['name' => '홍길동', 'email' => 'a@b.kr', 'message' => '정상적인 내용의 문의입니다 확인 바랍니다'];

        $this->assertSame('too_fast', $this->guard->judge($this->submission($fields, 2), '203.0.113.5', self::NOW));
        $this->assertNull($this->guard->judge($this->submission($fields, 3), '203.0.113.5', self::NOW));
    }

    public function testMissingOrForgedTokenIsSpam(): void
    {
        $base = ['name' => '홍길동', 'email' => 'a@b.kr', 'message' => '정상적인 내용의 문의입니다 확인 바랍니다'];

        $this->assertSame('token_invalid', $this->guard->judge($base, '203.0.113.5', self::NOW));
        $this->assertSame('token_invalid', $this->guard->judge($base + [InquirySpamGuard::TOKEN_FIELD => (self::NOW - 60) . '.deadbeef'], '203.0.113.5', self::NOW));

        // 다른 키로 서명한 토큰
        $other = (new InquirySpamGuard('other-secret'))->issueToken(self::NOW - 60);
        $this->assertSame('token_invalid', $this->guard->judge($base + [InquirySpamGuard::TOKEN_FIELD => $other], '203.0.113.5', self::NOW));

        // 타임스탬프만 바꿔치기(오래된 것처럼 위조)
        [, $sig] = explode('.', $this->guard->issueToken(self::NOW));
        $this->assertSame('token_invalid', $this->guard->judge($base + [InquirySpamGuard::TOKEN_FIELD => (self::NOW - 600) . '.' . $sig], '203.0.113.5', self::NOW));
    }

    public function testRejectionReasonNeverContainsUserInput(): void
    {
        $reason = (string) $this->guard->judge($this->submission(self::spamSample()), '185.220.101.25', self::NOW);

        $this->assertStringNotContainsString('LfbDjrOpTvnsosnODLMkYm', $reason);
        $this->assertStringNotContainsString('bot@example.com', $reason);
    }

    /** 암호화 키가 없는 서버도 예측할 수 없는 비밀값을 한 번 만들어 계속 쓴다. */
    public function testGeneratedSecretIsRandomAndPersistent(): void
    {
        $paths = [sys_get_temp_dir() . '/iq-' . uniqid('', true), sys_get_temp_dir() . '/iq-' . uniqid('', true)];

        try {
            $secret = InquirySpamGuard::generatedSecret($paths[0]);
            $this->assertSame(64, strlen($secret));
            $this->assertSame($secret, InquirySpamGuard::generatedSecret($paths[0]));
            $this->assertNotSame($secret, InquirySpamGuard::generatedSecret($paths[1]));
        } finally {
            array_map(unlink(...), $paths);
        }
    }
}
