<?php

declare(strict_types=1);

namespace App\Libraries\PG;

/**
 * KG이니시스 어댑터 (INIpay Standard / INIApi)
 * 문서: https://manual.inicis.com
 */
class InicisAdapter implements PGInterface
{
    use ResolvesPayableAmount;

    /** 이니시스가 공개한 웹표준 테스트 MID. 이 MID 는 stg 도메인에서만 동작한다. */
    private const PUBLIC_TEST_MID = 'INIpayTest';

    private readonly string $merchantId;
    private readonly string $signKey;

    /** 테스트 환경이면 결제창·API 모두 stg 도메인을 봐야 한다 — 섞으면 결제창이 열리지 않는다. */
    private readonly bool $testMode;
    private readonly string $apiBase;

    public function __construct()
    {
        $cfg              = config('PG');
        $this->merchantId = $cfg->inicisMerchantId;
        $this->signKey    = $cfg->inicisSignKey;

        // INICIS_TEST_MODE 를 지정하지 않았으면 공개 테스트 MID 여부로 판별한다.
        // (상점별 테스트 MID 는 이름만으로 구분할 수 없어 명시 지정이 필요하다.)
        $this->testMode = $cfg->inicisTestMode ?? ($this->merchantId === self::PUBLIC_TEST_MID);

        $this->apiBase = $this->testMode
            ? 'https://stginiapi.inicis.com/api/v1'
            : 'https://iniapi.inicis.com/api/v1';
    }

    /** 주문서가 로드할 INIStdPay SDK 주소. 결제창 도메인과 반드시 짝이 맞아야 한다. */
    public function sdkUrl(): string
    {
        return $this->testMode
            ? 'https://stgstdpay.inicis.com/stdjs/INIStdPay.js'
            : 'https://stdpay.inicis.com/stdjs/INIStdPay.js';
    }

    /**
     * @param  array<string, mixed> $order
     * @return array<string, mixed>
     */
    public function buildPaymentParams(array $order): array
    {
        $keyError = $this->validateKeys();
        if ($keyError !== null) {
            // 키가 비면 INIStdPay 호출 자체를 막아야 한다. 빈 mid 로 payMain/pay 를 태우면
            // 이니시스가 결제창 대신 V022 안내 페이지를 오버레이 iframe 에 그리는데,
            // 그 페이지는 부모를 closeUrl 로 보내지 않아 전체화면 오버레이가 남고
            // 주문서가 클릭 불가 상태로 굳는다. 뷰(launchPG)가 이 error 를 보고 중단한다.
            return ['pg' => 'inicis', 'error' => $keyError];
        }

        $timestamp = time() * 1000;
        $oid       = $order['order_number'];
        $price     = $this->payableAmount($order);

        return [
            'pg'        => 'inicis',
            // 뷰가 로드할 SDK 주소. 테스트 MID 에 운영 SDK 를 물리면 결제창이 열리지 않는다.
            'sdkUrl'    => $this->sdkUrl(),
            // INIStdPay 표준 규격 — version·currency·gopaymethod·acceptmethod 가
            // 빠지면 INIStdPay.pay() 가 결제창을 띄우지 않는다.
            'version'   => '1.0',
            'currency'  => 'WON',
            'gopaymethod' => 'Card',
            // HPP(1): 휴대폰결제 허용, below1000: 1000원 미만 결제 허용,
            // va_receipt: 가상계좌 현금영수증 창 노출
            'acceptmethod' => 'HPP(1):below1000:va_receipt',
            'mid'       => $this->merchantId,
            'oid'       => $oid,
            'price'     => $price,
            'timestamp' => $timestamp,
            'signature' => hash('sha256', "oid={$oid}&price={$price}&timestamp={$timestamp}"),
            'mKey'      => hash('sha256', $this->signKey),
            'goodname'  => $this->buildOrderName($order),
            'buyername' => $order['receiver_name'],
            'buyertel'  => (string) ($order['receiver_phone'] ?? ''),
            'buyeremail' => (string) ($order['receiver_email'] ?? ''),
            // 인증 완료 후 이니시스가 POST 로 돌아오는 곳. attempt_id 가 없으면
            // PaymentController::callback() 이 주문 시도를 찾지 못해 결제가 끊긴다.
            'returnUrl' => base_url('payment/callback/inicis?attempt_id=' . $order['id']),
            // 사용자가 결제창을 그냥 닫은 것은 실패가 아니다 — order/fail(결제 실패
            // 화면)로 보내지 않고, 실패 화면 없이 시도를 걷어낸(쿠폰·포인트 복구) 뒤
            // 주문서로 돌려보낸다(OrderController::cancelPayment(), 이슈 #214).
            // 장바구니는 결제 확정 전까지 비워지지 않으므로(OrderController::create()
            // 참고) 주문서를 그대로 다시 보여줄 수 있다.
            'closeUrl'  => base_url('order/payment-cancel/' . $order['order_number']),
        ];
    }

