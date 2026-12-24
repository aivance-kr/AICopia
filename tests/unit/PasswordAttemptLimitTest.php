<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controllers\Front\AuthController;
use App\Controllers\Front\BoardController;
use App\Controllers\Front\ShopController;
use App\Libraries\AttemptLimiter;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\SiteURI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

/**
 * 로그인·비회원 글 비밀번호의 시도 횟수 제한.
 *
 * @internal
 */
final class PasswordAttemptLimitTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    private const string PASSWORD = 'Right-pass-1';

    protected $DBGroup = 'tests';
    protected $migrate = false;
    protected $refresh = false;

    private string $email;
    private int $userId;
    private int $postId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        session()->destroy();

        $this->email = 'limit' . uniqid() . '@example.test';
        $db          = db_connect();
        $db->table('users')->insert([
            'username' => 'lm' . uniqid(), 'email' => $this->email,
            'password' => password_hash(self::PASSWORD, PASSWORD_DEFAULT),
            'nickname' => '제한테스트', 'role' => 'member', 'is_active' => 1,
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $this->userId = (int) $db->insertID();
    }

    protected function tearDown(): void
    {
        db_connect()->table('users')->where('id', $this->userId)->delete();
        if ($this->postId > 0) {
            db_connect()->table('posts')->where('id', $this->postId)->delete();
        }
        session()->remove(['user_id', 'user_role', 'user_nickname', 'user_grade', 'must_change_password']);
        service('validation')->reset();
        parent::tearDown();
    }

    /** @param array<string, string> $post */
    private function request(string $path, array $post): IncomingRequest
    {
        $appConfig = config('App');
        $request   = new IncomingRequest($appConfig, new SiteURI($appConfig, $path), null, new UserAgent());
        $request->setMethod('POST');
        $request->setGlobal('post', $post);
        $request->setGlobal('request', $post);

        return $request;
    }

    private function login(string $password): RedirectResponse
    {
        session()->remove(['user_id', 'error']);
        $controller = new AuthController();
        $controller->initController(
            $this->request('auth/login', ['email' => $this->email, 'password' => $password]),
            service('response'),
            service('logger')
        );

        return $controller->loginProcess();
    }

    // ── 제한기 ────────────────────────────────────────────────────────────────

    public function testLimiterBlocksAfterMaxAndRecoversAfterWindow(): void
    {
        $limiter = new AttemptLimiter('test', 3, 60);

        foreach (range(1, 3) as $ignored) {
            $this->assertTrue($limiter->attempt('a', 1000));
        }
        $this->assertFalse($limiter->attempt('a', 1001));
        $this->assertTrue($limiter->attempt('b', 1001), '다른 대상까지 막으면 안 된다.');
        $this->assertFalse($limiter->attempt('a', 1059), '막힌 동안의 시도로 기간이 늘거나 줄면 안 된다.');
        $this->assertTrue($limiter->attempt('a', 1060));
    }

    public function testLimiterReleaseReturnsOnlyOneAttempt(): void
    {
        $limiter = new AttemptLimiter('test', 2, 60);
        $limiter->attempt('a', 1000);
        $limiter->attempt('a', 1000);
        $limiter->release('a', 1000);

        $this->assertTrue($limiter->attempt('a', 1000));
        $this->assertFalse($limiter->attempt('a', 1000));

        $limiter->clear('a');
        $this->assertTrue($limiter->attempt('a', 1000));
    }

    // ── 로그인 ────────────────────────────────────────────────────────────────

    /** 한도를 넘으면 맞는 비밀번호로도 로그인되지 않는다. */
    public function testLoginIsBlockedAfterRepeatedFailures(): void
    {
        foreach (range(1, 10) as $ignored) {
            $this->login('Wrong-pass-1');
            $this->assertStringContainsString('올바르지 않습니다', (string) session()->getFlashdata('error'));
        }

        $this->login(self::PASSWORD);

        $this->assertNull(session()->get('user_id'));
        $this->assertStringContainsString('시도가 너무 많습니다', (string) session()->getFlashdata('error'));
    }

    /** 성공하면 횟수가 초기화돼 정상 사용자가 누적으로 막히지 않는다. */
    public function testSuccessfulLoginResetsCount(): void
    {
        foreach (range(1, 3) as $ignored) {
            foreach (range(1, 6) as $ignoredToo) {
                $this->login('Wrong-pass-1');
            }
            $this->login(self::PASSWORD);
            $this->assertSame($this->userId, (int) session()->get('user_id'));
        }
    }

    // ── 비회원 글 ─────────────────────────────────────────────────────────────

    private function board(string $password): BoardController
    {
        $controller = new BoardController();
        $controller->initController(
            $this->request("board/x/{$this->postId}/verify", ['author_password' => $password]),
            service('response'),
            service('logger')
        );

        return $controller;
    }

    public function testGuestPostPasswordIsBlockedAfterRepeatedFailures(): void
    {
        $db    = db_connect();
        $board = $db->table('boards')->get()->getRowArray();
        $this->assertNotNull($board);
        $db->table('posts')->insert([
            'board_id' => $board['id'], 'title' => '비회원 글', 'content' => '내용', 'author_name' => '손님',
            'author_password' => password_hash('4321', PASSWORD_DEFAULT),
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $this->postId = (int) $db->insertID();

        foreach (range(1, 10) as $ignored) {
            $this->board('0000')->guestVerify($board['slug'], $this->postId);
        }
        $this->board('4321')->guestVerify($board['slug'], $this->postId);

        $this->assertNull(session()->get('edit_auth_' . $this->postId));
        $this->assertStringContainsString('시도가 너무 많습니다', (string) session()->getFlashdata('error'));

        // 수정·삭제 요청에 비밀번호를 직접 싣는 경로도 같은 한도를 쓴다.
        $this->board('4321')->delete($board['slug'], $this->postId);
        $this->assertSame(1, $db->table('posts')->where('id', $this->postId)->where('deleted_at IS NULL')->countAllResults());
    }

    // ── 재입고 알림 ───────────────────────────────────────────────────────────

    /** 비회원이 한 이메일 앞으로 신청할 수 있는 수를 제한한다. */
    public function testRestockAlertIsLimitedPerEmail(): void
    {
        $db  = db_connect();
        $ids = [];
        foreach (range(1, 11) as $i) {
            $slug = "limit-{$i}-" . uniqid();
            $db->table('products')->insert([
                'name' => '품절', 'slug' => $slug, 'price' => 1000, 'stock' => 0, 'status' => 'sold_out',
                'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
            ]);
            $ids[$slug] = (int) $db->insertID();
        }

        try {
            $results = [];
            foreach (array_keys($ids) as $slug) {
                $controller = new ShopController();
                $controller->initController(
                    $this->request("shop/{$slug}/restock-alert", ['email' => $this->email]),
                    service('response'),
                    service('logger')
                );
                $results[] = json_decode((string) $controller->restockAlert($slug)->getBody(), true)['success'];
            }

            $this->assertSame([...array_fill(0, 10, true), false], $results);
        } finally {
            $db->table('restock_alerts')->whereIn('product_id', $ids)->delete();
            $db->table('products')->whereIn('id', $ids)->delete();
        }
    }
}
