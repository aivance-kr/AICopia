<?php

declare(strict_types=1);

use App\Filters\SecurityHeadersFilter;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\Response;
use CodeIgniter\HTTP\SiteURI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class SecurityHeadersFilterTest extends CIUnitTestCase
{
    private const string NONCE_ENV = 'CSP_ENFORCE_NONCE';

    private SecurityHeadersFilter $filter;

    private string|false $originalNonceEnv;

    protected function setUp(): void
    {
        parent::setUp();
        $this->filter = new SecurityHeadersFilter();

        // 개발자 .env 의 값에 결과가 좌우되지 않게 비우고 시작한다.
        $this->originalNonceEnv = getenv(self::NONCE_ENV);
        $this->setNonceEnv(false);
    }

    protected function tearDown(): void
    {
        $this->setNonceEnv($this->originalNonceEnv);
        parent::tearDown();
    }

    private function setNonceEnv(string|false $value): void
    {
        $superglobals = service('superglobals');

        if ($value === false) {
            putenv(self::NONCE_ENV);
            unset($_ENV[self::NONCE_ENV]);
            $superglobals->unsetServer(self::NONCE_ENV);

            return;
        }

        putenv(self::NONCE_ENV . '=' . $value);
        $_ENV[self::NONCE_ENV] = $value;
        $superglobals->setServer(self::NONCE_ENV, $value);
    }

    public function testCspAllowsNaverImageSearchThumbnailCdn(): void
    {
        $request  = service('request');
        $response = service('response');

        $result = $this->filter->after($request, $response, null);

        $csp = $result->getHeaderLine('Content-Security-Policy');
        $this->assertStringContainsString('search.pstatic.net', $csp);
    }

    /**
     * 토스페이먼츠 결제 SDK 스크립트가 script-src에 허용돼야 한다.
     * 빠지면 주문서에서 window.TossPayments가 정의되지 않아 결제가 시작되지 않는다.
     */
    public function testCspAllowsTossPaymentsSdkScript(): void
    {
        $this->assertContains('js.tosspayments.com', $this->directive('script-src'));
    }

    /**
     * 토스 SDK는 결제창을 열기 전 apigw로 결제 파라미터를 XHR 조회한다.
     * 차단되면 NETWORK_ERROR로 결제가 실패한다(라이브=apigw, 테스트키=apigw-sandbox).
     */
    public function testCspAllowsTossPaymentParameterEndpoints(): void
    {
        $connectSrc = $this->directive('connect-src');

        $this->assertContains('apigw.tosspayments.com', $connectSrc);
        $this->assertContains('apigw-sandbox.tosspayments.com', $connectSrc);
    }

    /**
     * 토스 SDK의 로그·지표 수집 엔드포인트.
     * 결제 기능에는 영향이 없지만, 막으면 SDK가 재시도하며 주문서 콘솔에 오류가 쌓인다.
     */
    public function testCspAllowsTossTelemetryEndpoints(): void
    {
        $connectSrc = $this->directive('connect-src');

        $this->assertContains('log.tosspayments.com', $connectSrc);
        $this->assertContains('event.tosspayments.com', $connectSrc);
    }

    /**
     * 부트스트랩 소스맵(*.map)은 개발자도구를 열면 브라우저가 fetch로 가져가는데
     * 이것도 connect-src 대상이다. 빠지면 주문서 콘솔이 CSP 위반 메시지로 뒤덮여
     * 실제 결제 오류를 가린다(기능 자체에는 영향 없음).
     */
    public function testCspAllowsBootstrapSourceMapFetch(): void
    {
        $this->assertContains('cdn.jsdelivr.net', $this->directive('connect-src'));
    }

    /** 토스 결제창은 iframe으로 열리므로 frame-src에 결제 게이트웨이 호스트가 필요하다. */
    public function testCspAllowsTossPaymentWindowFrame(): void
    {
        $frameSrc = $this->directive('frame-src');

        $this->assertContains('payment-gateway.tosspayments.com', $frameSrc);
        $this->assertContains('payment-gateway-sandbox.tosspayments.com', $frameSrc);
    }

    /**
     * 카카오 우편번호(주소검색) 창도 iframe으로 열리므로 frame-src 허용이 필요하다.
     *
     * SDK의 open()은 window.open('')으로 빈 팝업을 띄운 뒤 그 안에
     * postcode.map.kakao.com iframe을 삽입한다. 이 팝업 문서는 about:blank(동일 출처)라
     * 부모 페이지의 CSP를 그대로 상속하므로, frame-src에서 빠지면 팝업 안이
     * "이 콘텐츠는 차단되어 있습니다"로 표시되고 주소검색이 아예 불가능해진다.
     */
    public function testCspAllowsKakaoPostcodeFrame(): void
    {
        $this->assertContains('postcode.map.kakao.com', $this->directive('frame-src'));
    }

    /** 이니시스·나이스페이는 결제 도메인으로 form POST를 보내므로 form-action 허용이 필요하다. */
    public function testCspAllowsInicisAndNicepayFormPost(): void
    {
        $formAction = $this->directive('form-action');

        $this->assertContains('stdpay.inicis.com', $formAction);
        $this->assertContains('pay.nicepay.co.kr', $formAction);
        $this->assertContains('sandbox-pay.nicepay.co.kr', $formAction);
    }

    /**
     * 이니시스·나이스페이 SDK 스크립트.
     * INIStdPay는 stdux.inicis.com 에서 2차 스크립트를 이어서 로드한다.
     */
    public function testCspAllowsInicisAndNicepaySdkScripts(): void
    {
        $scriptSrc = $this->directive('script-src');

        $this->assertContains('stdpay.inicis.com', $scriptSrc);
        $this->assertContains('stdux.inicis.com', $scriptSrc);
        $this->assertContains('pay.nicepay.co.kr', $scriptSrc);
    }

    /** INIStdPay는 결제창 CSS를, 나이스페이는 결제창 iframe을 각각 자기 도메인에서 가져온다. */
    public function testCspAllowsInicisStyleAndNicepayFrame(): void
    {
        $this->assertContains('stdpay.inicis.com', $this->directive('style-src'));
        $this->assertContains('stdux.inicis.com', $this->directive('img-src'));

        $frameSrc = $this->directive('frame-src');
        $this->assertContains('stdpay.inicis.com', $frameSrc);
        $this->assertContains('pay.nicepay.co.kr', $frameSrc);
        $this->assertContains('sandbox-pay.nicepay.co.kr', $frameSrc);
    }

    /**
     * 이니시스 테스트 환경(stg)은 결제창 도메인이 stgstdpay.inicis.com 으로 완전히 다르다.
     * 어댑터가 테스트 MID 일 때 이 도메인으로 SDK·결제창을 붙이므로, CSP 에서 빠지면
     * 테스트 결제가 통째로 막힌다(토스 sandbox·나이스 sandbox 와 같은 취급).
     */
    public function testCspAllowsInicisStagingDomain(): void
    {
        $this->assertContains('stgstdpay.inicis.com', $this->directive('script-src'));
        $this->assertContains('stgstdpay.inicis.com', $this->directive('style-src'));
        $this->assertContains('stgstdpay.inicis.com', $this->directive('frame-src'));
        $this->assertContains('stgstdpay.inicis.com', $this->directive('form-action'));
    }

    /**
     * stg 는 정적 리소스 CDN 을 운영과 공유한다(stgstdux.inicis.com 은 존재하지 않음).
     * 쓰지 않는 호스트를 화이트리스트에 얹지 않는다.
     */
    public function testCspDoesNotAllowNonexistentInicisStagingCdn(): void
    {
        $request  = service('request');
        $response = service('response');
        $csp      = $this->filter->after($request, $response, null)->getHeaderLine('Content-Security-Policy');

        $this->assertStringNotContainsString('stgstdux.inicis.com', $csp);
    }

    /** 화이트리스트를 와일드카드로 넓히지 않았는지 지킨다. */
    public function testCspContainsNoWildcardSource(): void
    {
        $request  = service('request');
        $response = service('response');
        $csp      = $this->filter->after($request, $response, null)->getHeaderLine('Content-Security-Policy');

        $this->assertDoesNotMatchRegularExpression('/(?:^|[\s;])\*(?:$|[\s;])/', $csp, 'CSP에 와일드카드(*) 소스가 있으면 안 된다.');
        $this->assertStringNotContainsString('*.', $csp, 'CSP에 와일드카드 서브도메인(*.example.com)이 있으면 안 된다.');
    }

    /**
     * CSP 헤더에서 특정 디렉티브의 소스 목록을 뽑아낸다.
     *
     * @return list<string>
     */
    private function directive(string $name): array
    {
        $request  = service('request');
        $response = service('response');
        $csp      = $this->filter->after($request, $response, null)->getHeaderLine('Content-Security-Policy');

        foreach (explode(';', $csp) as $part) {
            $tokens = preg_split('/\s+/', trim($part), -1, PREG_SPLIT_NO_EMPTY) ?: [];

            if ($tokens !== [] && $tokens[0] === $name) {
                return array_values(array_slice($tokens, 1));
            }
        }

        $this->fail(sprintf('CSP에 %s 디렉티브가 없습니다: %s', $name, $csp));
    }

    /** HTTPS 로 들어온 요청에만 HSTS 를 붙인다. */
    public function testHstsIsSentOnlyOverHttps(): void
    {
        $config  = config('App');
        $request = new IncomingRequest($config, new SiteURI($config, ''), null, new UserAgent());

        $this->assertFalse($this->filter->after($request, new Response($config))->hasHeader('Strict-Transport-Security'));

        service('superglobals')->setServer('HTTPS', 'on');

        try {
            $header = $this->filter->after($request, new Response($config))->getHeaderLine('Strict-Transport-Security');
        } finally {
            service('superglobals')->unsetServer('HTTPS');
        }
        $this->assertSame('max-age=2592000', $header);
    }

    /** 기본값: 기존 정책을 강제하고, nonce 정책은 Report-Only로만 내보낸다. */
    public function testNoncePolicyIsReportOnlyByDefault(): void
    {
        $response = $this->filter->after(service('request'), new Response(config(App::class)));
        $enforced = $response->getHeaderLine('Content-Security-Policy');
        $report   = $response->getHeaderLine('Content-Security-Policy-Report-Only');
        $nonce    = service('csp')->getScriptNonce();

        // 둘을 함께 넣으면 브라우저가 'unsafe-inline'을 무시해 곧바로 강제된다.
        $this->assertStringNotContainsString("'nonce-", $enforced);
        $this->assertStringContainsString("'nonce-{$nonce}'", $report);
        $this->assertDoesNotMatchRegularExpression("/script-src [^;]*'unsafe-inline'/", $report);
        $this->assertSame('nonce="' . $nonce . '"', csp_script_nonce());
    }

    public function testNoncePolicyIsEnforcedWhenEnabled(): void
    {
        $this->setNonceEnv('true');
        $response = $this->filter->after(service('request'), new Response(config(App::class)));

        $this->assertFalse($response->hasHeader('Content-Security-Policy-Report-Only'));
        $this->assertStringContainsString("'nonce-", $response->getHeaderLine('Content-Security-Policy'));
        $this->assertDoesNotMatchRegularExpression(
            "/script-src [^;]*'unsafe-inline'/",
            $response->getHeaderLine('Content-Security-Policy'),
        );
    }

    public function testAnalyticsHostsAreAllowed(): void
    {
        $this->assertContains('www.googletagmanager.com', $this->directive('script-src'));
        $this->assertContains('www.google-analytics.com', $this->directive('connect-src'));
        $this->assertContains('analytics.google.com', $this->directive('connect-src'));
        $this->assertContains('www.google-analytics.com', $this->directive('img-src'));
        $this->assertContains('www.googletagmanager.com', $this->directive('frame-src'));
    }

    /**
     * 뷰의 인라인 스크립트에는 nonce가 있어야 하고 on* 속성·javascript: 주소는 쓰지 않는다.
     * 하나라도 섞이면 nonce 정책을 강제하는 순간 그 화면의 기능이 멈춘다.
     */
    public function testViewsContainNoInlineCodeBlockedByNoncePolicy(): void
    {
        $violations = [];
        $files      = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(APPPATH . 'Views', \FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            // 프레임워크 개발용 예외 화면 — 운영에서는 쓰이지 않는다.
            if ($file->getExtension() !== 'php' || $file->getFilename() === 'error_exception.php') {
                continue;
            }

            foreach ((array) file($file->getPathname()) as $index => $line) {
                $line = (string) $line;
                if (preg_match('#^\s*(//|\*)#', $line) === 1) {
                    continue;
                }

                $inlineScript = preg_match('/<script(?![^>]*(\bsrc=|csp_script_nonce|application\/ld\+json))/', $line) === 1;
                $handler      = preg_match('/[\s"\']on[a-z]+\s*=\s*\\\\?["\']/', $line) === 1;
                if ($inlineScript || $handler || str_contains($line, 'javascript:')) {
                    $violations[] = $file->getPathname() . ':' . ($index + 1);
                }
            }
        }

        $this->assertSame([], $violations);
    }
}
