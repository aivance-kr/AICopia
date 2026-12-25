<?php

declare(strict_types=1);

namespace Config;

use CodeIgniter\Config\BaseConfig;

class Filters extends BaseConfig
{
    public array $aliases = [
        'csrf'     => \CodeIgniter\Filters\CSRF::class,
        'toolbar'  => \CodeIgniter\Filters\DebugToolbar::class,
        'honeypot' => \CodeIgniter\Filters\Honeypot::class,
        'auth'     => \App\Filters\AuthFilter::class,
        'stats'    => \App\Filters\StatsFilter::class,
        'secheaders' => \App\Filters\SecurityHeadersFilter::class,
        'pwchange'   => \App\Filters\ForcePasswordChangeFilter::class,
        'accountstate' => \App\Filters\AccountStateFilter::class,
        'demoguard'    => \App\Filters\DemoGuardFilter::class,
    ];

    public array $globals = [
        'before' => [
            // payment/callback/* — PG 서버에서 직접 POST 요청 (CSRF 토큰 없음)
            'csrf' => ['except' => ['api/*', 'board/image-upload', 'admin/media/upload', 'payment/callback/*']],
            // 로그인 세션의 역할·활성 상태를 DB 와 맞춘다 — 권한을 보는 다른 필터보다 먼저 실행한다.
            'accountstate',
            // 초기 비밀번호를 쓰는 계정은 변경 전까지 다른 화면으로 나가지 못한다 (이슈 #119)
            'pwchange',
        ],
        'after'  => ['toolbar', 'stats', 'secheaders'],
    ];

    public array $methods = [];

    /**
     * 데모 모드(demo.enabled)에서만 막히는 경로. 평소에는 필터가 바로 통과시킨다.
     */
    public array $filters = [
        'demoguard' => ['before' => [
            // 가입·소셜 로그인·메일 인증·탈퇴·재입고 메일 알림
            'auth/register', 'auth/verify*', 'auth/resend', 'auth/social/*', 'auth/withdraw', 'shop/*/restock-alert',
            // 외부 PG 콜백과 취소
            'payment/callback/*', 'admin/orders/*/pg-cancel',
            // 백업·복원, 테마 설치, 메일 시험·발송
            'admin/backup*', 'admin/settings/theme/upload', 'admin/settings/smtp-test', 'admin/users/*/resend-verify',
            // AI·네이버·외부 이미지 호출
            'admin/products/naver-search', 'admin/products/import-image', 'admin/products/suggest-category',
            'admin/products/generate-description', 'admin/products/extract-from-image',
            'admin/products/image/*/remove-bg', 'admin/sales/ai-report', 'admin/inquiries/*/suggest-reply',
            'admin/qna/*/suggest-answer',
        ]],
        // 화면은 열고 저장만 막는다
        'demoguard:write' => ['before' => ['admin/settings*', 'admin/schedule*', 'admin/users*', 'auth/profile']],
    ];
}
