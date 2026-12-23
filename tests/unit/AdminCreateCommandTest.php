<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Database\Migrations\InvalidateDefaultAdminPassword;
use App\Models\UserModel;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\StreamFilterTrait;
use Config\Database;

/**
 * 기본 관리자 비밀번호 무효화와 `admin:create`.
 *
 * @internal
 */
final class AdminCreateCommandTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use StreamFilterTrait;

    private const LEAKED_PASSWORD = 'admin1234!';

    protected $DBGroup = 'tests';
    protected $migrate = false;
    protected $refresh = false;
    private string $email;

    protected function setUp(): void
    {
        parent::setUp();
        $this->email = 'admin-create-' . uniqid() . '@example.com';
    }

    protected function tearDown(): void
    {
        db_connect()->table('users')->like('email', 'admin-create-', 'after')->delete();
        parent::tearDown();
    }

    public function testCreatesAdminWithPrintedPassword(): void
    {
        command("admin:create {$this->email}");

        $user = $this->row($this->email);
        $this->assertSame('admin', $user['role']);
        $this->assertSame(1, (int) $user['is_active']);
        $this->assertTrue(password_verify($this->printedPassword(), (string) $user['password']));
    }

    public function testExistingAdminNeedsResetOption(): void
    {
        $this->insertUser($this->email, 'admin', 'current-pass');

        command("admin:create {$this->email}");

        $this->assertTrue(password_verify('current-pass', (string) $this->row($this->email)['password']));
    }

    public function testResetReissuesPassword(): void
    {
        $this->insertUser($this->email, 'admin', 'current-pass');

        db_connect()->table('users')->where('email', $this->email)->update(['social_provider' => 'google', 'social_id' => 'intruder-' . uniqid()]);
        command("admin:create {$this->email} --reset");

        $user = $this->row($this->email);
        $this->assertTrue(password_verify($this->printedPassword(), (string) $user['password']));
        $this->assertSame(1, (int) $user['must_change_password']);
        $this->assertNull($this->row($this->email)['social_id'], '연결된 소셜 계정이 남아 있다');
    }

    public function testMemberIsNeverPromoted(): void
    {
        $this->insertUser($this->email, 'member', 'current-pass');

        command("admin:create {$this->email} --reset");

        $user = $this->row($this->email);
        $this->assertSame('member', $user['role']);
        $this->assertTrue(password_verify('current-pass', (string) $user['password']));
    }

    public function testMigrationInvalidatesOnlyLeakedPassword(): void
    {
        $safe = 'admin-create-safe-' . uniqid() . '@example.com';
        $this->insertUser($this->email, 'admin', self::LEAKED_PASSWORD);
        $this->insertUser($safe, 'admin', 'changed-already');

        db_connect()->table('users')->where('email', $this->email)->update(['social_provider' => 'google', 'social_id' => 'intruder-' . uniqid()]);
        require_once APPPATH . 'Database/Migrations/2026-12-23-000001_InvalidateDefaultAdminPassword.php';
        (new InvalidateDefaultAdminPassword(Database::forge('tests')))->up();

        $this->assertFalse(password_verify(self::LEAKED_PASSWORD, (string) $this->row($this->email)['password']));
        $this->assertTrue(password_verify('changed-already', (string) $this->row($safe)['password']));
        $this->assertNull($this->row($this->email)['social_id'], '연결된 소셜 계정이 남아 있다');
    }

    private function insertUser(string $email, string $role, string $password): void
    {
        (new UserModel())->insert([
            'username'             => uniqid('ac'), 'email' => $email, 'nickname' => '테스트', 'role' => $role, 'is_active' => 1,
            'password'             => password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $email): array
    {
        return (array) db_connect()->table('users')->where('email', $email)->get()->getRowArray();
    }

    private function printedPassword(): string
    {
        $this->assertSame(1, preg_match('/\(지금만 표시\): (\S+)/', $this->getStreamFilterBuffer(), $matches));

        return $matches[1];
    }
}
