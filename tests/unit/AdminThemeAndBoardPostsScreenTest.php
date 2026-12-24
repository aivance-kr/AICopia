<?php

declare(strict_types=1);

namespace Tests\Unit;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;

/**
 * 관리자 테마 설정 화면과 게시판별 게시글 링크가 실제 라우트에서 동작하는지 검증한다.
 *
 * - 테마: 섹션 밖에 둔 마크업은 레이아웃이 버리므로, 모달이 최종 HTML 에 있는지 확인한다.
 * - 게시글: 없는 뷰를 렌더링해 500 이 나던 주소가 전체 게시물 화면으로 이어지는지 확인한다.
 *
 * @internal
 */
final class AdminThemeAndBoardPostsScreenTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $DBGroup = 'tests';
    protected $migrate = false;
    protected $refresh = false;

    private int $adminId;
    private int $boardId;
    private int $postId;

    protected function setUp(): void
    {
        parent::setUp();

        $suffix = bin2hex(random_bytes(5));
        $db     = db_connect();

        $db->table('users')->insert([
            'email'     => "screen-{$suffix}@example.com",
            'username'  => "screen{$suffix}",
            'password'  => password_hash($suffix, PASSWORD_DEFAULT),
            'nickname'  => "screen{$suffix}",
            'role'      => 'admin',
            'is_active' => 1,
        ]);
        $this->adminId = (int) $db->insertID();

        $db->table('boards')->insert(['slug' => "screen-{$suffix}", 'name' => "화면점검 {$suffix}"]);
        $this->boardId = (int) $db->insertID();

        $db->table('posts')->insert([
            'board_id' => $this->boardId,
            'user_id'  => $this->adminId,
            'title'    => "글 {$suffix}",
            'content'  => '본문',
            'author_name' => 'screen',
        ]);
        $this->postId = (int) $db->insertID();
    }

    protected function tearDown(): void
    {
        $db = db_connect();
        $db->table('posts')->where('id', $this->postId)->delete();
        $db->table('boards')->where('id', $this->boardId)->delete();
        $db->table('users')->where('id', $this->adminId)->delete();

        parent::tearDown();
    }

    public function testThemeScreenRendersDuplicateModalBeforeItsScript(): void
    {
        $response = $this->getAsAdmin('admin/settings/theme');
        $response->assertStatus(200);

        $html   = (string) $response->response()->getBody();
        $modal  = strpos($html, 'id="dupModal"');
        $script = strpos($html, "new bootstrap.Modal(document.getElementById('dupModal'))");

        $this->assertIsInt($modal, '중복 테마 확인 모달이 렌더링되지 않았다.');
        $this->assertIsInt($script);
        $this->assertLessThan($script, $modal);
        $this->assertStringContainsString('id="dupThemeName"', $html);
        $this->assertStringContainsString('id="btnConfirmUpdate"', $html);
    }

    public function testBoardPostsRedirectsToPostListFilteredByBoard(): void
    {
        $response = $this->getAsAdmin("admin/boards/{$this->boardId}/posts");

        $response->assertRedirect();
        $this->assertStringEndsWith("/admin/posts?board_id={$this->boardId}", (string) $response->getRedirectUrl());
    }

    public function testUnknownBoardPostsRedirectsToBoardListWithError(): void
    {
        $response = $this->getAsAdmin('admin/boards/999999999/posts');

        $response->assertRedirect();
        $this->assertStringEndsWith('/admin/boards', (string) $response->getRedirectUrl());
        $response->assertSessionHas('error');
    }

    public function testPostListPreselectsRequestedBoard(): void
    {
        $response = $this->getAsAdmin('admin/posts', ['board_id' => $this->boardId]);
        $response->assertStatus(200);

        $this->assertMatchesRegularExpression(
            '/<option value="' . $this->boardId . '"\s+selected>/',
            (string) $response->response()->getBody()
        );
    }

    public function testPostJsonExposesBoardIdForFiltering(): void
    {
        $response = $this->getAsAdmin('admin/posts/json');
        $response->assertStatus(200);

        /** @var array{data: list<array<string, mixed>>} $payload */
        $payload = json_decode((string) $response->response()->getBody(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame($this->boardId, array_column($payload['data'], 'board_id', 'id')[$this->postId] ?? null);
    }

    /** @param array<string, int|string> $query */
    private function getAsAdmin(string $path, array $query = []): TestResponse
    {
        return $this->withSession([
            'user_id'       => $this->adminId,
            'user_nickname' => 'screen',
            'user_role'     => 'admin',
        ])->call('get', $path, $query);
    }
}
