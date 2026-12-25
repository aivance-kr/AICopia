<?php

declare(strict_types=1);

namespace App\Libraries;

use CodeIgniter\Database\BaseConnection;
use Config\Demo;

/**
 * 데모 DB 에 DemoSeeder 가 넣은 예시만 남기는 안전장치. 빈 DB 로 시작하므로 보통은 지울 것이 없다.
 * 새 테이블이 생겨도 새지 않도록, 남길 테이블만 적고 나머지는 모두 비운다.
 *
 * 주문·문의 같은 행에는 예시인지 가릴 표시가 없다. 예시가 아닌 회원이 한 명이라도 있으면 다른 DB 의
 * 데이터가 섞인 것으로 보고 전부 비운다. 그러면 기본 데이터 확인에서 걸려 데모가 만들어지지 않는다.
 */
final class DemoSanitizer
{
    /**
     * 마이그레이션과 DemoSeeder 가 채우는 테이블. 하나라도 비어 있으면 빈 화면으로 열린다
     */
    private const array SAMPLE_TABLES = [
        'access_log_summaries', 'access_logs', 'banners', 'boards', 'categories', 'coupons', 'inquiries', 'media', 'menus',
        'order_items', 'order_status_logs', 'orders', 'pages', 'payments', 'point_logs', 'posts',
        'product_categories', 'product_images', 'product_qnas', 'product_reviews', 'products',
        'promotion_products', 'promotions', 'settings', 'shipping_addresses', 'stock_logs', 'suppliers',
        'user_coupons', 'users', 'wishlists',
    ];

    /**
     * DemoSeeder 가 만드는 예시 회원의 이메일 도메인
     */
    public const string SAMPLE_DOMAIN = '@aicopia.test';

    /**
     * @param BaseConnection<object, object> $db
     */
    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * @return list<string> 비운 테이블
     */
    public function run(): array
    {
        $emptied = [];
        $keep    = $this->hasForeignUsers() ? [] : self::SAMPLE_TABLES;
        $this->db->disableForeignKeyChecks();

        try {
            foreach ($this->db->listTables() as $table) {
                $name = substr((string) $table, strlen($this->db->getPrefix()));
                if ($name !== 'migrations' && ! in_array($name, $keep, true)) {
                    $this->db->table($name)->truncate();
                    $emptied[] = $name;
                }
            }
        } finally {
            $this->db->enableForeignKeyChecks();
        }

        return $emptied;
    }

    /**
     * 시더가 조용히 실패하면 빈 화면으로 열리므로 예시와 데모 계정이 있는지 확인한다.
     *
     * @return list<string> 비어 있는 항목
     */
    public function missingReferenceData(): array
    {
        $missing = array_values(array_filter(
            self::SAMPLE_TABLES,
            fn (string $table): bool => ! $this->db->tableExists($table)
                || $this->db->table($table)->countAllResults() === 0,
        ));

        foreach (array_keys(Demo::ACCOUNTS) as $username) {
            if ($this->db->table('users')->where('username', $username)->countAllResults() === 0) {
                $missing[] = "users({$username})";
            }
        }

        return $missing;
    }

    private function hasForeignUsers(): bool
    {
        return $this->db->table('users')
            ->whereNotIn('username', array_keys(Demo::ACCOUNTS))
            ->notLike('email', self::SAMPLE_DOMAIN, 'before')
            ->countAllResults() > 0;
    }
}
