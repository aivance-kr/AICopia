<?php

declare(strict_types=1);

namespace App\Database\Seeds;

use CodeIgniter\Database\Seeder;

/**
 * 데모 주문·결제·재고·포인트·후기를 앞뒤가 맞게 넣는다. DemoSeeder 만 부른다.
 */
class DemoOrderSeeder extends Seeder
{
    /**
     * 결제 확인 이후 상태. 이때 재고가 빠진다
     */
    private const array PATHS = [
        'awaiting_payment'   => [],
        'paid'               => ['paid'],
        'preparing'          => ['paid', 'preparing'],
        'shipped'            => ['paid', 'preparing', 'shipped'],
        'delivered'          => ['paid', 'preparing', 'shipped', 'delivered'],
        'return_requested'   => ['paid', 'preparing', 'shipped', 'delivered', 'return_requested'],
        'exchange_requested' => ['paid', 'preparing', 'shipped', 'delivered', 'exchange_requested'],
    ];

    /**
     * [며칠 전, 회원 순번(0 이 데모 회원), 상태, [상품 순번 => 수량]]. 오래된 주문부터 적는다
     */
    private const array ORDERS = [
        [54, 1, 'delivered', [0 => 2]], [48, 2, 'delivered', [2 => 1]], [43, 0, 'delivered', [0 => 1, 1 => 1]],
        [37, 3, 'delivered', [3 => 1, 0 => 1]], [31, 4, 'delivered', [7 => 1]], [26, 5, 'delivered', [6 => 2]],
        [21, 1, 'delivered', [5 => 1]], [17, 0, 'delivered', [2 => 1]], [13, 2, 'delivered', [1 => 1, 3 => 1]],
        [9, 3, 'return_requested', [6 => 1]], [8, 0, 'exchange_requested', [3 => 1]], [5, 4, 'shipped', [0 => 3]],
        [4, 0, 'shipped', [5 => 1]], [2, 5, 'preparing', [2 => 1]], [1, 1, 'paid', [1 => 1]],
        [1, 0, 'awaiting_payment', [7 => 1]], [0, 2, 'awaiting_payment', [0 => 1]],
    ];

    private const array REVIEWS = [
        '핏이 좋고 원단이 부드럽습니다. 배송도 빨랐어요.', '색감이 사진과 같아서 마음에 듭니다.', '편하게 입기 좋습니다. 다음에도 구매할게요.',
        '사이즈가 조금 크게 나왔지만 만족합니다.', '마감이 깔끔하고 따뜻합니다.', '가격에 비해 품질이 좋습니다.',
    ];

    /**
     * @var list<array<string, mixed>>
     */
    private array $products = [];

    /**
     * @var list<int>
     */
    private array $memberIds = [];

    /**
     * @var array<int, int> 상품 순번 => 현재 재고
     */
    private array $stock = [];

    public function run(): void
    {
        $this->memberIds = array_map(intval(...), array_column(
            $this->db->table('users')->select('id')->where('role', 'member')->orderBy('id')->get()->getResultArray(),
            'id',
        ));
        $this->products = $this->db->table('products')
            ->select('id, name, price, discount_price, cost_price, stock')->orderBy('id')->get()->getResultArray();

        foreach ($this->products as $i => $product) {
            $this->stock[$i] = (int) $product['stock'];
            if ($this->stock[$i] > 0) {
                $this->stockLog($i, 'in', $this->stock[$i], 0, '초기 입고', date('Y-m-d H:i:s', strtotime('-58 days')));
            }
        }

        foreach (self::ORDERS as $n => [$days, $member, $status, $items]) {
            $this->order($n, $days, $this->memberIds[$member], $status, $items);
        }

        foreach ($this->stock as $i => $left) {
            $this->db->table('products')->where('id', $this->products[$i]['id'])->update(['stock' => $left]);
        }
        $this->demoMember($this->memberIds[0]);
    }

