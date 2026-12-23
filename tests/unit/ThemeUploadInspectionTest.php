<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controllers\Admin\SettingController;
use CodeIgniter\HTTP\Files\UploadedFile;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\Test\CIUnitTestCase;
use ReflectionProperty;
use ZipArchive;

/**
 * 테마 업로드가 압축을 풀기 전에 내용 검사를 거치는지 확인한다.
 *
 * @internal
 */
final class ThemeUploadInspectionTest extends CIUnitTestCase
{
    private const THEME = 'inspection-test-theme';

    private string $zipPath = '';

    protected function tearDown(): void
    {
        if (is_file($this->zipPath)) {
            unlink($this->zipPath);
        }

        parent::tearDown();
    }

    public function testRejectsThemeWithDangerousCodeBeforeInstalling(): void
    {
        $this->zipPath = (string) tempnam(sys_get_temp_dir(), 'theme');

        $zip = new ZipArchive();
        $zip->open($this->zipPath, ZipArchive::OVERWRITE);
        $zip->addFromString('views/layouts/main.php', '<?php system("id"); ?>');
        $zip->addFromString('public/css/style.css', 'body{}');
        $zip->close();

        $file = $this->createStub(UploadedFile::class);
        $file->method('isValid')->willReturn(true);
        $file->method('hasMoved')->willReturn(false);
        $file->method('getExtension')->willReturn('zip');
        $file->method('getClientExtension')->willReturn('zip');
        $file->method('getClientName')->willReturn(self::THEME . '.zip');
        $file->method('getName')->willReturn(self::THEME . '.zip');
        $file->method('getTempName')->willReturn($this->zipPath);

        $request = $this->createStub(IncomingRequest::class);
        $request->method('getFile')->willReturn($file);

        $controller = new SettingController();
        (new ReflectionProperty($controller, 'request'))->setValue($controller, $request);
        $controller->uploadTheme();

        $error = session('error');
        $this->assertIsString($error);
        $this->assertStringContainsString('테마 내용 검사 실패 (views/layouts/main.php)', $error);
        $this->assertStringContainsString('system()', $error);
        $this->assertDirectoryDoesNotExist(APPPATH . 'Views/themes/' . self::THEME);
        $this->assertDirectoryDoesNotExist(FCPATH . 'themes/' . self::THEME);
    }
}
