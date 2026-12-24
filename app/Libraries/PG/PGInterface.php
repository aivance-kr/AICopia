<?php

declare(strict_types=1);

namespace App\Libraries\PG;

interface PGInterface
{
    /**
     * 결제창 초기화 파라미터 반환 (프론트 JS에 전달)
     *
     * @param  array<string, mixed> $order
     * @return array<string, mixed>
     */
    public function buildPaymentParams(array $order): array;

    /**
     * 서버사이드 결제 확인 — PG에 승인 요청 후 결과 반환
     * 반환: ['success' => bool, 'tid' => string, 'method' => string, 'amount' => int, 'raw' => array]
     * PG 가 승인된 거래의 주문번호를 알려주면 'order_number' 도 함께 돌려준다 —
     * 다른 주문의 승인인지는 호출부(PaymentController)가 대조한다.
     * 가상계좌 발급처럼 아직 입금되지 않은 거래는 success=false 여야 한다.
     *
     * @return array<string, mixed>
     */
    public function confirm(string $pgToken, int $expectedAmount): array;

    /**
     * 결제 취소/환불
     * 반환: ['success' => bool, 'message' => string]
     *
     * @return array{success: bool, message: string}
     */
    public function cancel(string $pgTid, int $amount, string $reason): array;

    public function getProviderName(): string;
}
