<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controllers\Front\AuthController;
use App\Libraries\SessionAccountGuard;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\SiteURI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

/**
 * 비밀번호를 바꾸면 다른 기기의 로그인이 끊기는지, 로그인 화면이 가입 여부를 드러내지 않는지.
 *
 * @internal
 */
final class SessionStampTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $DBGroup = 'tests';
    protected $migrate = false;
    protected $refresh = false;

    /** @var array<string, mixed> */
    private array $user;

    protected function setUp(): void
    {
        parent::setUp();
        session()->destroy();
        $db = db_connect();
        $db->table('users')->insert([
            'username' => 'st' . uniqid(), 'email' => 'st' . uniqid() . '@example.test',
            'password' => password_hash('Right-pass-1', PASSWORD_DEFAULT),
            'nickname' => '세션테스트', 'role' => 'member', 'is_active' => 1,
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $this->user = $db->table('users')->where('id', $db->insertID())->get()->getRowArray();
    }

    protected function tearDown(): void
    {
        db_connect()->table('users')->where('id', $this->user['id'])->delete();
        session()->destroy();
        service('validation')->reset();
        parent::tearDown();
    }

    private function changePassword(): string
    {
        $hash = password_hash('New-pass-1', PASSWORD_DEFAULT);
        db_connect()->table('users')->where('id', $this->user['id'])->update(['password' => $hash]);

        return $hash;
    }

    public function testOtherSessionEndsWhenPasswordChanges(): void
    {
        SessionAccountGuard::start($this->user);
        $this->assertNull(new SessionAccountGuard()->refresh());

        $this->changePassword();

        $this->assertStringContainsString('비밀번호가 변경', (string) new SessionAccountGuard()->refresh());
        $this->assertNull(session()->get('user_id'));
    }

    public function testOwnSessionSurvivesPasswordChange(): void
    {
        SessionAccountGuard::start($this->user, true);
        SessionAccountGuard::passwordChanged($this->changePassword());

        $this->assertNull(new SessionAccountGuard()->refresh());
        $this->assertSame((int) $this->user['id'], (int) session()->get('user_id'));
        $this->assertNull(session()->get('must_change_password'));
    }

    /** 배포 전에 로그인한 세션은 끊지 않되, 그 뒤의 비밀번호 변경은 적용한다. */
    public function testSessionWithoutStampIsAdopted(): void
    {
        session()->set(['user_id' => $this->user['id'], 'user_role' => 'member']);
        $this->assertNull(new SessionAccountGuard()->refresh());

        $this->changePassword();
        $this->assertNotNull(new SessionAccountGuard()->refresh());
    }

    private function loginError(string $password): string
    {
        $config  = config('App');
        $post    = ['email' => $this->user['email'], 'password' => $password];
        $request = new IncomingRequest($config, new SiteURI($config, 'auth/login'), null, new UserAgent());
        $request->setMethod('POST');
        $request->setGlobal('post', $post);
        $request->setGlobal('request', $post);

        $controller = new AuthController();
        $controller->initController($request, service('response'), service('logger'));
        $controller->loginProcess();

        return (string) session()->getFlashdata('error');
    }

    public function testUnverifiedNoticeRequiresCorrectPassword(): void
    {
        db_connect()->table('users')->where('id', $this->user['id'])->update(['is_active' => 0]);

        $this->assertSame('이메일 또는 비밀번호가 올바르지 않습니다.', $this->loginError('Wrong-pass-1'));
        $this->assertStringContainsString('이메일 인증이 필요합니다', $this->loginError('Right-pass-1'));
    }
}
