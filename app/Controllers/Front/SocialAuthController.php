<?php

declare(strict_types=1);

namespace App\Controllers\Front;

use App\Controllers\BaseController;
use App\Exceptions\SocialEmailNotVerifiedException;
use App\Exceptions\SocialLinkRefusedException;
use App\Libraries\GradeService;
use App\Libraries\OAuth\OAuthFactory;
use App\Models\CartModel;
use App\Models\UserModel;

class SocialAuthController extends BaseController
{
    /** 앱 키(client_id·client_secret)가 비어 있는 제공자를 눌렀을 때 */
    private const string ERROR_NOT_CONFIGURED = '해당 소셜 로그인은 아직 사용할 수 없습니다. 관리자에게 문의해주세요.';

    /** 관리자가 비활성화한 제공자를 눌렀을 때 */
    private const string ERROR_DISABLED = '현재 사용할 수 없는 로그인 방식입니다.';

    private readonly UserModel $userModel;

    public function __construct()
    {
        $this->userModel = new UserModel();
    }

    /**
     * 소셜 로그인 시작 — 제공자 OAuth 페이지로 리다이렉트
     * GET /auth/social/{provider}
     */
    public function redirect(string $provider): \CodeIgniter\HTTP\RedirectResponse
    {
        // 로그인 화면에서 세팅된 redirect_url flashdata가 제공자 왕복(외부 리다이렉트)
        // 뒤 콜백까지 살아있도록 이 서버를 거치는 요청마다 수명을 연장한다.
        session()->keepFlashdata('redirect_url');

        if (! in_array($provider, OAuthFactory::supported())) {
            return redirect()->to('/auth/login')->with('error', '지원하지 않는 로그인 방식입니다.');
        }

        // 관리자가 꺼둔 제공자 — 로그인 화면에서 버튼만 감추면 URL 직접 접근은 그대로 뚫린다
        if (! $this->isProviderEnabled($provider)) {
            return redirect()->to('/auth/login')->with('error', self::ERROR_DISABLED);
        }

        $oauth = OAuthFactory::make($provider);

        // 앱 키가 비어 있으면 사이트를 벗어나기 전에 막는다. 그대로 보내면 제공자가
        // 자기 오류 페이지(네이버: `client_id is missing`)로 되돌려 원인을 알 수 없다.
        if (! $oauth->isConfigured()) {
            log_message(
                'error',
                "[OAuth] {$provider} 앱 키가 설정되지 않았습니다. .env 의 oauth.{$provider}.client_id / client_secret 을 확인하세요.",
            );

            return redirect()->to('/auth/login')->with('error', self::ERROR_NOT_CONFIGURED);
        }

        // CSRF 대용 state 값 생성
        $state = bin2hex(random_bytes(16));
        session()->set('oauth_state', $state);
        session()->set('oauth_provider', $provider);

        return redirect()->to($oauth->getAuthUrl($state));
    }

    /**
     * 관리자 설정(/admin/settings/oauth)에서 해당 제공자가 켜져 있는지 — 기본값은 활성
     */
    private function isProviderEnabled(string $provider): bool
    {
        $settings = $this->viewData['settings'] ?? [];

        return ($settings["oauth_enabled_{$provider}"] ?? '1') === '1';
    }

