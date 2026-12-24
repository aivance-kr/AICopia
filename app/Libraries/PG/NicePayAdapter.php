<?php

declare(strict_types=1);

namespace App\Libraries\PG;

/**
 * 나이스페이먼츠 어댑터 (NICE Payments API v2)
 * 문서: https://docs.nicepay.co.kr
 */
class NicePayAdapter implements PGInterface
{
    use ResolvesPayableAmount;

    private readonly string $clientId;
    private readonly string $secretKey;
    private string $apiBase = 'https://api.nicepay.co.kr/v1';

    public function __construct()
    {
        $cfg             = config('PG');
        $this->clientId  = $cfg->nicepayClientId;
        $this->secretKey = $cfg->nicepaySecretKey;
    }

    /**
     * @param  array<string, mixed> $order
     * @return array<string, mixed>
     */
    public function buildPaymentParams(array $order): array
    {
        return [
            'pg'        => 'nicepay',
            'clientId'  => $this->clientId,
            // AUTHNICE.requestPay() 필수값 — method 가 없으면 결제창이 열리지 않는다.
            'method'    => 'card',
            'orderId'   => $order['order_number'],
            'amount'    => $this->payableAmount($order),
            'goodsName' => $this->buildOrderName($order),
            'buyerName' => $order['receiver_name'],
            'buyerTel'  => (string) ($order['receiver_phone'] ?? ''),
            // 인증 완료 후 나이스페이가 POST 로 돌아오는 곳. attempt_id 가 없으면
            // PaymentController::callback() 이 주문 시도를 찾지 못해 결제가 끊긴다.
            'returnUrl' => base_url('payment/callback/nicepay?attempt_id=' . $order['id']),
        ];
    }

    /** @return array<string, mixed> */
    public function confirm(string $pgToken, int $expectedAmount): array
    {
        // pgToken = tid (나이스페이 결제 후 authResultCode=0000과 함께 전달)
        // 브라우저를 거쳐 오는 값이 API 주소에 들어가므로 형식을 먼저 확인한다.
        if (preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $pgToken) !== 1) {
            return ['success' => false, 'message' => '잘못된 결제 정보입니다.'];
        }

        $response = $this->request('POST', "/payments/{$pgToken}", [
            'amount' => $expectedAmount,
        ]);

        $success = ($response['resultCode'] ?? '') === '0000';
        if (! $success) {
            return ['success' => false, 'message' => $response['resultMsg'] ?? 'PG 확인 실패'];
        }

        // resultCode 0000 은 요청이 처리됐다는 뜻일 뿐이다. 가상계좌 발급(ready) 등은
        // 아직 돈을 받지 않은 상태이므로 paid 만 결제 완료로 본다.
        if (($response['status'] ?? '') !== 'paid') {
            log_message('critical', sprintf(
                '나이스페이 미결제 상태의 승인 응답 — 확인 필요: tid=%s, status=%s',
                $pgToken,
                (string) ($response['status'] ?? '없음'),
            ));

            return ['success' => false, 'message' => '결제가 완료되지 않았습니다.'];
        }

        if ((int) ($response['amount'] ?? 0) !== $expectedAmount) {
            return ['success' => false, 'message' => '결제 금액 불일치'];
        }

        return [
            'success'      => true,
            'tid'          => $response['tid'],
            'method'       => $this->mapMethod($response['payMethod'] ?? ''),
            'amount'       => (int) $response['amount'],
            // 응답 필수값이라 비어 있으면 호출부의 주문번호 대조에서 거부된다.
            'order_number' => (string) ($response['orderId'] ?? ''),
            'raw'          => $response,
        ];
    }

    /**
     * 승인 금액 전액을 취소한다.
     *
     * 금액 필드(cancelAmt)를 보내면 부분취소로 처리될 수 있어 비워 둔다 — 비우면 전액취소다.
     *
     * @return array{success: bool, message: string}
     */
    public function cancel(string $pgTid, int $amount, string $reason): array
    {
        $response = $this->request('POST', "/payments/{$pgTid}/cancel", [
            // 규격상 100바이트까지 허용한다.
            'reason'  => mb_strcut($reason, 0, 100, 'UTF-8'),
            // 원 주문번호가 아니라 취소 요청번호다. 한 번 쓴 번호는 취소가 실패했어도
            // 거부되므로(U112) 재시도할 수 있게 요청마다 새로 만든다.
            'orderId' => 'CXL-' . bin2hex(random_bytes(16)),
        ]);

        $success = ($response['resultCode'] ?? '') === '0000';
        return [
            'success' => $success,
            'message' => $success ? '취소 완료' : ($response['resultMsg'] ?? '취소 실패'),
        ];
    }

    public function getProviderName(): string
    {
        return 'nicepay';
    }

    /**
     * @param  array<string, mixed> $body
     * @return array<string, mixed>
     */
    protected function request(string $method, string $path, array $body = []): array
    {
        $ch = curl_init($this->apiBase . $path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Basic ' . base64_encode($this->clientId . ':' . $this->secretKey),
                'Content-Type: application/json',
            ],
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_POSTFIELDS     => json_encode($body),
        ]);
        $result = curl_exec($ch);
        return json_decode($result ?: '{}', true) ?? [];
    }

    private function mapMethod(string $pgMethod): string
    {
        return match ($pgMethod) {
            'card'     => 'card',
            'vbank'    => 'virtual_account',
            'bank'     => 'transfer',
            'cellphone' => 'phone',
            default    => 'card',
        };
    }

    /** @param array<string, mixed> $order */
    private function buildOrderName(array $order): string
    {
        $items = $order['items'] ?? [];
        if (empty($items)) {
            return '주문 ' . $order['order_number'];
        }
        $first = $items[0]['product_name'] ?? '';
        $extra = count($items) > 1 ? ' 외 ' . (count($items) - 1) . '건' : '';
        return $first . $extra;
    }
}