    /** @return array<string, mixed> */
    public function confirm(string $pgToken, int $expectedAmount): array
    {
        // pgToken = authToken (이니시스 결제 후 전달되는 인증 토큰)
        $timestamp = time() * 1000;
        $signature = hash('sha256', "authToken={$pgToken}&timestamp={$timestamp}");

        $response = $this->request('POST', '/payment', [
            'mid'       => $this->merchantId,
            'authToken' => $pgToken,
            'timestamp' => $timestamp,
            'signature' => $signature,
            'charset'   => 'UTF-8',
            'format'    => 'JSON',
        ]);

        $success = ($response['resultCode'] ?? '') === '0000';
        if (! $success) {
            return ['success' => false, 'message' => $response['resultMsg'] ?? 'PG 확인 실패'];
        }

        // 가상계좌는 계좌만 발급된 상태로 성공이 돌아온다 — 아직 입금되지 않았으므로
        // 결제 완료로 처리하면 안 된다.
        if (strcasecmp((string) ($response['payMethod'] ?? ''), 'VBank') === 0) {
            log_message('critical', sprintf(
                '이니시스 가상계좌 발급 응답 — 미입금으로 거부, 확인 필요: tid=%s',
                (string) ($response['tid'] ?? '없음'),
            ));

            return ['success' => false, 'message' => '가상계좌 결제는 지원하지 않습니다.'];
        }

        if ((int) ($response['amt'] ?? 0) !== $expectedAmount) {
            return ['success' => false, 'message' => '결제 금액 불일치'];
        }

        $result = [
            'success' => true,
            'tid'     => $response['tid'],
            'method'  => $this->mapMethod($response['payMethod'] ?? ''),
            'amount'  => (int) $response['amt'],
            'raw'     => $response,
        ];

        // 주문번호 필드 이름이 응답 규격마다 달라 있는 값을 쓴다.
        $orderNumber = $response['MOID'] ?? $response['moid'] ?? $response['oid'] ?? null;
        if (is_string($orderNumber) && $orderNumber !== '') {
            $result['order_number'] = $orderNumber;
        } else {
            log_message('warning', '이니시스 승인 응답에 주문번호가 없어 대조하지 못했습니다: tid=' . $response['tid']);
        }

        return $result;
    }

    /** @return array{success: bool, message: string} */
    public function cancel(string $pgTid, int $amount, string $reason): array
    {
        $timestamp = time() * 1000;
        $response  = $this->request('POST', '/cancel', [
            'mid'       => $this->merchantId,
            'tid'       => $pgTid,
            'msg'       => $reason,
            'timestamp' => $timestamp,
            'signature' => hash('sha256', "mid={$this->merchantId}&tid={$pgTid}&timestamp={$timestamp}"),
            'type'      => '0',
            'cancelprice' => $amount,
            'charset'   => 'UTF-8',
            'format'    => 'JSON',
        ]);

        $success = ($response['resultCode'] ?? '') === '0000';
        return [
            'success' => $success,
            'message' => $success ? '취소 완료' : ($response['resultMsg'] ?? '취소 실패'),
        ];
    }

    public function getProviderName(): string
    {
        return 'inicis';
    }

    /** 결제창을 열기 전에 반드시 있어야 하는 키를 검사한다. 문제없으면 null. */
    private function validateKeys(): ?string
    {
        if ($this->merchantId === '') {
            return '이니시스 상점 아이디가 설정되지 않았습니다. (.env 의 INICIS_MERCHANT_ID)';
        }

        if ($this->signKey === '') {
            return '이니시스 사인키가 설정되지 않았습니다. (.env 의 INICIS_SIGN_KEY)';
        }

        return null;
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
            CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_POSTFIELDS     => http_build_query($body),
        ]);
        $result = curl_exec($ch);
        return json_decode($result ?: '{}', true) ?? [];
    }

    private function mapMethod(string $pgMethod): string
    {
        return match ($pgMethod) {
            'Card'         => 'card',
            'VBank'        => 'virtual_account',
            'Bank'         => 'transfer',
            'HPP'          => 'phone',
            'KAKAO'        => 'kakaopay',
            'NAVER'        => 'naverpay',
            default        => 'card',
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
