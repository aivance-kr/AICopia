<?php

declare(strict_types=1);

namespace Tests\Unit;

use CodeIgniter\Test\CIUnitTestCase;

/**
 * 커밋된 에디터 파일이 화면 설정·package.json 과 어긋나지 않는지 확인한다.
 *
 * public/hugerte/ 는 필요한 파일만 복사해 두므로, 플러그인을 추가하거나 버전만 올리면
 * 운영에서 에디터가 뜨지 않거나 npm audit 이 다른 버전을 검사하게 된다.
 *
 * @internal
 */
final class HugeRteAssetsTest extends CIUnitTestCase
{
    private const string DIRECTORY = ROOTPATH . 'public/hugerte/';

    public function testCommittedVersionMatchesPackageJson(): void
    {
        $package = json_decode((string) file_get_contents(ROOTPATH . 'package.json'), true);
        $header  = (string) file_get_contents(self::DIRECTORY . 'hugerte.min.js', length: 200);

        $this->assertStringContainsString('HugeRTE version ' . $package['devDependencies']['hugerte'] . ' ', $header);
        $this->assertFileExists(self::DIRECTORY . 'license.txt', 'MIT 라이선스 표시를 함께 배포해야 합니다.');
    }

    public function testEveryPluginAndLanguageUsedInViewsExists(): void
    {
        $editors = 0;
        $files   = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(APPPATH . 'Views', \FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            $source = (string) file_get_contents($file->getPathname());
            if (! str_contains($source, 'hugerte.init(')) {
                continue;
            }

            $editors++;
            $this->assertSame(1, preg_match("/plugins: '([^']+)'/", $source, $plugins), $file->getPathname());
            $this->assertSame(1, preg_match("/language: '([^']+)'/", $source, $language), $file->getPathname());

            foreach (explode(' ', $plugins[1]) as $plugin) {
                $this->assertFileExists(self::DIRECTORY . "plugins/{$plugin}/plugin.min.js");
            }
            $this->assertFileExists(self::DIRECTORY . "langs/{$language[1]}.js");
        }

        $this->assertGreaterThan(0, $editors);
    }
}
