<?php

declare(strict_types=1);

namespace App\Database\Seeds;

use App\Libraries\DemoSanitizer;
use CodeIgniter\Database\Seeder;
use RuntimeException;

/**
 * 데모 상품 화면을 채운다 — 상품 이미지, 배너, 기획전, 쿠폰, 예시 회원. DemoSeeder 만 부른다.
 */
class DemoCatalogSeeder extends Seeder
{
    private const string IMAGE_DIR = 'uploads/media/demo';

    /**
     * 상품 slug => [바탕색, 옷 색, 모양]
     */
    private const array IMAGES = [
        'classic-white-tshirt'  => [[214, 226, 236], [255, 255, 255], 'top'],
        'slim-black-jeans'      => [[226, 222, 214], [44, 46, 52], 'pants'],
        'oversized-hood-zipup'  => [[232, 224, 210], [110, 122, 104], 'top'],
        'linen-wide-pants'      => [[206, 218, 210], [226, 208, 178], 'pants'],
        'stripe-collar-shirt'   => [[236, 230, 222], [92, 124, 168], 'top'],
        'cashmere-knit-sweater' => [[222, 214, 224], [170, 92, 84], 'top'],
        'denim-mini-skirt'      => [[238, 226, 220], [86, 112, 150], 'skirt'],
        'wool-long-coat'        => [[212, 214, 218], [150, 116, 84], 'coat'],
    ];

    private const array MEMBERS = ['김하늘', '이도윤', '박서윤', '최지호', '정유나'];

    private string $now;

    public function run(): void
    {
        $this->now = date('Y-m-d H:i:s');
        $this->members();
        $this->products();
        $this->marketing();

        // 샘플 공급사의 이메일은 실제로 있을 수 있는 도메인이라 예시 도메인으로 바꾼다
        foreach ($this->db->table('suppliers')->select('id')->get()->getResultArray() as $row) {
            $this->db->table('suppliers')->where('id', $row['id'])->update(['email' => "supplier{$row['id']}@example.com"]);
        }
    }

