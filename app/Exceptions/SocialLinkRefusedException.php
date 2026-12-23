<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * 소셜 계정의 이메일이 관리자 계정과 같을 때 발생한다.
 *
 * 관리자 계정은 이메일이 검증됐더라도 소셜 로그인만으로 연동하지 않는다.
 */
class SocialLinkRefusedException extends \RuntimeException
{
    public function __construct(string $provider, int $userId)
    {
        parent::__construct("소셜 계정({$provider})을 관리자 계정(#{$userId})에 자동 연동하지 않았습니다.");
    }
}
