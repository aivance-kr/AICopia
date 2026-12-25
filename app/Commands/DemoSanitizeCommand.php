<?php

declare(strict_types=1);

namespace App\Commands;

use App\Libraries\DemoSanitizer;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Config\Database;
use Config\Demo;

/**
 * 데모 DB 에 기본 데이터만 남긴다. 운영 DB 를 지우지 않도록 데모 모드에서만 돈다.
 */
class DemoSanitizeCommand extends BaseCommand
{
    protected $group       = 'Demo';
    protected $name        = 'demo:sanitize';
    protected $description = '데모 DB 에서 기본 데이터가 아닌 것을 모두 지웁니다.';
    protected $usage       = 'demo:sanitize';

    public function run(array $params)
    {
        if (! config(Demo::class)->enabled) {
            CLI::error('데모 모드(demo.enabled)에서만 실행할 수 있습니다.');

            return EXIT_CONFIG;
        }

        $sanitizer = new DemoSanitizer(Database::connect());
        $emptied   = $sanitizer->run();
        $missing   = $sanitizer->missingReferenceData();
        if ($missing !== []) {
            CLI::error('기본 데이터가 없습니다: ' . implode(', ', $missing));

            return EXIT_DATABASE;
        }
        CLI::write('정리 완료. 비운 테이블 ' . count($emptied) . '개', 'green');

        return EXIT_SUCCESS;
    }
}
