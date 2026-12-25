<?php

declare(strict_types=1);

namespace Tests\Unit;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;

/**
 * Welcome 화면 저장 — 그 화면의 설정만 저장하고 다른 설정 키는 무시한다.
 *
 * @internal
 */
final class WelcomeSettingsSaveTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $DBGroup = 'tests';
    protected $migrate = false;
    protected $refresh = false;

    private int $adminId = 0;

    /** @var list<array<string, mixed>> */
    private array $before = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->before = db_connect()->table('settings')->get()->getResultArray();
        db_connect()->table('users')->insert([
            'username' => '설정 관리자', 'nickname' => '설정 관리자', 'email' => bin2hex(random_bytes(6)) . '@test.invalid',
            'password' => password_hash('before', PASSWORD_DEFAULT), 'role' => 'admin', 'is_active' => 1,
        ]);
        $this->adminId = (int) db_connect()->insertID();
    }

    protected function tearDown(): void
    {
        $settings = db_connect()->table('settings');
        $settings->whereNotIn('id', array_column($this->before, 'id') ?: [0])->delete();
        foreach ($this->before as $row) {
            db_connect()->table('settings')->where('id', $row['id'])->update(['value' => $row['value'], 'updated_at' => $row['updated_at']]);
        }
        cache()->delete('site_settings');
        db_connect()->table('users')->where('id', $this->adminId)->delete();
        $_SESSION = [];
        parent::tearDown();
    }

    public function testSavesOnlyWelcomeKeys(): void
    {
        $session = ['user_id' => $this->adminId, 'user_role' => 'admin', 'user_nickname' => '설정 관리자', 'user_grade' => 'bronze'];
        $result  = $this->withSession($session)->post('admin/welcome', [
            csrf_token()             => csrf_hash(),
            'store_homepage'         => 'welcome',
            'welcome_new_title'      => '새로 들어온 상품',
            'welcome_unknown'        => 'x',
            'smtp_host'              => 'attacker.invalid',
            'schedule_orders_expire' => 'attacker',
        ]);

        $result->assertRedirectTo('/admin/welcome');
        $this->assertSame('welcome', $this->value('store_homepage'));
        $this->assertSame('새로 들어온 상품', $this->value('welcome_new_title'));
        $this->assertSame('0', $this->value('welcome_show_hero'));
        $this->assertNull($this->value('welcome_unknown'));
        $this->assertNotSame('attacker.invalid', $this->value('smtp_host'));
        $this->assertNotSame('attacker', $this->value('schedule_orders_expire'));
    }

    private function value(string $key): ?string
    {
        $row = db_connect()->table('settings')->where('key', $key)->get()->getRowArray();

        return $row === null ? null : (string) $row['value'];
    }
}
