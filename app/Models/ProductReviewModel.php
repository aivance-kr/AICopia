<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

class ProductReviewModel extends Model
{
    protected $table         = 'product_reviews';
    protected $primaryKey    = 'id';
    protected $useTimestamps = true;
    /** 사진·30자 이상 리뷰에 지급하는 포인트 */
    private const int REWARD_POINTS = 150;

    private const string REVOKE_NOTE = '리뷰 삭제로 인한 포인트 회수';

    protected $allowedFields = [
        'product_id', 'order_id', 'user_id', 'content', 'rating', 'is_rewarded', 'is_hidden', 'is_negative',
    ];

    /**
     * AI 요약용 — 노출 중인 리뷰의 id·content만 최신순으로 반환
     *
     * @return array<int, array<string, mixed>>
     */
    public function getForSummary(int $productId, int $limit = 50): array
    {
        return $this->db->table('product_reviews')
            ->select('id, content')
            ->where('product_id', $productId)
            ->where('is_hidden', 0)
            ->orderBy('id', 'DESC')
            ->limit($limit)
            ->get()->getResultArray();
    }

    /**
     * 상품의 부정 리뷰 표시를 갱신한다 (전체 0으로 리셋 후 지정 id만 1).
     *
     * @param array<int, mixed> $negativeIds
     */
    public function markNegative(int $productId, array $negativeIds): void
    {
        $this->db->table('product_reviews')
            ->where('product_id', $productId)
            ->update(['is_negative' => 0]);

        $negativeIds = array_values(array_filter(array_map(intval(...), $negativeIds)));
        if ($negativeIds !== []) {
            $this->db->table('product_reviews')
                ->where('product_id', $productId)
                ->whereIn('id', $negativeIds)
                ->update(['is_negative' => 1]);
        }
    }

    /**
     * 상품별 리뷰 목록 (이미지 포함)
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function getByProduct(int $productId, int $page = 1, int $perPage = 10): array
    {
        $offset = ($page - 1) * $perPage;

        $items = $this->db->table('product_reviews r')
            ->select('r.*, u.nickname, u.username')
            ->join('users u', 'u.id = r.user_id')
            ->where('r.product_id', $productId)
            ->where('r.is_hidden', 0)
            ->orderBy('r.id', 'DESC')
            ->limit($perPage, $offset)
            ->get()->getResultArray();

        $total = $this->where('product_id', $productId)->where('is_hidden', 0)->countAllResults();

        if ($items) {
            $ids           = array_column($items, 'id');
            $imageRows     = $this->db->table('product_review_images')
                ->whereIn('review_id', $ids)
                ->orderBy('sort_order', 'ASC')
                ->get()->getResultArray();
            $imagesByReview = [];
            foreach ($imageRows as $img) {
                $imagesByReview[(int) $img['review_id']][] = $img;
            }
            foreach ($items as &$item) {
                $item['images'] = $imagesByReview[(int) $item['id']] ?? [];
            }
            unset($item);
        }

        return ['items' => $items, 'total' => $total];
    }

    /**
     * 상품의 평균 평점·리뷰 수 집계 (별점이 매겨진 노출 리뷰만, rating 1~5).
     * 별점 없는 레거시 리뷰(rating=0)와 숨김 리뷰는 제외한다.
     *
     * @return array{count: int, average: float}
     */
    public function getRatingSummary(int $productId): array
    {
        $row = $this->db->table('product_reviews')
            ->select('COUNT(*) AS cnt, AVG(rating) AS avg_rating')
            ->where('product_id', $productId)
            ->where('is_hidden', 0)
            ->where('rating >', 0)
            ->get()->getRowArray();

        $count = (int) ($row['cnt'] ?? 0);

        return [
            'count'   => $count,
            'average' => $count > 0 ? round((float) $row['avg_rating'], 1) : 0.0,
        ];
    }

    /**
     * 리뷰 작성 가능 여부 확인.
     * 배송완료 주문이 있고 해당 주문에 리뷰를 아직 작성하지 않은 경우 order_id 반환.
     */
    public function canWriteReview(int $userId, int $productId): ?int
    {
        $row = $this->db->query(
            "SELECT o.id
             FROM orders o
             INNER JOIN order_items oi ON oi.order_id = o.id AND oi.product_id = ?
             WHERE o.user_id = ? AND o.status = 'delivered'
               AND NOT EXISTS (
                   SELECT 1 FROM product_reviews pr
                   WHERE pr.order_id = o.id AND pr.user_id = ?
               )
             LIMIT 1",
            [$productId, $userId, $userId]
        )->getRow();

        return $row ? (int) $row->id : null;
    }

