<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\PostModel;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

/**
 * 비밀글 본문이 검색 결과로 드러나지 않는지 검증한다.
 *
 * @internal
 */
final class PostSecretSearchTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $DBGroup = 'tests';
    protected $migrate = false;
    protected $refresh = false;

    private int $boardId;
    private string $word;

    /** @var list<int> */
    private array $posts = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->boardId = (int) db_connect()->table('boards')->get()->getRowArray()['id'];
        $this->word    = 'kw' . uniqid();
    }

    protected function tearDown(): void
    {
        db_connect()->table('posts')->whereIn('id', $this->posts)->delete();
        parent::tearDown();
    }

    private function insertPost(string $title, string $content, bool $secret): int
    {
        $db = db_connect();
        $db->table('posts')->insert([
            'board_id' => $this->boardId, 'title' => $title, 'content' => $content, 'author_name' => '작성자',
            'is_secret' => $secret ? 1 : 0, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return $this->posts[] = (int) $db->insertID();
    }

    public function testSecretBodyIsNotSearchable(): void
    {
        $public      = $this->insertPost('공개글', "본문 {$this->word}", false);
        $secretTitle = $this->insertPost("비밀 {$this->word}", '본문', true);
        $this->insertPost('비밀글', "본문 {$this->word}", true);

        $expected = ['title' => [$secretTitle], 'content' => [$public], 'all' => [$secretTitle, $public]];

        foreach ($expected as $type => $ids) {
            $result = new PostModel()->search($this->boardId, $this->word, $type, 1, 20);

            $this->assertEqualsCanonicalizing($ids, array_map(intval(...), array_column($result['posts'], 'id')), $type);
            $this->assertSame(count($ids), $result['total'], "{$type}: 건수로도 드러나면 안 된다.");
        }
    }
}
