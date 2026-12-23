<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * 저장소에 공개돼 있던 기본 관리자 비밀번호를 아직 쓰는 관리자 계정의 비밀번호를 무효화한다.
 * 글·로그가 계정을 참조하므로 계정은 남긴다. 복구: `php spark admin:create <이메일> --reset`
 */
class InvalidateDefaultAdminPassword extends Migration
{
    // 과거 시드 값. 이미 공개된 값이라 비교용으로만 남긴다
    private const LEAKED_PASSWORD = 'admin1234!';

    public function up(): void
    {
        $users  = $this->db->table('users');
        $admins = $users->select('id, password')->where('role', 'admin')->get()->getResultArray();

        foreach ($admins as $admin) {
            if (! password_verify(self::LEAKED_PASSWORD, (string) $admin['password'])) {
                continue;
            }

            $users->where('id', $admin['id'])->update([
                // 침입자가 연결해 둔 소셜 계정도 함께 끊는다
                'social_provider' => null,
                'social_id' => null,
                'social_token' => null,
                'password'   => password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
        }
    }

    public function down(): void
    {
        // 공개된 비밀번호를 되살리지 않는다
    }
}
