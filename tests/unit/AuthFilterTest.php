<?php

declare(strict_types=1);

use App\Filters\AccountStateFilter;
use App\Filters\AuthFilter;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

/**
 * @internal
 */
final class AuthFilterTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $DBGroup = 'tests';
    protected $migrate = false;
    protected $refresh = false;

    private AuthFilter $filter;

    /** @var list<int> */
    private array $cleanupUsers = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->filter = new AuthFilter();
        // 각 테스트 전 세션 초기화
        session()->destroy();
    }

    protected function tearDown(): void
    {
        if ($this->cleanupUsers !== []) {
            db_connect()->table('users')->whereIn('id', $this->cleanupUsers)->delete();
            $this->cleanupUsers = [];
        }
        parent::tearDown();
    }

    private function insertUser(bool $withdrawn = false, string $role = 'member', bool $active = true): int
    {
        $uid = 'AF' . substr(uniqid(), -8);
        $db  = db_connect();
        $db->table('users')->insert([
            'username'     => $uid,
            'email'        => $uid . '@example.test',
            'password'     => password_hash('pw1234', PASSWORD_DEFAULT),
            'nickname'     => $uid,
            'role'         => $role,
            'is_active'    => $active ? 1 : 0,
            'withdrawn_at' => $withdrawn ? date('Y-m-d H:i:s') : null,
            'created_at'   => date('Y-m-d H:i:s'),
            'updated_at'   => date('Y-m-d H:i:s'),
        ]);
        $id = (int) $db->insertID();
        $this->cleanupUsers[] = $id;

        return $id;
    }

    public function testBeforeRedirectsWhenNotLoggedIn(): void
    {
        $request = service('request');
        $result  = $this->filter->before($request, ['member']);

        $this->assertInstanceOf(RedirectResponse::class, $result);
    }

    /**
     * 이니시스 결제 레이어(iframe) 안에서 order/fail 같은 auth:member 경로가
     * 로드되면 SameSite=Lax 세션 쿠키가 안 실려 로그인 안 한 것처럼 보인다.
     * 로그인 화면으로 튕기는 대신, 최상위 창을 재요청시키는 탈출 페이지를 줘야 한다.
     */
    public function testBeforeReturnsBridgePageWhenNotLoggedInAndFramed(): void
    {
        $request = service('request');
        $request->setHeader('Sec-Fetch-Dest', 'iframe');

        $result = $this->filter->before($request, ['member']);

        $this->assertNotInstanceOf(RedirectResponse::class, $result);
        $this->assertStringContainsString('location.href', (string) $result->getBody());
    }

    public function testBeforeReturnsNullWhenMemberLoggedIn(): void
    {
        $userId = $this->insertUser();
        session()->set(['user_id' => $userId, 'user_role' => 'member']);

        $request = service('request');
        $result  = $this->filter->before($request, ['member']);

        $this->assertNull($result);
    }

    public function testBeforeReturnsNullWhenAdminAccessedByAdmin(): void
    {
        $userId = $this->insertUser(role: 'admin');
        session()->set(['user_id' => $userId, 'user_role' => 'admin']);

        $request = service('request');
        $result  = $this->filter->before($request, ['admin']);

        $this->assertNull($result);
    }

    public function testBeforeRedirectsWhenMemberAccessesAdminArea(): void
    {
        $userId = $this->insertUser();
        session()->set(['user_id' => $userId, 'user_role' => 'member']);

        $request = service('request');
        $result  = $this->filter->before($request, ['admin']);

        $this->assertInstanceOf(RedirectResponse::class, $result);
    }

    /**
     * 관리자가 강제 탈퇴시킨 회원의 세션이 살아있으면 안 된다(최종 리뷰 결함 #4).
     * withdrawn_at 이 채워진 회원은 세션이 있어도 즉시 로그인 화면으로 튕겨야 한다.
     *
     * 로그인 화면으로 보내면서 세션의 로그인 값도 지워야 한다.
     */
    public function testBeforeDestroysSessionAndRedirectsWhenUserIsWithdrawn(): void
    {
        $userId = $this->insertUser(withdrawn: true);
        session()->set(['user_id' => $userId, 'user_role' => 'member']);

        $request = service('request');
        $result  = $this->filter->before($request, ['member']);

        $this->assertInstanceOf(RedirectResponse::class, $result);
        $this->assertStringContainsString('/auth/login', $result->getHeaderLine('Location'));
        $this->assertSame('탈퇴한 계정입니다.', session()->getFlashdata('error'));
        $this->assertNull(session()->get('user_id'));
        $this->assertNull(session()->get('user_role'));
    }

    /** 관리자 권한을 회수하면 이미 로그인한 세션에서도 바로 관리자 화면이 막혀야 한다. */
    public function testDemotedAdminLosesAdminAccessImmediately(): void
    {
        $userId = $this->insertUser(role: 'member');
        session()->set(['user_id' => $userId, 'user_role' => 'admin']);

        $this->assertInstanceOf(RedirectResponse::class, $this->filter->before(service('request'), ['admin']));
        $this->assertSame('member', session()->get('user_role'));
        $this->assertSame($userId, session()->get('user_id'), '강등은 로그아웃이 아니다.');
    }

    /** 비활성화한 계정의 세션은 로그아웃된다. */
    public function testDeactivatedAccountIsLoggedOut(): void
    {
        $userId = $this->insertUser(role: 'admin', active: false);
        session()->set(['user_id' => $userId, 'user_role' => 'admin']);

        $result = $this->filter->before(service('request'), ['admin']);

        $this->assertInstanceOf(RedirectResponse::class, $result);
        $this->assertStringContainsString('/auth/login', $result->getHeaderLine('Location'));
        $this->assertNull(session()->get('user_id'));
    }

    /** 삭제된 계정의 세션도 남아 있으면 안 된다. */
    public function testMissingAccountIsLoggedOut(): void
    {
        session()->set(['user_id' => 4294967295, 'user_role' => 'admin']);

        $this->assertInstanceOf(RedirectResponse::class, $this->filter->before(service('request'), ['admin']));
        $this->assertNull(session()->get('user_id'));
    }

    /**
     * 게시판처럼 AuthFilter 가 없는 화면도 세션 역할로 권한을 판단하므로,
     * 전역 필터가 역할을 맞춰야 한다.
     */
    public function testGlobalFilterSyncsRoleOnPublicRoutes(): void
    {
        $this->assertContains('accountstate', config('Filters')->globals['before']);

        $userId = $this->insertUser(role: 'member');
        session()->set(['user_id' => $userId, 'user_role' => 'admin']);

        $this->assertNull(new AccountStateFilter()->before(service('request')));
        $this->assertSame('member', session()->get('user_role'));
    }

    /** 비로그인 방문자는 전역 필터의 영향을 받지 않는다. */
    public function testGlobalFilterIgnoresGuests(): void
    {
        session()->remove(['user_id', 'user_role']);

        $this->assertNull(new AccountStateFilter()->before(service('request')));
    }

    public function testAfterAlwaysReturnsNull(): void
    {
        $request  = service('request');
        $response = service('response');

        $this->assertNull($this->filter->after($request, $response, null));
        $this->assertNull($this->filter->after($request, $response, ['admin']));
    }
}
