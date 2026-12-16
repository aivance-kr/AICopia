<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Libraries\InquirySpamGuard;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;

/**
 * POST inquiry/submit 전체 흐름: 스팸은 성공처럼 응답하되 DB·AI 큐에 아무것도 남기지 않는다.
 */
final class InquirySubmitSpamFlowTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $DBGroup = 'tests';
    protected $migrate = false;
    protected $refresh = false;

    /** throttler 캐시가 실행 간에 남으므로 테스트마다 고유 이메일을 쓴다 */
    private string $mark = '';

    protected function setUp(): void
    {
        parent::setUp();
        // 앞선 테스트가 만든 Security 싱글턴이 다른 CSRF 해시를 쥐고 있을 수 있다
        \CodeIgniter\Config\Services::resetSingle('security');
        $this->mark = 'spamflow-test-' . bin2hex(random_bytes(6)) . '@example.com';
    }

    protected function tearDown(): void
    {
        $this->db->table('inquiries')->like('email', 'spamflow-test', 'after')->delete();
        $this->db->table('ai_jobs')->where('type', 'inquiry_classify')->delete();
        parent::tearDown();
    }

    /** @param array<string, string> $over */
    private function post(array $over = [], int $age = 30): \CodeIgniter\Test\TestResponse
    {
        $body = $over + [
            'name'    => '홍길동',
            'email'   => $this->mark,
            'phone'   => '010-1234-5678',
            'subject' => '견적 문의',
            'message' => '쇼핑몰 구축 비용이 궁금합니다. 회신 부탁드립니다.',
            InquirySpamGuard::TOKEN_FIELD => InquirySpamGuard::create()->issueToken(time() - $age),
        ];

        // CSRF(session 방식): 세션 해시와 POST 토큰을 일치시킨다
        $hash = 'a1b2c3d4e5f60718293a4b5c6d7e8f90';
        $body['csrf_test_name'] = $hash;

        return $this->withSession(['csrf_test_name' => $hash])->call('post', 'inquiry/submit', $body);
    }

    private function inquiryCount(): int
    {
        return $this->db->table('inquiries')->where('email', $this->mark)->countAllResults();
    }

    private function aiJobCount(): int
    {
        return $this->db->table('ai_jobs')->where('type', 'inquiry_classify')->countAllResults();
    }

    public function testLegitimateKoreanInquiryIsStoredAndQueued(): void
    {
        $this->post()->assertRedirect();

        $this->assertSame(1, $this->inquiryCount());
        $this->assertSame(1, $this->aiJobCount());
    }

    public function testLegitimateEnglishInquiryIsStored(): void
    {
        $this->post([
            'name' => 'John Smith', 'phone' => '', 'subject' => 'Pricing question',
            'message' => 'Hello, we would like to know more about your enterprise plan.',
        ])->assertRedirect();

        $this->assertSame(1, $this->inquiryCount());
    }

    public function testSpamSampleLooksSuccessfulButStoresNothingAndSkipsAi(): void
    {
        $res = $this->post([
            'name' => 'LfbDjrOpTvnsosnODLMkYm', 'phone' => '2631256443',
            'subject' => 'GjZqmwzBaVxGEAKOSXhxiSzm', 'message' => 'YswtHwSuMrQpEGBo',
        ]);

        $res->assertRedirect();
        $this->assertSame(0, $this->inquiryCount());
        $this->assertSame(0, $this->aiJobCount());
    }

    public function testFourthSubmissionWithinAnHourIsSilentlyDropped(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->post()->assertRedirect();
        }

        $this->assertSame(InquirySpamGuard::RATE_LIMIT_PER_HOUR, $this->inquiryCount());
    }

    public function testHoneypotAndTooFastAreSilentlyDropped(): void
    {
        $this->post([InquirySpamGuard::HONEYPOT_FIELD => 'http://spam.example'])->assertRedirect();
        $this->post([], 1)->assertRedirect();

        $this->assertSame(0, $this->inquiryCount());
        $this->assertSame(0, $this->aiJobCount());
    }
}
