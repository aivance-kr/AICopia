<?php

declare(strict_types=1);

namespace App\Libraries;

use CodeIgniter\Throttle\Throttler;

/**
 * 문의 폼 스팸 판정 (1단계 방어: 허니팟 · 시간 함정 · 내용 휴리스틱 · rate limit).
 *
 * DB insert / Slack / 이메일 / AI 분류 "전에" 호출한다. 판정은 사유 코드 문자열을 반환하고,
 * 정상이면 null 이다. 사유 코드에는 개인정보 원문을 넣지 않는다.
 */
final class InquirySpamGuard
{
    /** 봇이 채우고 싶어지는 이름의 허니팟 필드 */
    public const HONEYPOT_FIELD = 'website_url';

    /** 서명된 렌더 시각 hidden 필드 */
    public const TOKEN_FIELD = 'form_token';

    /** 렌더 후 이 시간(초) 미만 제출은 봇으로 본다 */
    public const MIN_FILL_SECONDS = 3;

    /** 휴리스틱이 스팸으로 판정하는 최소 신호 개수 (단일 신호로는 절대 버리지 않는다) */
    public const HEURISTIC_THRESHOLD = 3;

    /** IP+이메일 기준 시간당 허용 건수 */
    public const RATE_LIMIT_PER_HOUR = 3;

    private const SINGLE_TOKEN_MIN_LENGTH = 12;

    public function __construct(
        private readonly string $secret,
        private readonly ?Throttler $throttler = null,
    ) {
    }

    /**
     * 앱 암호화 키(HMAC 비밀)와 CI4 throttler 로 구성한 운영용 인스턴스.
     */
    public static function create(): self
    {
        $key = (string) config('Encryption')->key;

        return new self($key !== '' ? $key : self::generatedSecret(WRITEPATH . 'inquiry-token.key'), service('throttler'));
    }

    /** 암호화 키가 없는 서버용 비밀값. 비워 두면 누구나 토큰을 만들 수 있어 한 번 생성해 계속 쓴다. */
    public static function generatedSecret(string $path): string
    {
        $file = fopen($path, 'c+b');
        if ($file === false) {
            throw new \RuntimeException('문의 토큰 비밀값을 저장할 수 없습니다.');
        }

        try {
            flock($file, LOCK_EX);
            $secret = (string) stream_get_contents($file);
            if ($secret === '') {
                $secret = bin2hex(random_bytes(32));
                chmod($path, 0600);
                fwrite($file, $secret);
            }

            return $secret;
        } finally {
            fclose($file);
        }
    }

    /**
     * 폼 렌더 시 hidden 필드에 넣을 서명 토큰 (`타임스탬프.HMAC`).
     */
    public function issueToken(?int $now = null): string
    {
        $ts = (string) ($now ?? time());

        return $ts . '.' . $this->sign($ts);
    }

    /**
     * @param array<string, mixed> $input 제출된 POST 값 (name, email, phone, subject, message, 허니팟, 토큰)
     *
     * @return string|null 스팸이면 사유 코드(`honeypot`, `token_invalid`, `too_fast`, `heuristic:N`, `rate_limit`), 정상이면 null
     */
    public function judge(array $input, string $ip, ?int $now = null): ?string
    {
        $now ??= time();

        if (trim($this->str($input, self::HONEYPOT_FIELD)) !== '') {
            return 'honeypot';
        }

        $tokenReason = $this->checkToken($this->str($input, self::TOKEN_FIELD), $now);
        if ($tokenReason !== null) {
            return $tokenReason;
        }

        $signals = $this->heuristicSignals($input);
        if ($signals >= self::HEURISTIC_THRESHOLD) {
            return 'heuristic:' . $signals;
        }

        if ($this->throttler instanceof Throttler) {
            $key = 'inquiry_' . hash('sha256', $ip . '|' . strtolower(trim($this->str($input, 'email'))));
            if (! $this->throttler->check($key, self::RATE_LIMIT_PER_HOUR, HOUR)) {
                return 'rate_limit';
            }
        }

        return null;
    }

    /**
     * 내용 휴리스틱 신호 개수(0~4).
     *
     * @param array<string, mixed> $input
     */
    public function heuristicSignals(array $input): int
    {
        $name    = trim($this->str($input, 'name'));
        $subject = trim($this->str($input, 'subject'));
        $message = trim($this->str($input, 'message'));
        $phone   = trim($this->str($input, 'phone'));

        $signals = 0;

        // 1) 이름이 공백·한글 없는 12자 이상 단일 영숫자 토큰
        if ($this->isSingleAlnumToken($name)) {
            $signals++;
        }

        // 2) 제목 또는 내용이 공백 없는 12자 이상 단일 영숫자 토큰
        if ($this->isSingleAlnumToken($subject) || $this->isSingleAlnumToken($message)) {
            $signals++;
        }

        // 3) 연락처가 있는데 한국 번호 형식이 아님
        if ($phone !== '' && ! $this->isKoreanPhone($phone)) {
            $signals++;
        }

        // 4) 이름·제목·내용 어디에도 한글과 공백이 없음
        $none = true;
        foreach ([$name, $subject, $message] as $text) {
            if (preg_match('/\p{Hangul}|\s/u', $text) === 1) {
                $none = false;
                break;
            }
        }
        if ($none) {
            $signals++;
        }

        return $signals;
    }

    private function checkToken(string $token, int $now): ?string
    {
        $parts = explode('.', $token);
        if (count($parts) !== 2 || ! ctype_digit($parts[0]) || $parts[1] === '') {
            return 'token_invalid';
        }

        if (! hash_equals($this->sign($parts[0]), $parts[1])) {
            return 'token_invalid';
        }

        return ($now - (int) $parts[0]) < self::MIN_FILL_SECONDS ? 'too_fast' : null;
    }

    private function sign(string $timestamp): string
    {
        return hash_hmac('sha256', 'inquiry:' . $timestamp, $this->secret);
    }

    private function isSingleAlnumToken(string $text): bool
    {
        return strlen($text) >= self::SINGLE_TOKEN_MIN_LENGTH && preg_match('/^[A-Za-z0-9]+$/', $text) === 1;
    }

    /**
     * 한국 번호 형식: 01x, 02, 0xx 지역번호, 050x/070/080, +82 국제 표기.
     */
    private function isKoreanPhone(string $phone): bool
    {
        $compact = preg_replace('/[\s\-().]/', '', $phone) ?? '';

        if (str_starts_with($compact, '+82')) {
            $compact = '0' . ltrim(substr($compact, 3), '0');
        }

        return preg_match('/^0(1[016789]|2|[3-6][1-5]|50\d|70|80)\d{6,8}$/', $compact) === 1;
    }

    /**
     * @param array<string, mixed> $input
     */
    private function str(array $input, string $key): string
    {
        $value = $input[$key] ?? '';

        return is_scalar($value) ? (string) $value : '';
    }
}
