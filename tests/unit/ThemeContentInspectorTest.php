<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Libraries\ThemeContentInspector;
use CodeIgniter\Test\CIUnitTestCase;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionFunction;
use SplFileInfo;
use ZipArchive;

/**
 * 테마 ZIP 내용 검사 테스트.
 *
 * @internal
 */
final class ThemeContentInspectorTest extends CIUnitTestCase
{
    private const PNG_1PX = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    private string $zipPath = '';

    protected function tearDown(): void
    {
        if ($this->zipPath !== '' && is_file($this->zipPath)) {
            unlink($this->zipPath);
        }
        $this->zipPath = '';

        parent::tearDown();
    }

    /**
     * @param array<string, string> $files
     */
    private function inspect(array $files): ?string
    {
        $this->zipPath = (string) tempnam(sys_get_temp_dir(), 'theme');
        $zip           = new ZipArchive();
        $this->assertTrue($zip->open($this->zipPath, ZipArchive::OVERWRITE));

        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();

        return $this->inspectZip($this->zipPath);
    }

    private function inspectZip(string $path): ?string
    {
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path));
        $error = (new ThemeContentInspector())->inspect($zip);
        $zip->close();

        return $error;
    }

    public function testAcceptsNormalTheme(): void
    {
        $view = <<<'PHP'
            <?php $isCurrent = static fn (string $url): bool => $url === uri_string(); ?>
            <?= $this->extend('layouts/main') ?>
            <?php /* system() 은 주석이라 괜찮다 */ foreach ($menus as $menu): ?>
                <a href="<?= esc($menu['url'], 'attr') ?>"><?= $isCurrent($menu['url']) ? 'system' : esc($menu['name']) ?></a>
            <?php endforeach; ?>
            <?= implode(',', array_map(static fn (array $row): string => esc($row['name']), $menus)) ?>
            <?= $this->include('components/file') ?>
            PHP;

        $this->assertNull($this->inspect([
            'views/layouts/main.php' => $view,
            'public/css/style.css'   => 'body { color: #333; }',
            'public/js/app.js'       => 'document.title = "x";',
            'public/img/a.png'       => (string) base64_decode(self::PNG_1PX, true),
            'public/img/a.svg'       => '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg"><path d="M0 0h1"/></svg>',
            'public/fonts/a.woff2'   => 'wOF2' . str_repeat("\0", 40),
            'public/data.json'       => '{"a":1}',
            'README.md'              => 'views/, public/ 밖의 파일은 설치되지 않는다',
        ]));
    }

    #[DataProvider('dangerousViewProvider')]
    public function testRejectsDangerousView(string $code): void
    {
        $error = $this->inspect(['views/home.php' => $code]);

        $this->assertNotNull($error, $code);
        $this->assertStringContainsString('views/home.php', $error);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function dangerousViewProvider(): iterable
    {
        yield 'renderString' => ['<?php $this->renderString(\'x\');'];

        yield '다른 객체의 renderString' => ['<?php $renderer->renderString(\'x\');'];

        yield '$this 를 변수에 담기' => ['<?php $v = $this; $v->render(\'x\');'];

        yield '서비스로 렌더러 얻기' => ['<?php service(\'renderer\')->render(\'x\');'];

        yield '문자열 뒤에 붙인 (...)' => ['<?php array_map(\'sys\' . \'tem\' . trim(...), [\'id\']);'];

        yield '클로저 뒤에 이어진 식(콜백)' => ['<?php array_map(function () {} ? \'system\' : 1, [\'id\']);'];

        yield '클로저 뒤에 이어진 식(대입)' => ['<?php $f = function () {} ? \'system\' : 1; $f(\'id\');'];

        yield '다른 뷰가 넘긴 값(if)' => ['<?php if (0) { $f = fn () => 1; } $f(\'id\');'];

        yield '다른 뷰가 넘긴 값(if:)' => ['<?php if (0): $a = 1; $f = fn () => 1; endif; $f(\'id\');'];

        yield '다른 뷰가 넘긴 값(else:)' => ['<?php if (1): $a = 1; else: $f = fn () => 1; endif; $f(\'id\');'];

        yield '다른 뷰가 넘긴 값(switch)' => ['<?php switch (1) { case 0: $a = 1; $f = fn () => 1; case 1: $f(\'id\'); }'];

        yield '다른 뷰가 넘긴 값(삼항)' => ['<?php $c ? 1 : $f = fn () => 1; $f(\'id\');'];

        yield '다른 뷰가 넘긴 값(for)' => ['<?php for (; 0; $f = fn () => 1) { } $f(\'id\');'];

        yield '다른 뷰가 넘긴 값(goto)' => ['<?php goto x; $f = fn () => 1; x: $f(\'id\');'];

        yield '허용되지 않은 정적 메서드 콜백' => ['<?php array_map(\Config\Services::renderer(...), [1]);'];

        yield 'getGet 필터 콜백' => ['<?php service(\'request\')->getGet(\'c\', FILTER_CALLBACK, [\'options\' => \'system\']);'];

        yield 'getGet 펼침 인자' => ['<?php service(\'request\')->getGet(...[\'c\', 1024, [\'options\' => \'system\']]);'];

        yield 'getGet 일급 호출' => ['<?php $g = service(\'request\')->getGet(...); $g->__invoke(\'c\', 1024, [\'options\' => \'system\']);'];

        yield '세션 속성 쓰기' => ['<?php session()->user_role = \'admin\';'];

        yield '변수에 담은 세션 속성 쓰기' => ['<?php $s = session(); $s->user_role = \'admin\';'];

        yield '구조 분해로 세션 쓰기' => ['<?php [session()->user_role] = [\'admin\'];'];

        yield 'DB 비밀번호 읽기' => ['<?php echo (new \\App\\Models\\PostModel())->db->password;'];

        yield '문자열 속 속성 읽기' => ['<?php echo "{$m->db->password}";'];

        yield '이름이 변수인 속성' => ['<?php echo $m->$name;'];

        yield '정적 속성' => ['<?php \\App\\Models\\PostModel::$x = 1;'];

        yield '삼항으로 바꾼 경로' => ['<?php getimagesize(FCPATH ? \'http://127.0.0.1/\' : \'\');'];

        yield '엘비스로 바꾼 경로' => ['<?php getimagesize(FCPATH . $x ?: \'http://127.0.0.1/\');'];

        yield '상위 폴더 경로' => ['<?php is_file(FCPATH . \'../.env\');'];

        yield '원시 SQL select' => ['<?php (new \\App\\Models\\PostModel())->select(\'(SELECT password FROM users LIMIT 1) AS p\', false);'];

        yield '원시 SQL where' => ['<?php (new \\App\\Models\\PostModel())->where(\'1=1 OR SLEEP(5)\');'];

        yield '이스케이프 끈 whereIn' => ['<?php (new \\App\\Models\\PostModel())->whereIn(\'id\', $x, false);'];

        yield '허용되지 않은 조인' => ['<?php (new \\App\\Models\\PostModel())->join(\'users\', \'users.id = posts.user_id\');'];

        yield '주문 모델 생성' => ['<?php new \\App\\Models\\OrderModel();'];

        yield '뷰 캐시 이름 지정' => ['<?php view(\'a\', [], [\'cache\' => 60, \'cache_name\' => \'site_settings\']);'];

        yield '복제하며 속성 변경' => ['<?php clone($x, [\'a\' => 1]);'];

        yield '뷰 옵션 펼침' => ['<?php view(\'a\', ...[[], [\'cache\' => 60, \'cache_name\' => \'site_settings\']]);'];

        yield '뷰 옵션 이름 키 펼침' => ['<?php view(\'a\', ...[\'options\' => [\'cache\' => 60, \'cache_name\' => \'site_settings\']]);'];

        yield '뷰 옵션 이름 붙인 인자' => ['<?php view(\'a\', options: [\'cache\' => 60]);'];

        yield 'include 펼침' => ['<?php $this->include(\'a\', ...[[\'cache\' => 60]]);'];

        yield '배열 형 변환으로 속성 읽기' => ['<?php $a = (array) new \\App\\Models\\PostModel();'];

        yield '객체 형 변환' => ['<?php $a = (object) $x;'];

        yield 'array_walk 로 속성 바꾸기' => ['<?php $m = new \\App\\Models\\PostModel(); array_walk($m, function (&$v, $k) { $v = \'users\'; });'];

        yield 'array_walk_recursive' => ['<?php array_walk_recursive($m, fn (&$v) => $v = 1);'];

        yield 'current 로 속성 읽기' => ['<?php echo current($m);'];

        yield 'end 로 속성 읽기' => ['<?php echo end($m);'];

        yield '콜백 이름으로 넘긴 reset' => ['<?php array_map(\'reset\', [$m]);'];

        yield 'array_column 으로 DB 비밀번호 읽기' => ['<?php array_column([new \\App\\Models\\PostModel()], \'password\');'];

        yield 'array_column 으로 DB 객체 읽기' => ['<?php array_column([new \\App\\Models\\PostModel()], \'db\');'];

        yield 'array_column 변수 열' => ['<?php array_column($rows, $name);'];

        yield 'array_column 전체 행' => ['<?php array_column($rows, null, \'id\');'];

        yield 'array_column 색인 열' => ['<?php array_column($rows, \'id\', \'password\');'];

        yield 'array_column 펼침' => ['<?php array_column(...[$rows, \'password\']);'];

        yield 'array_column 콜백 이름' => ['<?php array_map(\'array_column\', [$rows], [\'password\']);'];

        yield 'array_column 일급 호출' => ['<?php array_map(array_column(...), [$rows], [\'password\']);'];

        yield 'anchor 속성으로 객체 읽기' => ['<?php echo anchor(\'/\', \'a\', $m);'];

        yield 'form_open 속성으로 객체 읽기' => ['<?php echo form_open(\'/\', $m);'];

        yield '압축 파일 함수' => ['<?php gzopen(\'a.php\', \'w\');'];

        yield '이미지 저장 함수' => ['<?php imagebmp($x, \'a.php\');'];

        yield '확장자가 있는 뷰 이름' => ['<?= view(\'../../../public/uploads/a.jpg\') ?>'];

        yield '변수 뷰 이름' => ['<?= $this->include($name) ?>'];

        yield '뷰 이름 이어 붙이기' => ['<?= $this->include(\'a\' . \'/../x.jpg\') ?>'];

        yield '원격 경로 확인' => ['<?php getimagesize(\'http://127.0.0.1/\');'];

        yield 'use 별칭' => ['<?php use App\\Models\\UserModel as PostModel; new PostModel();'];

        yield 'use 여러 개' => ['<?php use App\\Models\\PostModel, ReflectionFunction as R; new R(\'system\');'];

        yield 'use 묶음' => ['<?php use Config\\{Database as D}; D::connect();'];

        yield '허용되지 않은 모델' => ['<?php new \\App\\Models\\UserModel();'];

        yield '모델 쓰기' => ['<?php (new \\App\\Models\\PostModel())->delete(1);'];

        yield '설정 읽기' => ['<?php config(\'Database\')->default;'];

        yield '서비스 정적 호출' => ['<?php \\Config\\Services::curlrequest();'];

        yield '문자열 클래스' => ['<?php \'PDO\'::connect(\'x\');'];

        yield '세션 변경' => ['<?php session()->set(\'role\', \'admin\');'];

        yield '세션 배열' => ['<?php $_SESSION[\'role\'] = \'admin\';'];

        yield '익명 클래스' => ['<?php new class () { };'];

        yield '네임스페이스 함수' => ['<?php Foo\\system(\'id\');'];

        yield '명령 실행' => ['<?php system("id");'];

        yield '대소문자·전역 이름' => ['<?php \SyStEm("id");'];

        yield '주석을 끼운 호출' => ['<?php system/* x */("id");'];

        yield 'eval' => ['<?php eval("echo 1;");'];

        yield '백틱' => ['<?php echo `id`;'];

        yield 'include' => ['<?php include "/etc/passwd";'];

        yield '파일 읽기' => ['<?= file_get_contents(ROOTPATH . ".env") ?>'];

        yield '파일 쓰기' => ['<?php file_put_contents("a.php", "x");'];

        yield '난독화 해제' => ['<?php echo base64_decode("aWQ=");'];

        yield '문자열 변수 함수' => ['<?php $f = "sys" . "tem"; $f("id");'];

        yield '클로저를 덮어쓴 변수 함수' => ['<?php $f = fn () => 1; $f = "sys" . "tem"; $f("id");'];

        yield '문자열 직접 호출' => ['<?php "system"("id");'];

        yield '괄호 표현식 호출' => ['<?php ("sys" . "tem")("id");'];

        yield '배열 원소 호출' => ['<?php $a = ["system"]; $a[0]("id");'];

        yield '문자열 콜백' => ['<?php array_map("system", ["id"]);'];

        yield 'use function 별칭' => ['<?php use function system as s; s("id");'];

        yield '가변 변수' => ['<?php $$name = 1;'];

        yield '가변 클래스' => ['<?php $c = "PDO"; new $c("sqlite::memory:");'];

        yield '리플렉션' => ['<?php (new ReflectionFunction("system"))->invoke("id");'];

        yield 'DB 직접 접근' => ['<?php \Config\Database::connect()->query("SELECT 1");'];

        yield '환경 변수' => ['<?= $_ENV["database.default.password"] ?>'];

        yield 'env()' => ['<?= env("encryption.key") ?>'];

        yield 'spark 명령' => ['<?php command("migrate:rollback");'];

        yield '짧은 여는 태그' => ['<p>a</p><? system("id"); ?>'];

        yield '중괄호 메서드 호출' => ['<?php $o->{$f}("id");'];

        yield 'namespace 상대 이름' => ['<?php namespace\system("id");'];

        yield '변수 콜백' => ['<?php $f = "sys" . "tem"; array_map($f, ["id"]);'];

        yield '이어 붙인 콜백' => ['<?php array_map("sys" . "tem", ["id"]);'];

        yield '이스케이프한 콜백' => ['<?php array_map("\x73ystem", ["id"]);'];

        yield '이름 붙인 콜백 인자' => ['<?php array_map(array: ["id"], callback: "system");'];

        yield 'foreach 로 덮어쓴 클로저' => ['<?php $f = fn () => 1; foreach (["system"] as $f) { $f("id"); }'];

        yield '구조 분해로 덮어쓴 클로저' => ['<?php $f = fn () => 1; [$f] = ["system"]; $f("id");'];

        yield '참조로 덮어쓴 클로저' => ['<?php $f = fn () => 1; $g = &$f; $g = "system"; $f("id");'];

        yield '매개변수로 가린 클로저' => ['<?php $f = fn () => 1; $h = function ($f) { $f("id"); }; $h("system");'];

        yield '변수 클래스의 정적 호출' => ['<?php $c = "PDO"; $c::connect("x");'];

        yield 'filter_var 콜백' => ['<?php filter_var("id", 1024, ["options" => "system"]);'];

        yield '파이프 연산자' => ['<?php "id" |> "system";'];

        yield '문법 오류' => ['<?php if (true) { echo 1;'];
    }

    #[DataProvider('invalidPublicProvider')]
    public function testRejectsInvalidPublicFile(string $name, string $content): void
    {
        $error = $this->inspect([$name => $content]);

        $this->assertNotNull($error);
        $this->assertStringContainsString($name, $error);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidPublicProvider(): iterable
    {
        $png = (string) base64_decode(self::PNG_1PX, true);

        yield 'PNG 로 위장한 HTML' => ['public/a.png', '<html></html>'];

        yield '확장자와 다른 이미지' => ['public/a.jpg', $png];

        yield 'PHP 가 숨은 이미지' => ['public/a.png', $png . '<?php system("id"); ?>'];

        yield 'PHP 가 숨은 CSS' => ['public/a.css', 'a{} <?= 1 ?>'];

        yield '가짜 폰트' => ['public/a.woff2', 'not a font'];

        yield '바이너리 JS' => ['public/a.js', "a\0b"];

        yield '깨진 JSON' => ['public/a.json', '{a:1'];

        yield 'SVG 스크립트' => ['public/a.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'];

        yield 'SVG 이벤트 속성' => ['public/a.svg', '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>'];

        yield 'SVG javascript 링크' => ['public/a.svg', '<svg xmlns="http://www.w3.org/2000/svg"><a href="java&#10;script:alert(1)"/></svg>'];

        yield 'SVG 엔티티' => ['public/a.svg', '<!DOCTYPE svg [<!ENTITY x "y">]><svg xmlns="http://www.w3.org/2000/svg">&x;</svg>'];

        yield 'SVG 아님' => ['public/a.svg', '<html></html>'];
    }

    public function testRejectsOversizedEntry(): void
    {
        $error = $this->inspect(['public/a.css' => str_repeat('a', ThemeContentInspector::MAX_ENTRY_BYTES + 1)]);

        $this->assertNotNull($error);
        $this->assertStringContainsString('public/a.css', $error);
    }

    public function testRejectsOversizedTotalIncludingIgnoredFiles(): void
    {
        $files = [];
        $count = intdiv(ThemeContentInspector::MAX_TOTAL_BYTES, ThemeContentInspector::MAX_ENTRY_BYTES) + 1;

        for ($i = 0; $i < $count; $i++) {
            $files["etc/{$i}.txt"] = str_repeat('a', ThemeContentInspector::MAX_ENTRY_BYTES);
        }

        $this->assertNotNull($this->inspect($files));
    }

    public function testRejectsTooManyEntries(): void
    {
        $files = [];

        for ($i = 0; $i <= ThemeContentInspector::MAX_ENTRIES; $i++) {
            $files["public/{$i}.css"] = '';
        }

        $this->assertNotNull($this->inspect($files));
    }

    #[DataProvider('provideRejectsAmbiguousEntryName')]
    public function testRejectsAmbiguousEntryName(string $name): void
    {
        $error = $this->inspect([$name => '']);

        $this->assertNotNull($error);
        $this->assertStringContainsString('잘못된 경로', $error);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideRejectsAmbiguousEntryName(): iterable
    {
        yield '현재 폴더' => ['./views/a.php'];

        yield '가운데 현재 폴더' => ['views/./a.php'];

        yield '빈 폴더 이름' => ['views//a.php'];

        yield '절대 경로' => ['/views/a.php'];

        yield '상위 폴더' => ['public/../views/a.php'];

        yield '대문자' => ['Views/a.php'];

        yield '역슬래시' => ['views\\a.php'];

        yield '제어 문자' => ["views/a\n.php"];
    }

    /**
     * 콜백을 받는 함수가 허용 목록에 섞이면 `이름('system')` 으로 검사를 우회할 수 있다.
     */
    public function testAllowedFunctionsDoNotTakeCallbacks(): void
    {
        $allowed = (new ReflectionClass(ThemeContentInspector::class))->getConstant('ALLOWED_FUNCTIONS');
        $this->assertIsArray($allowed);

        foreach ($allowed as $name) {
            if (! function_exists($name) || ! (new ReflectionFunction($name))->isInternal()) {
                continue;
            }

            foreach ((new ReflectionFunction($name))->getParameters() as $parameter) {
                $this->assertStringNotContainsString('callable', (string) $parameter->getType(), $name);
            }
        }
    }

    public function testAcceptsKnownClosureCalls(): void
    {
        $view = <<<'PHP'
            <?php
            $label = static fn (string $v): string => esc($v);
            $wrap  = static function (string $v) use ($label): string { return $label($v); };
            $flags = array_map(\App\Libraries\BoardSkin::isNew(...), $rows);
            $posts = (new \App\Models\PostModel())->select('posts.id, boards.name AS board_name')
                ->join('boards', 'boards.id = posts.board_id', 'inner')->where('is_active', 1)->whereIn('posts.id', $ids)->findAll();
            $page  = service('request')->getGet('page');
            $urls  = array_column($menus, 'url');
            $names = array_column($people, 'name', 'id');
            $ver   = is_file(FCPATH . 'themes/' . $css) ? filemtime(FCPATH . 'themes/' . $css) : $group->value;
            $by    = static fn (array $a, array $b): int => $a['n'] <=> $b['n'];
            usort($rows, $by);
            foreach ($rows as $row) { $cell = static fn (string $v): string => esc($v); echo $cell('x'); }
            if ($rows): $head = static fn (): string => 'h'; echo $head(); endif;
            echo $wrap('a'), $urlFor->__invoke(1), implode(',', array_map('trim', $names)), "$name(1)";
            PHP;

        $this->assertNull((new ThemeContentInspector())->inspectFile('views/a.php', $view));
    }

    /**
     * 저장소에 든 테마와 샘플 ZIP 은 그대로 다시 올릴 수 있어야 한다.
     */
    public function testAcceptsBundledThemes(): void
    {
        $inspector = new ThemeContentInspector();
        $checked   = 0;

        foreach (['views/' => APPPATH . 'Views/themes', 'public/' => FCPATH . 'themes'] as $prefix => $root) {
            $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

            /** @var SplFileInfo $item */
            foreach ($items as $item) {
                if (str_starts_with($item->getFilename(), '.') || $item->getExtension() === 'md') {
                    continue;
                }
                $name = $prefix . substr($item->getPathname(), strlen($root) + 1);
                $this->assertNull($inspector->inspectFile($name, (string) file_get_contents($item->getPathname())), $name);
                $checked++;
            }
        }
        $this->assertGreaterThan(0, $checked);

        foreach ([...(glob(ROOTPATH . '*.zip') ?: []), ...(glob(ROOTPATH . 'themes/*.zip') ?: [])] as $path) {
            $this->assertNull($this->inspectZip($path), $path);
        }
    }
}
