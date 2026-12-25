<?php

declare(strict_types=1);

namespace App\Database\Seeds;

use CodeIgniter\Database\Seeder;
use Config\Demo;
use RuntimeException;
use Throwable;

/**
 * 데모 컨테이너의 빈 DB 에 데모 계정과 메뉴별 예시 데이터를 넣는다. 다시 돌려도 안전하다.
 *
 * 계정은 로그인할 수 없는 상태로 만들고, 아이디와 비밀번호는 개방할 때 `demo:account issue` 가 발급한다.
 */
class DemoSeeder extends Seeder
{
    /**
     * 켜 둘 결제수단은 무통장입금뿐이다. 나머지는 키가 없어 고르면 실패한다
     */
    private const array PG_PROVIDERS = ['toss', 'inicis', 'nicepay', 'kakaopay', 'naverpay', 'payco'];

    /**
     * 데모에는 스케줄러가 없으므로 관리자 화면에도 꺼진 것으로 보이게 한다
     */
    private const array SCHEDULES = [
        'orders_expire', 'grades_upgrade', 'coupons_birthday', 'stats_purge_logs', 'ai_work', 'users_purge_withdrawn',
    ];

    public function run(): void
    {
        if (! config(Demo::class)->enabled) {
            throw new RuntimeException('데모 모드(demo.enabled)에서만 실행할 수 있습니다.');
        }

        $this->setSilent(true);
        $this->db->transException(true)->transStart();

        $this->createAccounts();

        // 예시는 한 번만 넣는다. 데모에서 고친 내용을 다시 열 때 덮어쓰지 않는다
        if ($this->db->table('products')->countAllResults() === 0) {
            $this->applySettings();
            $this->callQuietly(ProductSeeder::class);
            $this->callQuietly(SupplierSeeder::class);
            $this->callQuietly(PostSeeder::class);
            $this->callQuietly(InquirySeeder::class);
            $this->callQuietly(ProductQnaSeeder::class);
            $this->callQuietly(DemoCatalogSeeder::class);
            $this->callQuietly(DemoOrderSeeder::class);
            $this->callQuietly(DemoVisitSeeder::class);
        }

        $this->db->transComplete();
        cache()->clean(); // 설정·메뉴·배너는 파일 캐시로 읽는다
    }

    /**
     * 기존 샘플 시더의 안내 출력은 버리고, 실패는 원인을 남겨 알린다.
     *
     * @param class-string<Seeder> $seeder
     */
    private function callQuietly(string $seeder): void
    {
        ob_start();

        try {
            $this->call($seeder);
        } catch (Throwable $e) {
            throw new RuntimeException("예시 데이터를 넣지 못했습니다: {$seeder}", 0, $e);
        } finally {
            ob_end_clean();
        }
    }

    private function createAccounts(): void
    {
        $now = date('Y-m-d H:i:s');

        foreach (Demo::ACCOUNTS as $username => $profile) {
            if ($this->db->table('users')->where('username', $username)->countAllResults() > 0) {
                continue;
            }
            $this->db->table('users')->insert([
                'username'      => $username,
                'email'         => 'demo-' . bin2hex(random_bytes(5)) . '@demo.invalid',
                'password'      => password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT),
                'nickname'      => $username,
                'phone'         => '010-0000-0000',
                'role'          => $profile['role'],
                'grade'         => $profile['role'] === 'member' ? 'silver' : 'bronze',
                'is_active'     => 0,
                'created_at'    => $now,
                'updated_at'    => $now,
            ]);
        }
    }

    private function applySettings(): void
    {
        $values = [
            'site_name'                => 'AICopia 데모',
            'site_desc'                => '예시 데이터로 채운 데모 쇼핑몰',
            'bank_name'                => '데모은행(입금 불가)',
            'bank_account'             => '000-0000-0000-00',
            'bank_holder'              => '데모 예금주',
            'pg_enabled_bank_transfer' => '1',
        ];

        foreach (self::PG_PROVIDERS as $provider) {
            $values["pg_enabled_{$provider}"] = '0';
        }

        foreach (self::SCHEDULES as $job) {
            $values["schedule_{$job}_enabled"] = '0';
        }

        foreach ($values as $key => $value) {
            $exists = $this->db->table('settings')->where('key', $key)->countAllResults() > 0;
            if ($exists) {
                $this->db->table('settings')->where('key', $key)->update(['value' => $value]);
            } else {
                $this->db->table('settings')->insert(['group' => 'pg', 'key' => $key, 'value' => $value, 'label' => $key]);
            }
        }
    }
}
