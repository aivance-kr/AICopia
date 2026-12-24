<?php

declare(strict_types=1);

namespace App\Libraries;

/**
 * 로그인 세션을 현재 계정 상태와 맞춘다.
 *
 * 세션에는 로그인 시점의 역할이 저장된다. 그대로 믿으면 관리자 권한을 회수하거나
 * 계정을 비활성화해도 이미 로그인한 세션은 만료될 때까지 이전 권한을 유지한다.
 */
final class SessionAccountGuard
{
    /** 로그인할 때 세션에 저장하는 값 */
    private const array LOGIN_KEYS = ['user_id', 'user_nickname', 'user_role', 'user_grade', 'must_change_password'];

    /**
     * 세션의 계정을 확인하고 역할을 최신 값으로 맞춘다.
     *
     * @return string|null 더 이상 쓸 수 없는 계정이면 안내 문구(세션은 로그아웃됨), 정상·비로그인이면 null
     */
    public function refresh(): ?string
    {
        $session = session();
        $userId  = (int) $session->get('user_id');
        if ($userId <= 0) {
            return null;
        }

        // PK 단건 조회라 요청마다 실행해도 부하가 작다.
        $user = db_connect()->table('users')
            ->select('role, is_active, withdrawn_at')
            ->where('id', $userId)
            ->get()->getRowArray();

        $error = match (true) {
            $user === null                 => '로그인이 필요합니다.',
            ! empty($user['withdrawn_at']) => '탈퇴한 계정입니다.',
            (int) $user['is_active'] !== 1 => '이용할 수 없는 계정입니다.',
            default                        => null,
        };

        if ($user === null || $error !== null) {
            // destroy() 는 같은 요청에서 이어 쓰는 안내 문구까지 버리므로 로그인 값만 지운다.
            $session->remove(self::LOGIN_KEYS);
            $session->regenerate(true);

            return $error;
        }

        if ($session->get('user_role') !== $user['role']) {
            $session->set('user_role', $user['role']);
        }

        return null;
    }
}
