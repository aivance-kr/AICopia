<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\OrderModel;
use App\Models\ProductReviewModel;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * 결제 후 취소한 주문의 환불 추적과, 동시 요청에서 포인트·재고가 한 번만
 * 처리되는지 검증한다.
 *
 * @internal
 */
final class OrderCancelRefundRaceTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    private const int POINT_USED   = 5000;
    private const int POINT_EARNED = 300;

    protected $DBGroup = 'tests';
    protected $migrate = false;
    protected $refresh = false;

    private OrderModel $model;

    /** @var array<string, list<int>> */
    private array $cleanup = ['orders' => [], 'products' => [], 'users' => []];

    protected function setUp(): void
    {
        parent::setUp();
        $this->model = new OrderModel();
    }

    protected function tearDown(): void
    {
        $db = db_connect();
        if ($this->cleanup['orders'] !== []) {
            foreach (['order_status_logs', 'point_logs', 'payments', 'order_items', 'product_reviews'] as $table) {
                $db->table($table)->whereIn('order_id', $this->cleanup['orders'])->delete();
            }
        }
        if ($this->cleanup['users'] !== []) {
            $db->table('point_logs')->whereIn('user_id', $this->cleanup['users'])->delete();
        }
        foreach ($this->cleanup as $table => $ids) {
            if ($ids !== []) {
                $db->table($table)->whereIn('id', $ids)->delete();
            }
        }
        parent::tearDown();
    }

    /** @return array{order_id: int, user_id: int, product_id: int} */
    private function createOrder(string $status, ?string $pgProvider = 'toss', ?string $pgTid = null): array
    {
        $db  = db_connect();
        $uid = uniqid();
        $now = date('Y-m-d H:i:s');

        $db->table('users')->insert([
            'username' => 'rr' . $uid, 'email' => "rr{$uid}@example.test", 'password' => 'x',
            'nickname' => 'rr' . $uid, 'role' => 'member', 'is_active' => 1, 'point_balance' => 0,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $userId                   = (int) $db->insertID();
        $this->cleanup['users'][] = $userId;

        $db->table('products')->insert([
            'name' => '취소테스트', 'slug' => 'rr-' . $uid, 'price' => 10000, 'stock' => 5, 'status' => 'on_sale',
            'shipping_type' => 'fixed', 'shipping_fee' => 0, 'free_threshold' => 0,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $productId                   = (int) $db->insertID();
        $this->cleanup['products'][] = $productId;

        $db->table('orders')->insert([
            'user_id' => $userId, 'order_number' => 'RR-' . $uid, 'status' => $status,
            'total_product_price' => 10000, 'shipping_fee' => 0, 'total_amount' => 10000, 'payable_amount' => 5000,
            'point_used_amount' => self::POINT_USED, 'point_earned_amount' => self::POINT_EARNED,
            'coupon_id' => null, 'coupon_discount_amount' => 0,
            'receiver_name' => '홍길동', 'receiver_phone' => '010-0000-0000', 'zipcode' => '12345',
            'address1' => '서울시 테스트로 1', 'address2' => '',
            // 만료 대상이 되도록 과거로 둔다.
            'created_at' => date('Y-m-d H:i:s', time() - 7200), 'updated_at' => $now,
        ]);
        $orderId                   = (int) $db->insertID();
        $this->cleanup['orders'][] = $orderId;

        $db->table('order_items')->insert([
            'order_id' => $orderId, 'product_id' => $productId, 'product_name' => '취소테스트',
            'product_price' => 10000, 'qty' => 1, 'subtotal' => 10000,
        ]);

        if ($pgProvider !== null) {
            $db->table('payments')->insert([
                'order_id' => $orderId, 'pg_provider' => $pgProvider, 'pg_tid' => $pgTid, 'method' => 'card',
                'amount' => 5000, 'status' => 'paid', 'paid_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        return ['order_id' => $orderId, 'user_id' => $userId, 'product_id' => $productId];
    }

    private function paymentStatus(int $orderId): string
    {
        return (string) db_connect()->table('payments')->where('order_id', $orderId)->get()->getRowArray()['status'];
    }

    private function points(int $userId): int
    {
        return (int) db_connect()->table('users')->where('id', $userId)->get()->getRowArray()['point_balance'];
    }

    /**
     * 다른 접속이 주문 행을 잠근 채 0.5초 뒤 상태를 바꾸고 커밋하게 한다.
     * 그동안 이 테스트의 접속이 같은 주문을 처리하면 동시 요청 상황이 된다.
     */
    private function changeStatusConcurrently(int $orderId, string $status): \mysqli
    {
        $config = config('Database')->tests;
        $other  = new \mysqli($config['hostname'], $config['username'], $config['password'], $config['database'], (int) $config['port']);
        $other->query(
            "UPDATE orders SET status = IF(SLEEP(0.5) = 0, '{$status}', '{$status}') WHERE id = {$orderId}",
            MYSQLI_ASYNC
        );
        usleep(150_000);

        return $other;
    }

    // ── 환불 추적 ─────────────────────────────────────────────────────────────

    /** @return array<string, array{string, string, string|null}> */
    public static function chargedOrderProvider(): array
    {
        return [
            '회원 취소 · PG'       => ['member', 'toss', 'RR-TID'],
            '회원 취소 · 무통장'   => ['member', 'bank_transfer', null],
            '관리자 취소 · PG'     => ['admin', 'toss', 'RR-TID'],
            '관리자 취소 · 무통장' => ['admin', 'bank_transfer', null],
        ];
    }

    #[DataProvider('chargedOrderProvider')]
    public function testCancelledPaidOrderIsListedUntilRefundCompleted(string $actor, string $provider, ?string $tid): void
    {
        $ctx = $this->createOrder('paid', $provider, $tid === null ? null : $tid . uniqid());
        $ok  = $actor === 'member'
            ? $this->model->cancelOrder($ctx['order_id'], $ctx['user_id'])
            : $this->model->adminCancel($ctx['order_id']);

        $this->assertTrue($ok);
        $this->assertSame('paid', $this->paymentStatus($ctx['order_id']));
        $this->assertContains($ctx['order_id'], array_map(intval(...), array_column($this->model->findRefundPending(), 'id')));

        $this->assertTrue($this->model->completeRefundPending($ctx['order_id']));
        $this->assertSame('cancelled', $this->paymentStatus($ctx['order_id']));
        $this->assertNull($this->model->findRefundPendingPayment($ctx['order_id']));
        $this->assertFalse($this->model->completeRefundPending($ctx['order_id']), '두 번 처리되면 안 된다.');
    }

    /** 무료 주문은 돌려줄 돈이 없으므로 환불 목록에 뜨지 않는다. */
    public function testCancelledFreeOrderIsNotListed(): void
    {
        $ctx = $this->createOrder('paid', 'free');

        $this->assertTrue($this->model->cancelOrder($ctx['order_id'], $ctx['user_id']));
        $this->assertSame('cancelled', $this->paymentStatus($ctx['order_id']));
        $this->assertNull($this->model->findRefundPendingPayment($ctx['order_id']));
    }

    /** 취소되지 않은 주문의 결제는 환불 완료로 바꿀 수 없다. */
    public function testRefundCannotBeCompletedForActiveOrder(): void
    {
        $ctx = $this->createOrder('paid', 'toss', 'RR-TID' . uniqid());

        $this->assertFalse($this->model->completeRefundPending($ctx['order_id']));
        $this->assertSame('paid', $this->paymentStatus($ctx['order_id']));
    }

    public function testMemberCannotCancelOthersOrder(): void
    {
        $ctx = $this->createOrder('paid', 'toss', 'RR-TID' . uniqid());

        $this->assertFalse($this->model->cancelOrder($ctx['order_id'], $ctx['user_id'] + 1));
        $this->assertSame(0, $this->points($ctx['user_id']));
    }

    // ── 동시 요청 ─────────────────────────────────────────────────────────────

    /** @return array<string, array{string, string, \Closure(OrderModel, int, int): mixed}> */
    public static function transitionProvider(): array
    {
        return [
            '회원 취소'   => ['paid', 'cancelled', static fn (OrderModel $m, int $id, int $uid): bool => $m->cancelOrder($id, $uid)],
            '관리자 취소' => ['paid', 'cancelled', static fn (OrderModel $m, int $id): bool => $m->adminCancel($id)],
            '배송완료'    => ['shipped', 'delivered', static fn (OrderModel $m, int $id): bool => $m->updateStatus($id, 'delivered')],
            '환불 완료'   => ['refund_requested', 'refunded', static fn (OrderModel $m, int $id): bool => $m->markRefunded($id)],
            '반품 승인'   => ['return_requested', 'return_approved', static fn (OrderModel $m, int $id): bool => $m->approveReturn($id)],
            '교환 승인'   => ['exchange_requested', 'exchange_approved', static fn (OrderModel $m, int $id): bool => $m->approveExchange($id)],
            '자동 만료'   => ['pending', 'expired', static fn (OrderModel $m): bool => $m->expirePending() > 0],
        ];
    }

    /** 먼저 끝난 요청이 있으면 뒤의 요청은 포인트·재고를 건드리지 않고 실패해야 한다. */
    #[DataProvider('transitionProvider')]
    public function testConcurrentTransitionHasNoSideEffects(string $from, string $to, \Closure $transition): void
    {
        $ctx   = $this->createOrder($from, 'toss', 'RR-TID' . uniqid());
        $other = $this->changeStatusConcurrently($ctx['order_id'], $to);

        try {
            $result = $transition($this->model, $ctx['order_id'], $ctx['user_id']);
        } finally {
            $other->reap_async_query();
            $other->close();
        }

        $this->assertFalse($result);
        $this->assertSame(0, $this->points($ctx['user_id']), '포인트가 중복 처리됐습니다.');
        $this->assertSame(0, db_connect()->table('point_logs')->where('user_id', $ctx['user_id'])->countAllResults());

        $product = db_connect()->table('products')->where('id', $ctx['product_id'])->get()->getRowArray();
        $this->assertSame(5, (int) $product['stock'], '재고가 중복 복구됐습니다.');
    }

    // ── 리뷰 ──────────────────────────────────────────────────────────────────

    /** @param array{order_id: int, user_id: int, product_id: int} $ctx */
    private function writeReview(array $ctx): ?int
    {
        return new ProductReviewModel()->createForOrder([
            'product_id' => $ctx['product_id'],
            'order_id'   => $ctx['order_id'],
            'user_id'    => $ctx['user_id'],
            'content'    => str_repeat('좋은 상품입니다. ', 5),
            'rating'     => 5,
        ], [], true);
    }

    /** canWriteReview() 를 함께 통과한 두 번째 요청도 저장 단계에서 걸러야 한다. */
    public function testSecondReviewForSameOrderIsRejected(): void
    {
        $ctx = $this->createOrder('delivered');

        $this->assertNotNull($this->writeReview($ctx));
        $this->assertNull($this->writeReview($ctx));

        $this->assertSame(150, $this->points($ctx['user_id']));
        $this->assertSame(1, db_connect()->table('product_reviews')->where('order_id', $ctx['order_id'])->countAllResults());
    }

    /** 포인트를 이미 썼어도 리뷰는 지워지고, 다시 써도 또 적립되지 않는다. */
    public function testReviewRewardCannotBeEarnedAgainAfterSpending(): void
    {
        $ctx = $this->createOrder('delivered');
        $db  = db_connect();

        $first = $this->writeReview($ctx);
        $db->table('users')->where('id', $ctx['user_id'])->update(['point_balance' => 40]);

        $this->assertTrue(new ProductReviewModel()->deleteReview((int) $first));
        $this->assertSame(0, $this->points($ctx['user_id']));

        $log = $db->table('point_logs')->where('user_id', $ctx['user_id'])->where('type', 'cancel')->get()->getRowArray();
        $this->assertSame(-40, (int) $log['amount'], '실제로 회수한 금액을 남겨야 합니다.');
        $this->assertStringContainsString('110P 미회수', $log['note']);

        $second = $this->writeReview($ctx);
        $this->assertNotNull($second, '리뷰 자체는 다시 쓸 수 있어야 합니다.');
        $this->assertSame(0, $this->points($ctx['user_id']));
        $this->assertSame(0, (int) new ProductReviewModel()->find($second)['is_rewarded']);
    }

    /** 전액 회수된 뒤 다시 쓴 리뷰는 정상 적립된다. */
    public function testReviewRewardIsGrantedAgainAfterFullRevocation(): void
    {
        $ctx = $this->createOrder('delivered');

        $this->assertTrue(new ProductReviewModel()->deleteReview((int) $this->writeReview($ctx)));
        $this->assertSame(0, $this->points($ctx['user_id']));

        $this->assertNotNull($this->writeReview($ctx));
        $this->assertSame(150, $this->points($ctx['user_id']));
    }

    /** @return array<string, array{string, string, \Closure(OrderModel, int): bool}> */
    public static function earnedPointRevocationProvider(): array
    {
        return [
            '환불 완료' => ['refund_requested', 'refunded', static fn (OrderModel $m, int $id): bool => $m->markRefunded($id)],
            '반품 승인' => ['return_requested', 'return_approved', static fn (OrderModel $m, int $id): bool => $m->approveReturn($id)],
        ];
    }

    /** 적립 포인트를 이미 쓴 회원의 환불·반품도 처리되고, 남은 잔액만 회수한다. */
    #[DataProvider('earnedPointRevocationProvider')]
    public function testRefundSucceedsWhenEarnedPointsWereSpent(string $from, string $to, \Closure $transition): void
    {
        $ctx = $this->createOrder($from, 'toss', 'RR-TID' . uniqid());
        $db  = db_connect();
        // 사용 포인트 환급이 없는 주문이어야 잔액이 회수액보다 적은 상황이 된다.
        $db->table('orders')->where('id', $ctx['order_id'])->update(['point_used_amount' => 0]);
        $db->table('users')->where('id', $ctx['user_id'])->update(['point_balance' => 100]);
        $db->table('point_logs')->insert([
            'user_id' => $ctx['user_id'], 'type' => 'earn', 'amount' => self::POINT_EARNED,
            'order_id' => $ctx['order_id'], 'created_at' => date('Y-m-d H:i:s'),
        ]);

        $this->assertTrue($transition($this->model, $ctx['order_id']));

        $this->assertSame($to, $db->table('orders')->where('id', $ctx['order_id'])->get()->getRowArray()['status']);
        $this->assertSame(0, $this->points($ctx['user_id']));
        $log = $db->table('point_logs')->where('order_id', $ctx['order_id'])->where('type', 'cancel')->get()->getRowArray();
        $this->assertSame(-100, (int) $log['amount']);
        $this->assertStringContainsString('200P 미회수', $log['note']);
    }

    /** 주문 행을 잠그고 확인하는지 — 잠금이 없으면 바뀌기 전 상태를 보고 저장해 버린다. */
    public function testReviewWaitsForConcurrentOrderChange(): void
    {
        $ctx   = $this->createOrder('delivered');
        $other = $this->changeStatusConcurrently($ctx['order_id'], 'return_requested');

        try {
            $reviewId = $this->writeReview($ctx);
        } finally {
            $other->reap_async_query();
            $other->close();
        }

        $this->assertNull($reviewId);
        $this->assertSame(0, $this->points($ctx['user_id']));
    }
}
