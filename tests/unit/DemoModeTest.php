<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Database\Seeds\DemoSeeder;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\StreamFilterTrait;
use CodeIgniter\Test\TestResponse;
use Config\Database;
use Config\Demo;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * 데모 모드 — 막아야 할 경로, 열어 둘 화면, 계정 발급·회수.
 *
 * @internal
 */
final class DemoModeTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use StreamFilterTrait;

    private const array BLOCKED = [
        ['GET', 'auth/register'], ['POST', 'auth/register'], ['GET', 'auth/verify-pending'], ['GET', 'auth/verify/abc'],
        ['POST', 'auth/resend'], ['GET', 'auth/social/google'], ['GET', 'auth/social/google/callback'], ['POST', 'auth/withdraw'],
        ['POST', 'auth/profile'], ['POST', 'shop/sample/restock-alert'],
        ['GET', 'payment/callback/toss'], ['POST', 'payment/callback/toss'], ['POST', 'admin/orders/1/pg-cancel'],
        ['GET', 'admin/backup'], ['GET', 'admin/backup/sample.zip'], ['POST', 'admin/backup/create'],
        ['POST', 'admin/backup/restore'], ['POST', 'admin/backup/restore-server'],
        ['POST', 'admin/settings/theme/upload'], ['POST', 'admin/settings/smtp-test'], ['POST', 'admin/settings/api'],
        ['POST', 'admin/schedule/ai_work/toggle'], ['POST', 'admin/schedule/ai_work/cron'],
        ['POST', 'admin/users/1/edit'], ['POST', 'admin/users/1/delete'], ['POST', 'admin/users/1/verify'], ['POST', 'admin/users/1/resend-verify'],
        ['GET', 'admin/products/naver-search'], ['POST', 'admin/products/import-image'], ['POST', 'admin/products/suggest-category'],
        ['POST', 'admin/products/generate-description'], ['POST', 'admin/products/extract-from-image'],
        ['POST', 'admin/products/image/1/remove-bg'], ['POST', 'admin/sales/ai-report'],
        ['POST', 'admin/inquiries/1/suggest-reply'], ['POST', 'admin/qna/1/suggest-answer'],
    ];

    protected $DBGroup = 'tests';
    protected $migrate = false;
    protected $refresh = false;

    /**
     * @var array<string, int>
     */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(Demo::class)->enabled = true;

        foreach (['데모 관리자' => 'admin', '데모 회원' => 'member'] as $name => $role) {
            db_connect()->table('users')->insert([
                'username' => $name, 'nickname' => $name, 'email' => bin2hex(random_bytes(6)) . '@demo.invalid',
                'password' => password_hash('before', PASSWORD_DEFAULT), 'role' => $role, 'is_active' => 1,
            ]);
            $this->ids[$role] = (int) db_connect()->insertID();
        }
    }

    protected function tearDown(): void
    {
        config(Demo::class)->enabled = false;
        db_connect()->table('users')->whereIn('id', array_values($this->ids))->delete();
        $_SESSION = [];
        parent::tearDown();
    }

    #[DataProvider('provideBlocksPath')]
    public function testBlocksPath(string $method, string $path): void
    {
        foreach (['admin', 'member', null] as $role) {
            $response = $this->request($role, $method, $path);
            $this->assertSame(403, $response->response()->getStatusCode(), "{$role} {$method} {$path}");
            $this->assertStringContainsString('데모', (string) json_decode((string) $response->response()->getBody(), true)['error']);
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideBlocksPath(): iterable
    {
        foreach (self::BLOCKED as [$method, $path]) {
            yield "{$method} {$path}" => [$method, $path];
        }
    }

    public function testBlockedPageGetsHtmlNotice(): void
    {
        $response = $this->withHeaders(['Accept' => 'text/html'])->request('admin', 'GET', 'admin/backup');
        $this->assertSame(403, $response->response()->getStatusCode());
        $this->assertStringContainsString('<html', (string) $response->response()->getBody());
    }

    #[DataProvider('provideScreensStayOpen')]
    public function testScreensStayOpen(string $role, string $path): void
    {
        $this->assertSame(200, $this->request($role, 'GET', $path)->response()->getStatusCode());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideScreensStayOpen(): iterable
    {
        foreach (['admin/settings', 'admin/settings/theme', 'admin/schedule', 'admin/users', 'admin/products', 'admin/orders'] as $path) {
            yield $path => ['admin', $path];
        }
        yield 'auth/profile' => ['member', 'auth/profile'];
        yield 'shop' => ['member', 'shop'];
    }

    public function testNothingIsBlockedOutsideDemoMode(): void
    {
        config(Demo::class)->enabled = false;

        foreach (self::BLOCKED as [$method, $path]) {
            // 비로그인으로 불러 실제 동작 없이 필터만 지나가게 한다
            if (str_starts_with($path, 'admin/') || $path === 'auth/profile' || $path === 'auth/withdraw') {
                $this->assertNotSame(403, $this->request(null, $method, $path)->response()->getStatusCode(), $path);
            }
        }
        $this->assertSame(200, $this->request(null, 'GET', 'auth/register')->response()->getStatusCode());
    }

    public function testDemoScreensHideWhatCannotBeUsed(): void
    {
        $theme = (string) $this->request('admin', 'GET', 'admin/settings/theme')->response()->getBody();
        $this->assertStringNotContainsString('theme/upload', $theme);
        $this->assertStringNotContainsString('admin/backup', $theme);
        $login = (string) $this->request(null, 'GET', 'auth/login')->response()->getBody();
        $this->assertStringNotContainsString('auth/register', $login);
        $this->assertStringNotContainsString('auth/social', $login);
    }

    public function testIssuedPasswordLogsInAndOldSessionEnds(): void
    {
        $this->request('member', 'GET', 'auth/profile');
        $stamped = $_SESSION;
        command('demo:account issue');
        $output = $this->getStreamFilterBuffer();

        $user = db_connect()->table('users')->where('id', $this->ids['member'])->get()->getRowArray();
        $this->assertSame(1, preg_match('/아이디: ' . preg_quote($user['email'], '/') . '\s+비밀번호: (\S+)/u', $output, $match));
        $this->assertTrue(password_verify($match[1], $user['password']));
        $this->assertSame(1, (int) $user['is_active']);

        $response = $this->withSession($stamped)->call('GET', 'auth/profile');
        $this->assertTrue($response->isRedirect(), '이전 공개 때의 세션은 끊겨야 한다');
    }

    public function testRevokeStopsLoginAndOpenSession(): void
    {
        command('demo:account revoke');
        $this->assertTrue($this->request('admin', 'GET', 'admin/products')->isRedirect());
        $user = db_connect()->table('users')->where('id', $this->ids['admin'])->get()->getRowArray();
        $this->assertSame(0, (int) $user['is_active']);
        $this->assertFalse(password_verify('before', $user['password']));
    }

    public function testCommandsAndSeederRefuseOutsideDemoMode(): void
    {
        config(Demo::class)->enabled = false;
        $before = db_connect()->table('users')->orderBy('id')->get()->getResultArray();
        command('demo:account revoke');
        command('demo:account issue');
        command('demo:sanitize');
        $this->assertSame($before, db_connect()->table('users')->orderBy('id')->get()->getResultArray());

        $this->expectException(RuntimeException::class);
        Database::seeder()->call(DemoSeeder::class);
    }

    private function request(?string $role, string $method, string $path): TestResponse
    {
        $session = $role === null ? [] : ['user_id' => $this->ids[$role], 'user_nickname' => $role, 'user_role' => $role, 'user_grade' => 'bronze'];
        $params  = $method === 'GET' ? [] : [csrf_token() => csrf_hash()];

        return $this->withSession($session)->call($method, $path, $params);
    }
}
