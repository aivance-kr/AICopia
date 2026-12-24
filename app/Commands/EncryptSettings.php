<?php

declare(strict_types=1);

namespace App\Commands;

use App\Libraries\SettingCipher;
use App\Models\SettingModel;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/** 평문으로 저장돼 있던 API 키·비밀번호를 암호화한다. 여러 번 실행해도 안전하다. */
class EncryptSettings extends BaseCommand
{
    protected $group       = 'Settings';
    protected $name        = 'settings:encrypt';
    protected $description = '설정에 평문으로 저장된 API 키·비밀번호를 암호화합니다.';
    protected $usage       = 'settings:encrypt';

    public function run(array $params)
    {
        if (! SettingCipher::isAvailable()) {
            CLI::error('.env 에 encryption.key 가 없습니다. 먼저 php spark key:generate 를 실행하세요.');

            return EXIT_CONFIG;
        }

        CLI::write('암호화한 설정: ' . new SettingModel()->encryptStoredSecrets() . '개', 'green');

        return EXIT_SUCCESS;
    }
}
