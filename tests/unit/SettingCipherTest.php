<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\SettingModel;
use CodeIgniter\Config\Services;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

/**
 * API 키 등 비밀 설정의 암호화 저장.
 *
 * @internal
 */
final class SettingCipherTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $DBGroup = 'tests';
    protected $migrate = false;
    protected $refresh = false;

    private string $originalKey;

    /** @var array<string, mixed>|null */
    private ?array $originalRow;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalKey = (string) config('Encryption')->key;
        $this->originalRow = $this->row();
        db_connect()->table('settings')->where('key', 'groq_api_key')->delete();
        $this->useKey(str_repeat('k', 32));
    }

    protected function tearDown(): void
    {
        $this->useKey($this->originalKey);
        db_connect()->table('settings')->where('key', 'groq_api_key')->delete();
        if ($this->originalRow !== null) {
            db_connect()->table('settings')->insert($this->originalRow);
        }
        cache()->delete('site_settings');
        parent::tearDown();
    }

    private function useKey(string $key): void
    {
        config('Encryption')->key = $key;
        Services::resetSingle('encrypter');
        cache()->delete('site_settings');
    }

    /** @return array<string, mixed>|null */
    private function row(): ?array
    {
        return db_connect()->table('settings')->where('key', 'groq_api_key')->get()->getRowArray();
    }

    public function testSecretIsEncryptedAtRestAndInCacheButReadable(): void
    {
        $model = new SettingModel();
        $model->saveSettings(['groq_api_key' => 'gsk-plain'], 'api');

        $this->assertStringStartsWith('enc:v1:', (string) $this->row()['value']);
        $this->assertSame('gsk-plain', $model->getAllAsMap()['groq_api_key']);
        $this->assertStringNotContainsString('gsk-plain', serialize(cache()->get('site_settings')));

        $group = array_column($model->getGroup('api'), 'value', 'key');
        $this->assertSame('gsk-plain', $group['groq_api_key']);
    }

    public function testPlainValueStillWorksAndCanBeEncryptedLater(): void
    {
        $this->useKey('');
        $model = new SettingModel();
        $model->saveSettings(['groq_api_key' => 'gsk-old'], 'api');
        $this->assertSame('gsk-old', $this->row()['value'], '키가 없는 서버도 계속 동작해야 합니다.');

        $this->useKey(str_repeat('k', 32));
        $this->assertSame('gsk-old', $model->getAllAsMap()['groq_api_key']);

        $this->assertGreaterThanOrEqual(1, $model->encryptStoredSecrets());
        $this->assertStringStartsWith('enc:v1:', (string) $this->row()['value']);
        $this->assertSame('gsk-old', $model->getAllAsMap()['groq_api_key']);
        $this->assertSame(0, $model->encryptStoredSecrets());
    }

    public function testUnreadableValueIsNotOverwrittenByBlankForm(): void
    {
        $model = new SettingModel();
        $model->saveSettings(['groq_api_key' => 'gsk-plain'], 'api');

        $this->useKey(str_repeat('x', 32));
        $this->assertSame('', $model->getAllAsMap()['groq_api_key']);
        $model->saveSettings(['groq_api_key' => ''], 'api');

        $this->useKey(str_repeat('k', 32));
        $this->assertSame('gsk-plain', $model->getAllAsMap()['groq_api_key']);

        $model->saveSettings(['groq_api_key' => ''], 'api');
        $this->assertSame('', $this->row()['value'], '읽을 수 있는 값은 비울 수 있어야 합니다.');
    }
}