    /**
     * 리뷰·이미지 저장과 포인트 지급을 한 트랜잭션으로 처리한다.
     *
     * canWriteReview() 의 확인만으로는 동시에 들어온 요청이 모두 통과하므로,
     * 주문 행을 잠근 뒤 "이 주문에 쓴 리뷰가 없다"를 다시 확인한다.
     *
     * @param  array{product_id: int, order_id: int, user_id: int, content: string, rating: int} $data
     * @param  list<string>                                                                       $imagePaths
     * @param  bool                                                                               $reward     적립 조건을 충족했는지. 실제 지급 여부는 is_rewarded 에 남는다
     * @return int|null 저장된 리뷰 id. 이미 작성했거나 작성할 수 없는 주문이면 null
     */
    public function createForOrder(array $data, array $imagePaths, bool $reward): ?int
    {
        $this->db->transStart();

        $order = $this->db->query(
            'SELECT id FROM orders WHERE id = ? AND user_id = ? AND status = ? FOR UPDATE',
            [$data['order_id'], $data['user_id'], 'delivered']
        )->getRowArray();

        $alreadyWritten = $order !== null && $this->db->table('product_reviews')
            ->where('order_id', $data['order_id'])
            ->where('user_id', $data['user_id'])
            ->countAllResults() > 0;

        if ($order === null || $alreadyWritten) {
            $this->db->transRollback();
            return null;
        }

        $reviewId = (int) $this->insert($data + ['is_rewarded' => 0]);

        foreach ($imagePaths as $sort => $path) {
            $this->db->table('product_review_images')->insert([
                'review_id'  => $reviewId,
                'image_path' => $path,
                'sort_order' => $sort,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        }

        if ($reward && ! $this->hasUnrecoveredReward($data['order_id'])) {
            $this->grantPoints($reviewId, $data['user_id']);
        }

        $this->db->transComplete();

        return $reviewId > 0 && $this->db->transStatus() ? $reviewId : null;
    }

    /** 리뷰 작성 후 포인트 지급 (사진 1장 이상 + 30자 이상) */
    public function grantPoints(int $reviewId, int $userId): void
    {
        $this->db->table('product_reviews')->where('id', $reviewId)->update(['is_rewarded' => 1]);
        $this->db->query(
            'UPDATE users SET point_balance = point_balance + ? WHERE id = ?',
            [self::REWARD_POINTS, $userId]
        );
        $this->db->table('point_logs')->insert([
            'user_id'    => $userId,
            'type'       => 'earn',
            'amount'     => self::REWARD_POINTS,
            'note'       => '리뷰 작성 포인트 적립',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * 리뷰 삭제 — 이미지 파일·DB + 포인트 회수까지 처리
     *
     * 파일은 되돌릴 수 없으므로 DB 처리가 확정된 뒤에 지운다.
     */
    public function deleteReview(int $reviewId, ?int $userId = null): bool
    {
        $this->db->transStart();

        $review = $this->db->query('SELECT * FROM product_reviews WHERE id = ? FOR UPDATE', [$reviewId])->getRowArray();
        if ($review === null || ($userId !== null && (int) $review['user_id'] !== $userId)) {
            $this->db->transRollback();
            return false;
        }

        $images = $this->db->table('product_review_images')
            ->select('image_path')
            ->where('review_id', $reviewId)->get()->getResultArray();

        $this->db->table('product_review_images')->where('review_id', $reviewId)->delete();

        if ((int) $review['is_rewarded'] === 1) {
            new PointLogModel()->revoke(
                (int) $review['user_id'],
                self::REWARD_POINTS,
                (int) $review['order_id'],
                self::REVOKE_NOTE
            );
        }

        $this->delete($reviewId);

        $this->db->transComplete();
        if (! $this->db->transStatus()) {
            return false;
        }

        foreach ($images as $img) {
            $path = FCPATH . ltrim((string) $img['image_path'], '/');
            if (is_file($path)) {
                unlink($path);
            }
        }

        return true;
    }

    /**
     * 이 주문의 리뷰 포인트를 회수하지 못한 적이 있는지.
     *
     * 포인트를 쓴 뒤 리뷰를 지우고 다시 쓰는 방식으로 반복해서 적립받지 못하게 한다.
     */
    private function hasUnrecoveredReward(int $orderId): bool
    {
        return $this->db->table('point_logs')
            ->where('order_id', $orderId)
            ->where('type', 'cancel')
            ->like('note', self::REVOKE_NOTE, 'after')
            ->where('amount >', -self::REWARD_POINTS)
            ->countAllResults() > 0;
    }

    /** 숨김/노출 토글 */
    public function toggleHidden(int $reviewId): int
    {
        $review = $this->find($reviewId);
        if (! $review) {
            return -1;
        }
        $next = ((int) $review['is_hidden']) === 0 ? 1 : 0;
        $this->update($reviewId, ['is_hidden' => $next]);
        return $next;
    }

    /**
     * @param  array<string, mixed> $params
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, perPage: int}
     */
    public function adminGetAll(array $params = []): array
    {
        $keyword = trim($params['keyword'] ?? '');
        $page    = max(1, (int) ($params['page'] ?? 1));
        $perPage = 20;

        $builder = $this->db->table('product_reviews r')
            ->select('r.*, p.name AS product_name, p.slug AS product_slug, u.nickname, u.username')
            ->join('products p', 'p.id = r.product_id')
            ->join('users u', 'u.id = r.user_id');

        if ($keyword !== '') {
            $builder->groupStart()
                ->like('r.content', $keyword)
                ->orLike('u.nickname', $keyword)
                ->orLike('p.name', $keyword)
            ->groupEnd();
        }

        $total = (clone $builder)->countAllResults();
        $items = $builder->orderBy('r.id', 'DESC')
            ->limit($perPage, ($page - 1) * $perPage)
            ->get()->getResultArray();

        if ($items) {
            $ids        = array_column($items, 'id');
            $imageRows  = $this->db->table('product_review_images')
                ->whereIn('review_id', $ids)->get()->getResultArray();
            $byReview   = [];
            foreach ($imageRows as $img) {
                $byReview[(int) $img['review_id']][] = $img;
            }
            foreach ($items as &$item) {
                $item['images'] = $byReview[(int) $item['id']] ?? [];
            }
            unset($item);
        }

        return ['items' => $items, 'total' => $total, 'page' => $page, 'perPage' => $perPage];
    }
}
