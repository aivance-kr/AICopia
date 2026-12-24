<?php

declare(strict_types=1);

namespace App\Filters;

use App\Libraries\FrameBridge;
use App\Libraries\SessionAccountGuard;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * 로그인 여부 및 권한 확인 필터
 * 사용법: $routes->group('', ['filter' => 'auth:member'], ...)
 *        $routes->group('', ['filter' => 'auth:admin'], ...)
 */
class AuthFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        $session      = session();
        $isLoggedIn   = (bool) $session->get('user_id');
        $requiredRole = $arguments[0] ?? 'member';

        if (! $isLoggedIn) {
            // 이니시스·나이스페이 결제 레이어(iframe) 안에서 로드되면 SameSite=Lax
            // 세션 쿠키가 안 실려 로그인 상태가 비어 보인다 — 로그인 화면으로
            // 튕기지 말고 최상위 창을 같은 URL로 이동시키는 탈출 페이지를 준다.
            if (FrameBridge::isFramed($request)) {
                return service('response')->setBody(FrameBridge::render((string) current_url(true)));
            }

            session()->setFlashdata('redirect_url', current_url());
            return redirect()->to('/auth/login')->with('error', '로그인이 필요합니다.');
        }

        // 탈퇴·비활성·권한 회수가 이미 로그인한 세션에도 바로 적용되게 한다.
        // 전역 AccountStateFilter 가 먼저 맞추지만, 권한 판정이 전역 필터 설정에
        // 의존하지 않도록 여기서도 확인한다.
        $error = new SessionAccountGuard()->refresh();
        if ($error !== null) {
            return redirect()->to('/auth/login')->with('error', $error);
        }

        if ($requiredRole === 'admin' && $session->get('user_role') !== 'admin') {
            return redirect()->back()->with('error', '접근 권한이 없습니다.');
        }

        return null;
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return null;
    }
}