    /**
     * 소셜 로그인 콜백 처리
     * GET /auth/social/{provider}/callback
     */
    public function callback(string $provider): \CodeIgniter\HTTP\RedirectResponse
    {
        session()->keepFlashdata('redirect_url');

        $code  = $this->request->getGet('code');
        $state = $this->request->getGet('state');
        $error = $this->request->getGet('error');

        // 사용자가 취소
        if ($error) {
            return redirect()->to('/auth/login')->with('error', '소셜 로그인이 취소되었습니다.');
        }

        // state 검증 (CSRF 방지)
        //
        // 양쪽 값의 "존재"를 먼저 강제한다 — 단순 `!==` 비교만 하면 쿼리에도 세션에도
        // state 가 없을 때 null !== null 이 false 라 그대로 통과한다. 정상 플로우 완료 후
        // oauth_state 를 지우므로 대부분의 세션이 그 상태다. (이슈 #121)
        $expectedState    = session()->get('oauth_state');
        $expectedProvider = session()->get('oauth_provider');

        if (
            ! $code
            || ! is_string($state) || $state === ''
            || ! is_string($expectedState) || $expectedState === ''
            || ! hash_equals($expectedState, $state)
            || $provider !== $expectedProvider
        ) {
            return redirect()->to('/auth/login')->with('error', '잘못된 요청입니다. 다시 시도해주세요.');
        }

        session()->remove(['oauth_state', 'oauth_provider']);

        try {
            $oauth   = OAuthFactory::make($provider);
            $token   = $oauth->getToken($code);

            if (! $token) {
                return redirect()->to('/auth/login')->with('error', '인증 토큰을 가져오지 못했습니다.');
            }

            $profile = $oauth->getProfile($token);

            if (! $profile) {
                return redirect()->to('/auth/login')->with('error', '사용자 정보를 가져오지 못했습니다.');
            }

        } catch (\Throwable $e) {
            log_message('error', '[SocialAuth] ' . $e->getMessage());
            return redirect()->to('/auth/login')->with('error', '소셜 로그인 중 오류가 발생했습니다.');
        }

        try {
            $user = $this->findOrCreateUser($provider, $profile, $token);
        } catch (SocialEmailNotVerifiedException $e) {
            log_message('warning', '[SocialAuth] ' . $e->getMessage());

            return redirect()->to('/auth/login')->with(
                'error',
                '이 소셜 계정의 이메일이 확인되지 않아 기존 계정과 연결할 수 없습니다. '
                . '기존 계정의 이메일·비밀번호로 로그인해주세요.',
            );
        } catch (SocialLinkRefusedException $e) {
            log_message('warning', '[SocialAuth] ' . $e->getMessage());

            return redirect()->to('/auth/login')->with(
                'error',
                '이 계정은 소셜 로그인으로 연결할 수 없습니다. 이메일·비밀번호로 로그인해주세요.',
            );
        }

        if (! $user) {
            return redirect()->to('/auth/login')->with('error', '계정 처리 중 오류가 발생했습니다.');
        }

        if (! $user['is_active']) {
            return redirect()->to('/auth/login')->with('error', '비활성화된 계정입니다.');
        }

        // 로그인 세션 등록
        session()->set([
            'user_id'       => $user['id'],
            'user_nickname' => $user['nickname'],
            'user_role'     => $user['role'],
            'user_grade'    => $user['grade'] ?? 'bronze',
        ]);

        $this->userModel->updateLastLogin((int) $user['id']);

        // 비로그인 세션 카트를 DB 카트로 병합
        new CartModel()->mergeAndClear((int) $user['id']);

        return redirect()->to(session()->getFlashdata('redirect_url') ?? '/');
    }

