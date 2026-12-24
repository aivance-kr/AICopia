<?php

declare(strict_types=1);

namespace App\Filters;

use App\Libraries\SessionAccountGuard;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * 모든 요청에서 로그인 세션을 현재 계정 상태와 맞추는 전역 필터.
 *
 * 게시판처럼 AuthFilter 가 걸리지 않은 화면도 세션의 역할로 권한을 판단하므로
 * (BaseController::checkPermission) 로그인 필수 라우트에만 적용해서는 부족하다.
 */
class AccountStateFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        $error = new SessionAccountGuard()->refresh();

        return $error === null ? null : redirect()->to('/auth/login')->with('error', $error);
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return null;
    }
}