    /**
     * @param array<int, int> $items 상품 순번 => 수량
     */
    private function order(int $n, int $days, int $userId, string $status, array $items): void
    {
        $createdAt = $days === 0 ? date('Y-m-d H:i:s', strtotime('-20 minutes')) : date('Y-m-d H:i:s', strtotime("-{$days} days") - 3600);
        $total     = 0;

        foreach ($items as $i => $qty) {
            $total += $this->price($i) * $qty;
        }
        $fee     = $total >= 50000 ? 0 : 3000;
        $user    = $this->db->table('users')->select('nickname, phone')->where('id', $userId)->get()->getRowArray();
        $path    = self::PATHS[$status];
        $times   = $this->times($createdAt, $path);
        $shipped = isset($times['shipped']);
        $point   = isset($times['delivered']) ? (int) floor($total * 0.01) : 0;

        $this->db->table('orders')->insert([
            'user_id' => $userId, 'order_number' => 'ORD-' . substr(str_replace('-', '', $createdAt), 0, 8) . '-' . (10001 + $n),
            'status'  => $status, 'total_product_price' => $total, 'shipping_fee' => $fee,
            'total_amount' => $total + $fee, 'payable_amount' => $total + $fee, 'point_earned_amount' => $point,
            'receiver_name' => $user['nickname'] ?? '', 'receiver_phone' => $user['phone'] ?? '', 'zipcode' => '00000',
            'address1' => '서울특별시 데모구 예시로 ' . ($n + 1), 'address2' => ($n + 1) . '01호', 'delivery_memo' => '문 앞에 놓아 주세요.',
            'tracking_company' => $shipped ? 'CJ대한통운' : null, 'tracking_number' => $shipped ? '00000000' . (1001 + $n) : null,
            'paid_at' => $times['paid'] ?? null, 'delivered_at' => $times['delivered'] ?? null,
            'return_reason'   => $status === 'return_requested' ? '단순 변심' : null, 'return_reason_code' => $status === 'return_requested' ? 'simple_change' : null,
            'exchange_reason' => $status === 'exchange_requested' ? '사이즈/색상 오선택' : null, 'exchange_reason_code' => $status === 'exchange_requested' ? 'wrong_size' : null,
            'created_at' => $createdAt, 'updated_at' => $times === [] ? $createdAt : end($times),
        ]);
        $orderId = (int) $this->db->insertID();

        foreach ($items as $i => $qty) {
            $this->db->table('order_items')->insert([
                'order_id' => $orderId, 'product_id' => $this->products[$i]['id'], 'product_name' => $this->products[$i]['name'],
                'product_price' => $this->price($i), 'cost_price' => $this->products[$i]['cost_price'], 'qty' => $qty,
                'subtotal' => $this->price($i) * $qty, 'created_at' => $createdAt,
            ]);
            if (isset($times['paid'])) {
                $before          = $this->stock[$i];
                $this->stock[$i] = $before - $qty;
                $this->stockLog($i, 'order', -$qty, $before, "주문 #{$orderId}", $times['paid']);
            }
            if ($status === 'delivered') {
                $this->db->table('product_reviews')->insert([
                    'product_id' => $this->products[$i]['id'], 'order_id' => $orderId, 'user_id' => $userId,
                    'content' => self::REVIEWS[($n + $i) % count(self::REVIEWS)], 'rating' => 5 - ($n + $i) % 3 % 2,
                    'created_at' => $times['delivered'], 'updated_at' => $times['delivered'],
                ]);
            }
        }

        $this->db->table('payments')->insert([
            'order_id' => $orderId, 'pg_provider' => 'bank_transfer', 'method' => '무통장입금', 'amount' => $total + $fee,
            'status' => isset($times['paid']) ? 'paid' : 'pending', 'paid_at' => $times['paid'] ?? null,
            'created_at' => $createdAt, 'updated_at' => $times['paid'] ?? $createdAt,
        ]);
        $this->history($orderId, $userId, $times, $point);
    }

    /**
     * @param array<string, string> $times 상태 => 바뀐 시각
     */
    private function history(int $orderId, int $userId, array $times, int $point): void
    {
        $from = 'awaiting_payment';

        foreach ($times as $to => $at) {
            $byMember = str_ends_with($to, '_requested');
            $this->db->table('order_status_logs')->insert([
                'order_id' => $orderId, 'from_status' => $from, 'to_status' => $to, 'created_at' => $at,
                'actor_type' => $byMember ? 'member' : 'admin', 'actor_name' => $byMember ? '회원' : '데모 관리자',
            ]);
            $from = $to;
        }
        if ($point > 0) {
            $this->db->table('point_logs')->insert([
                'user_id' => $userId, 'type' => 'earn', 'amount' => $point, 'order_id' => $orderId,
                'note' => '배송 완료 포인트 적립', 'created_at' => $times['delivered'],
            ]);
            $this->db->table('users')->where('id', $userId)->set('point_balance', "point_balance + {$point}", false)->update();
        }
    }

    /**
     * @param list<string> $path
     *
     * @return array<string, string>
     */
    private function times(string $createdAt, array $path): array
    {
        $hours = ['paid' => 2, 'preparing' => 20, 'shipped' => 26, 'delivered' => 72, 'return_requested' => 96, 'exchange_requested' => 96];
        $times = [];

        foreach ($path as $status) {
            $times[$status] = date('Y-m-d H:i:s', strtotime($createdAt) + $hours[$status] * 3600);
        }

        return $times;
    }

    private function demoMember(int $userId): void
    {
        $now = date('Y-m-d H:i:s');
        $this->db->table('shipping_addresses')->insert([
            'user_id' => $userId, 'receiver_name' => '데모 회원', 'receiver_phone' => '010-0000-0000', 'zipcode' => '00000',
            'address1' => '서울특별시 데모구 예시로 1', 'address2' => '101호', 'is_default' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);

        foreach ($this->db->table('coupons')->select('id')->get()->getResultArray() as $coupon) {
            $this->db->table('user_coupons')->insert([
                'user_id' => $userId, 'coupon_id' => $coupon['id'], 'source' => 'admin', 'status' => 'issued',
                'issued_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        foreach ([1, 5, 7] as $i) {
            $this->db->table('wishlists')->insert(['user_id' => $userId, 'product_id' => $this->products[$i]['id'], 'created_at' => $now]);
        }
    }

    private function price(int $i): int
    {
        return (int) ($this->products[$i]['discount_price'] ?? $this->products[$i]['price']);
    }

    private function stockLog(int $i, string $type, int $quantity, int $before, string $note, string $at): void
    {
        $this->db->table('stock_logs')->insert([
            'product_id' => $this->products[$i]['id'], 'type' => $type, 'quantity' => $quantity, 'stock_before' => $before,
            'stock_after' => $before + $quantity, 'note' => $note, 'created_at' => $at,
        ]);
    }
}
