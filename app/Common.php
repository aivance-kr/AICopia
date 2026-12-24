<?php

declare(strict_types=1);

/**
 * 프레임워크 전역 함수 재정의 — system/Common.php 보다 먼저 로드된다.
 */
if (! function_exists('csp_script_nonce')) {
    /**
     * 인라인 <script>에 붙일 nonce 속성.
     *
     * 프레임워크 기본 구현은 App::$CSPEnabled가 꺼져 있으면 빈 문자열을 돌려준다.
     * 이 프로젝트는 CSP 헤더를 SecurityHeadersFilter가 직접 만들므로 그 설정과 무관하게
     * 요청별 nonce를 내보낸다. 필터도 같은 값을 헤더에 넣는다.
     */
    function csp_script_nonce(): string
    {
        return 'nonce="' . service('csp')->getScriptNonce() . '"';
    }
}
