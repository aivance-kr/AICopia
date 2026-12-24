<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Libraries\BackupManager;
use App\Libraries\SupplierLicenseStorage;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

/**
 * 사업자등록증이 공개 폴더 밖에 보관되고 백업에서 빠지지 않는지.
 *
 * @internal
 */
final class SupplierLicenseStorageTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $DBGroup = 'tests';
    protected $migrate = false;
    protected $refresh = false;

    private string $root;
    private SupplierLicenseStorage $storage;
    private int $supplierId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/aicopia-license-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/public', 0750, true);
        $this->storage = new SupplierLicenseStorage($this->root . '/private/suppliers/', $this->root . '/public/');
    }

    protected function tearDown(): void
    {
        db_connect()->table('suppliers')->where('id', $this->supplierId)->delete();
        helper('filesystem');
        delete_files($this->root, true);
        rmdir($this->root);
        parent::tearDown();
    }

    public function testLegacyFileIsMovedOutOfPublicFolder(): void
    {
        file_put_contents($this->root . '/public/lic.pdf', '%PDF-1.4');
        $db = db_connect();
        $db->table('suppliers')->insert([
            'name' => '매입처', 'business_license_path' => '/uploads/suppliers/lic.pdf',
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $this->supplierId = (int) $db->insertID();
        $this->assertSame($this->root . '/public/lic.pdf', $this->storage->resolve('/uploads/suppliers/lic.pdf'), '옮기기 전에도 열려야 합니다.');

        $this->storage->moveLegacyFiles();

        $this->assertFileDoesNotExist($this->root . '/public/lic.pdf');
        $stored = $db->table('suppliers')->where('id', $this->supplierId)->get()->getRowArray()['business_license_path'];
        $this->assertSame('private/suppliers/lic.pdf', $stored);
        $this->assertSame($this->root . '/private/suppliers/lic.pdf', $this->storage->resolve($stored));

        $this->storage->delete($stored);
        $this->assertNull($this->storage->resolve($stored));
    }

    public function testResolveIgnoresDirectoryPartsAndEmptyPath(): void
    {
        $this->assertNull($this->storage->resolve(null));
        $this->assertNull($this->storage->resolve('../../../../etc/passwd'));
    }

    public function testBackupContainsPrivateFiles(): void
    {
        mkdir($this->root . '/private/suppliers', 0750, true);
        file_put_contents($this->root . '/private/suppliers/lic.pdf', '%PDF-1.4');
        $zip = new \ZipArchive();
        $zip->open($this->root . '/a.zip', \ZipArchive::CREATE);

        $manager = new BackupManager([], $this->root . '/backups', $this->root . '/public', $this->root . '/private');
        self::getPrivateMethodInvoker($manager, 'addDirectory')($zip, $this->root . '/private', 'private');
        $zip->addFromString('database.sql', '');
        $zip->addFromString('manifest.json', '{"format":"aicopia-backup","version":1}');
        $zip->close();

        // 비공개 폴더가 든 백업도 복원 검사를 통과해야 한다(예외가 없으면 통과).
        self::getPrivateMethodInvoker($manager, 'validateArchive')($this->root . '/a.zip');
        $zip->open($this->root . '/a.zip');
        $this->assertSame('%PDF-1.4', $zip->getFromName('private/suppliers/lic.pdf'));
        $zip->close();
    }

    /** 복원은 기존 폴더를 백업의 폴더로 통째로 바꾸고 임시 폴더를 남기지 않는다. */
    public function testRestoreReplacesPrivateDirectory(): void
    {
        mkdir($this->root . '/private', 0750);
        mkdir($this->root . '/staged', 0750);
        file_put_contents($this->root . '/private/old.pdf', 'old');
        file_put_contents($this->root . '/staged/new.pdf', 'new');

        $manager = new BackupManager([], $this->root . '/backups', $this->root . '/public', $this->root . '/private');
        self::getPrivateMethodInvoker($manager, 'replaceDirectory')($this->root . '/staged', $this->root . '/private');

        $this->assertSame([$this->root . '/private/new.pdf'], glob($this->root . '/private/*'));
        $this->assertSame([], glob($this->root . '/private.restore-*'));
        $this->assertDirectoryDoesNotExist($this->root . '/staged');
    }
}
