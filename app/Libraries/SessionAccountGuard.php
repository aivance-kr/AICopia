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
    private const array LOGIN_KEYS = ['user_id', 'user_nickname', 'user_role', 'user_grade', 'must_change_password', self::STAMP_KEY];

    /** 로그인 당시 비밀번호의 표식. 비밀번호가 바뀌면 달라져 다른 기기의 세션이 끊긴다. */
    private const string STAMP_KEY = 'auth_stamp';

    /**
     * 로그인 세션을 시작한다.
     *
     * 로그인 전에 쓰던 세션 ID 를 이어 쓰면, 그 ID 를 미리 알던 사람도 함께 로그인된다.
     *
     * @param array<string, mixed> $user
     */
    public static function start(array $user, bool $mustChangePassword = false): void
    {
        session()->regenerate(true);
        session()->set([
            'user_id'       => $user['id'],
            'user_nickname' => $user['nickname'],
            'user_role'     => $user['role'],
            'user_grade'    => $user['grade'] ?? 'bronze',
            // 초기 비밀번호 사용 계정은 변경 전까지 다른 화면으로 나가지 못한다 (이슈 #119)
            'must_change_password' => $mustChangePassword,
            self::STAMP_KEY        => self::stamp($user['password'] ?? null),
        ]);
    }

    /** 비밀번호를 바꾼 본인의 세션은 유지하고 나머지만 끊기게 한다. */
    public static function passwordChanged(string $passwordHash): void
    {
        session()->regenerate(true);
        session()->set(self::STAMP_KEY, self::stamp($passwordHash));
        session()->remove('must_change_password');
    }

    private static function stamp(mixed $passwordHash): string
    {
        return hash('sha256', (string) $passwordHash);
    }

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
            ->select('role, is_active, withdrawn_at, password')
            ->where('id', $userId)
            ->get()->getRowArray();

        $stamp = $user === null ? '' : self::stamp($user['password']);

        $error = match (true) {
            $user === null                 => '로그인이 필요합니다.',
            ! empty($user['withdrawn_at']) => '탈퇴한 계정입니다.',
            (int) $user['is_active'] !== 1 => '이용할 수 없는 계정입니다.',
            // 표식이 없는 세션은 이 확인이 생기기 전에 로그인한 것이라 아래에서 표식을 붙인다.
            $session->has(self::STAMP_KEY) && $session->get(self::STAMP_KEY) !== $stamp => '비밀번호가 변경되었습니다. 다시 로그인해주세요.',
            default => null,
        };

        if ($user === null || $error !== null) {
            // destroy() 는 같은 요청에서 이어 쓰는 안내 문구까지 버리므로 로그인 값만 지운다.
            $session->remove(self::LOGIN_KEYS);
            $session->regenerate(true);

            return $error;
        }

        if (! $session->has(self::STAMP_KEY)) {
            $session->set(self::STAMP_KEY, $stamp);
        }

        if ($session->get('user_role') !== $user['role']) {
            $session->set('user_role', $user['role']);
        }

        return null;
    }
}