    /**
     * 소셜 ID로 기존 유저 찾기, 없으면 자동 가입
     */
    /**
     * @param  array<string, mixed>      $profile
     * @return array<string, mixed>|null
     */
    private function findOrCreateUser(string $provider, array $profile, string $token): ?array
    {
        // 1. 같은 소셜 제공자 + ID로 기존 가입 확인
        $user = $this->userModel
            ->where('social_provider', $provider)
            ->where('social_id', $profile['social_id'])
            ->first();

        if ($user) {
            // 토큰 및 아바타 갱신 + 아직 비어 있는 프로필 항목 채우기
            $this->userModel->update($user['id'], [
                'social_token' => $token,
                'avatar'       => $profile['avatar'],
            ] + $this->fillableProfileFields($user, $profile));
            return $this->userModel->find($user['id']);
        }

        // 2. 같은 이메일로 일반 가입된 계정 있으면 소셜 연동
        //
        // 제공자가 이메일 소유를 검증했다고 명시한 경우에만 붙인다. 그렇지 않으면
        // 제공자에 남의 이메일을 설정한 것만으로 그 계정을 가져갈 수 있다. 이 앱의
        // 로컬 가입도 인증 메일로 소유를 증명받으므로 기준을 맞춘다. (이슈 #137)
        // 관리자 계정은 검증된 이메일이라도 자동으로 붙이지 않는다.
        if (! empty($profile['email']) && ($profile['email_verified'] ?? false) === true) {
            $existing = $this->userModel->where('email', $profile['email'])->first();
            if ($existing) {
                if ($existing['role'] === 'admin') {
                    throw new SocialLinkRefusedException($provider, (int) $existing['id']);
                }

                $this->userModel->update($existing['id'], [
                    'social_provider' => $provider,
                    'social_id'       => $profile['social_id'],
                    'social_token'    => $token,
                    'avatar'          => $profile['avatar'],
                ] + $this->fillableProfileFields($existing, $profile));
                return $this->userModel->find($existing['id']);
            }
        }

        // 검증되지 않은 이메일이 기존 계정과 겹치면 연동도 신규 생성도 할 수 없다.
        // (users.email 이 UNIQUE 라 3번에서 어차피 실패한다 — 원인을 분명히 알린다.)
        if (! empty($profile['email']) && $this->userModel->where('email', $profile['email'])->first()) {
            throw new SocialEmailNotVerifiedException($provider, (string) $profile['email']);
        }

        // 3. 신규 유저 자동 생성
        $nickname = $this->resolveNickname($profile['nickname']);
        $email    = $profile['email'] ?? $provider . '_' . $profile['social_id'] . '@social.local';

        $id = $this->userModel->insert([
            'username'        => $email,
            'email'           => $email,
            'password'        => null,  // 소셜 전용 계정
            'nickname'        => $nickname,
            'role'            => 'member',
            'social_provider' => $provider,
            'social_id'       => $profile['social_id'],
            'social_token'    => $token,
            'avatar'          => $profile['avatar'],
            'is_active'       => 1,
            // 제공자가 동의받아 내려준 항목 (없으면 null)
            'phone'    => $profile['phone']    ?? null,
            'gender'   => $profile['gender']   ?? null,
            'birthday' => $profile['birthday'] ?? null,
        ]);

        if (! $id) {
            return null;
        }

        // 소셜 로그인 신규 가입 즉시 보너스 지급
        try {
            $settings = cache()->get('site_settings') ?? [];
            new GradeService()->awardSignupBonus((int) $id, $settings);
        } catch (\Throwable $e) {
            log_message('error', 'GradeService::awardSignupBonus (social) failed: ' . $e->getMessage());
        }

        return $this->userModel->find($id);
    }

    /**
     * 제공자가 준 프로필 항목 중 "계정에 아직 비어 있는" 것만 골라 갱신 페이로드로 만든다.
     *
     * 소셜 값으로 무조건 덮어쓰면 사용자가 마이페이지에서 직접 고친 값이 로그인할 때마다
     * 되돌아간다. 반대로 아예 쓰지 않으면 이 기능이 없던 시절 가입한 계정은 영영 빈 칸이다.
     *
     * @param  array<string, mixed> $user    DB 에 저장된 현재 회원 행
     * @param  array<string, mixed> $profile 제공자 프로필
     * @return array<string, mixed>
     */
    private function fillableProfileFields(array $user, array $profile): array
    {
        $payload = [];

        foreach (['phone', 'gender', 'birthday'] as $field) {
            $incoming = $profile[$field] ?? null;

            if ($incoming === null || $incoming === '') {
                continue;
            }

            $current = $user[$field] ?? null;

            if ($current === null || $current === '') {
                $payload[$field] = $incoming;
            }
        }

        return $payload;
    }

    /**
     * 닉네임 중복 시 숫자 접미사 추가
     */
    private function resolveNickname(string $nickname): string
    {
        $base    = mb_substr($nickname, 0, 18);
        $attempt = $base;
        $i       = 2;

        while ($this->userModel->where('nickname', $attempt)->countAllResults() > 0) {
            $attempt = $base . $i;
            $i++;
        }

        return $attempt;
    }
}
