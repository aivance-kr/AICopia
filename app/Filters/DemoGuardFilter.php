<?php

declare(strict_types=1);

namespace App\Filters;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Demo;

/**
 * 데모 모드에서 가입·소셜 로그인·메일·AI·백업·설정 변경 경로를 관리자에게도 막는다. 대상 경로는 Config\Filters 에 둔다.
 * 인자 `write` 를 주면 화면(GET)은 열어 두고 저장 요청만 막는다.
 */
class DemoGuardFilter implements FilterInterface
{
    public const string MESSAGE = '데모 사이트에서는 사용할 수 없는 기능입니다.';

    public function before(RequestInterface $request, $arguments = null)
    {
        if (! config(Demo::class)->enabled) {
            return null;
        }

        $isRead = in_array(strtoupper((string) $request->getMethod()), ['GET', 'HEAD'], true);
        if ($isRead && in_array('write', $arguments ?? [], true)) {
            return null;
        }

        $response = service('response')->setStatusCode(403);
        // 화면 이동이 아닌 fetch 요청은 Accept 에 text/html 을 넣지 않는다
        if (str_contains($request->getHeaderLine('Accept'), 'text/html')) {
            return $response->setBody(view('errors/demo_blocked', ['message' => self::MESSAGE]));
        }

        return $response->setJSON([
            'success' => false,
            'message' => self::MESSAGE,
            'error'   => self::MESSAGE, // 관리자 화면의 fetch 는 error 를 읽어 보여 준다
            'csrf'    => csrf_hash(),
        ]);
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return null;
    }
}
