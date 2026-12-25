<?php

declare(strict_types=1);

namespace App\Database\Seeds;

use CodeIgniter\Database\Seeder;

/**
 * 데모 방문 통계를 채운다. 최근 30일은 접속 로그, 그 이전은 일별 집계로 넣는다. DemoSeeder 만 부른다.
 */
class DemoVisitSeeder extends Seeder
{
    private const array PAGES = ['/' => 14, '/shop' => 10, '/shop/classic-white-tshirt' => 6, '/board/notice' => 3];

    public function run(): void
    {
        $logs      = [];
        $summaries = [];

        for ($day = 60; $day >= 0; $day--) {
            $date = date('Y-m-d', strtotime("-{$day} days"));

            foreach (self::PAGES as $page => $base) {
                $views = $base + ($day * 7 + strlen($page)) % 6;
                if ($day > 30) {
                    $summaries[] = ['log_date' => $date, 'page' => $page, 'pv' => $views, 'uv' => (int) ceil($views * 0.6)];

                    continue;
                }

                for ($i = 0; $i < $views; $i++) {
                    $at = strtotime($date . ' 09:00:00') + ($i * 2711) % 43200;
                    if ($at > time()) {
                        continue;
                    }
                    // 문서용으로 예약된 주소 대역(RFC 5737)이라 실제 방문자의 주소가 아니다
                    $logs[] = [
                        'ip' => '192.0.2.' . (1 + ($i * 3 + $day) % 200), 'page' => $page, 'url' => $page,
                        'user_agent' => 'Mozilla/5.0 (demo)', 'created_at' => date('Y-m-d H:i:s', $at),
                    ];
                }
            }
        }

        $this->db->table('access_log_summaries')->insertBatch($summaries);
        $this->db->table('access_logs')->insertBatch($logs, null, 200);
    }
}