    private function members(): void
    {
        foreach (self::MEMBERS as $i => $name) {
            $joined = date('Y-m-d H:i:s', strtotime('-' . (90 - $i * 12) . ' days'));
            $this->db->table('users')->insert([
                'username' => $name, 'nickname' => $name, 'email' => 'member' . ($i + 1) . DemoSanitizer::SAMPLE_DOMAIN,
                'password' => password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT),
                'phone'    => '010-0000-000' . ($i + 1), 'role' => 'member', 'grade' => ['bronze', 'silver', 'gold'][$i % 3],
                'is_active' => 0, 'created_at' => $joined, 'updated_at' => $joined,
            ]);
        }
    }

    private function products(): void
    {
        $products = $this->db->table('products')->select('id, slug, name, price')->orderBy('id')->get()->getResultArray();

        foreach ($products as $i => $product) {
            [$background, $color, $shape] = self::IMAGES[$product['slug']];
            $path = $this->draw($product['slug'], 800, 800, $background, [[400, 400, $color, $shape]]);
            $this->db->table('product_images')->insert([
                'product_id' => $product['id'], 'media_id' => $this->media($path, $product['name']),
                'is_primary' => 1, 'sort_order' => 0, 'created_at' => $this->now,
            ]);
            $this->db->table('products')->where('id', $product['id'])->update([
                'is_featured' => $i % 2 === 0 ? 1 : 0,
                'cost_price'  => (int) ($product['price'] * 0.55),
                'supplier_id' => $this->db->table('suppliers')->select('id')->orderBy('id')->get(1, $i % 6)->getRow('id'),
                'created_at'  => date('Y-m-d H:i:s', strtotime('-' . (60 - $i) . ' days')),
            ]);
        }
    }

    private function marketing(): void
    {
        $banner = $this->draw('banner', 1200, 360, [222, 226, 220], [
            [280, 190, [110, 122, 104], 'top'], [600, 190, [44, 46, 52], 'pants'], [920, 190, [150, 116, 84], 'coat'],
        ], 0.42);
        $this->media($banner, '메인 배너');
        $this->db->table('banners')->insert([
            'image_path' => $banner, 'link_url' => '/promotions', 'link_target' => '_self', 'position' => 'main_top',
            'priority' => 1, 'is_active' => 1, 'created_at' => $this->now, 'updated_at' => $this->now,
        ]);

        $this->db->table('promotions')->insert([
            'title' => '간절기 기획전', 'slug' => 'season-sale', 'description' => '간절기에 입기 좋은 상품을 모았습니다.',
            'banner_image' => $banner, 'start_date' => date('Y-m-d', strtotime('-7 days')),
            'end_date' => date('Y-m-d', strtotime('+1 year')), 'is_active' => 1, 'sort_order' => 1,
            'created_at' => $this->now, 'updated_at' => $this->now,
        ]);
        $promotionId = $this->db->insertID();

        foreach ($this->db->table('products')->select('id')->orderBy('id')->get(4)->getResultArray() as $i => $row) {
            $this->db->table('promotion_products')->insert(['promotion_id' => $promotionId, 'product_id' => $row['id'], 'sort_order' => $i]);
        }

        foreach ([['WELCOME3000', '첫 구매 3,000원 할인', 'fixed', 3000, 30000], ['DEMO10', '10% 할인', 'percent', 10, 50000], ['FREESHIP', '무료배송', 'free_shipping', 0, 0]] as [$code, $name, $type, $value, $minimum]) {
            $this->db->table('coupons')->insert([
                'code' => $code, 'name' => $name, 'type' => $type, 'discount_value' => $value, 'min_order_amount' => $minimum,
                'max_discount_amount' => $type === 'percent' ? 10000 : 0, 'total_qty' => 100, 'per_user_limit' => 1,
                'starts_at' => date('Y-m-d H:i:s', strtotime('-60 days')), 'expires_at' => date('Y-m-d H:i:s', strtotime('+1 year')),
                'is_active' => 1, 'created_at' => $this->now, 'updated_at' => $this->now,
            ]);
        }
        $this->db->table('menus')->insertBatch([
            ['title' => '쇼핑', 'url' => '/shop', 'sort_order' => 6, 'is_active' => 1],
            ['title' => '기획전', 'url' => '/promotions', 'sort_order' => 7, 'is_active' => 1],
        ]);
    }

    private function media(string $path, string $alt): int
    {
        $this->db->table('media')->insert([
            'original_name' => basename($path), 'stored_name' => basename($path), 'file_path' => $path,
            'file_size' => (int) filesize(FCPATH . $path), 'mime_type' => 'image/png', 'alt' => $alt, 'created_at' => $this->now,
        ]);

        return (int) $this->db->insertID();
    }

    /**
     * 저작권 걱정이 없는 단순한 옷 그림을 그린다.
     *
     * @param array{int, int, int}                                    $background
     * @param list<array{int, int, array{int, int, int}, string}> $items      [중심 x, 중심 y, 색, 모양]
     */
    private function draw(string $name, int $width, int $height, array $background, array $items, float $scale = 1.0): string
    {
        $shapes = [
            'top'   => [-90, -210, -40, -180, 40, -180, 90, -210, 240, -90, 170, 0, 130, -40, 130, 220, -130, 220, -130, -40, -170, 0, -240, -90],
            'pants' => [-120, -240, 120, -240, 160, 250, 40, 250, 0, -90, -40, 250, -160, 250],
            'skirt' => [-110, -150, 110, -150, 200, 160, -200, 160],
            'coat'  => [-80, -270, 0, -200, 80, -270, 210, -170, 230, 90, 160, 90, 140, -60, 170, 280, -170, 280, -140, -60, -160, 90, -230, 90, -210, -170],
        ];
        $image = imagecreatetruecolor($width, $height);
        imageantialias($image, true);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, ...$background));

        foreach ($items as [$x, $y, $color, $shape]) {
            $points = [];

            foreach ($shapes[$shape] as $i => $offset) {
                $points[] = ($i % 2 === 0 ? $x : $y) + (int) ($offset * $scale);
            }
            imagefilledpolygon($image, $points, (int) imagecolorallocate($image, ...$color));
        }

        $path = self::IMAGE_DIR . "/{$name}.png";
        if (! is_dir(FCPATH . self::IMAGE_DIR) && ! mkdir(FCPATH . self::IMAGE_DIR, 0755, true)) {
            throw new RuntimeException('예시 이미지 폴더를 만들지 못했습니다.');
        }
        if (! imagepng($image, FCPATH . $path)) {
            throw new RuntimeException("예시 이미지를 저장하지 못했습니다: {$path}");
        }

        return $path;
    }
}
