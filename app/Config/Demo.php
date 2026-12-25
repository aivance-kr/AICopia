<?php

declare(strict_types=1);

namespace Config;

use CodeIgniter\Config\BaseConfig;

/**
 * 닫힌 테스트 사이트를 컨테이너로 잠깐 여는 데모 모드. env `demo.enabled` 로만 켠다.
 */
class Demo extends BaseConfig
{
    /**
     * 데모 계정 행을 가리키는 username. 개방할 때마다 이메일(로그인 아이디)과 비밀번호는 바꾸지만
     * 예시 주문·후기가 회원 번호에 묶여 있어 행은 그대로 둔다.
     */
    public const array ACCOUNTS = [
        '데모 관리자' => ['label' => '관리자', 'role' => 'admin', 'login' => 'auth/login'],
        '데모 회원'  => ['label' => '회원', 'role' => 'member', 'login' => 'auth/login'],
    ];

    public bool $enabled = false;
}
