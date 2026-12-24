<?php

declare(strict_types=1);

namespace App\Libraries;

use CodeIgniter\Cache\CacheInterface;

/**
 * 비밀번호 확인 시도 횟수 제한.
 *
 * 비밀번호를 확인하기 **전에** attempt() 로 한 번을 먼저 소모하고, 맞았을 때만
 * clear()/release() 로 되돌린다. 확인한 뒤에 실패를 세면 동시에 보낸 요청이
 * 모두 "아직 한도 전"으로 통과한다. 캐시의 읽기→쓰기도 같은 이유로 MySQL
 * 이름 잠금 안에서 수행한다.
 */
final readonly class AttemptLimiter
{
    private CacheInterface $cache;

    /**
     * @param string $scope   용도 구분(예: 'login') — 영문·숫자·밑줄만
     * @param int    $max     기간 안에 허용하는 시도 횟수
     * @param int    $seconds 첫 시도부터 횟수를 유지하는 시간(초)
     */
    public function __construct(
        private string $scope,
        private int $max,
        private int $seconds,
        ?CacheInterface $cache = null,
    ) {
        $this->cache = $cache ?? service('cache');
    }

    /**
     * 방문자마다 다른 공인 IP 인지. 프록시 설정(App::$proxyIPs)이 없는 서버는 모든
     * 방문자가 프록시의 사설 IP 로 보여, IP 단독 제한을 걸면 전체 로그인이 막힌다.
     */
    public static function isPublicIp(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    /** 시도 1회를 소모한다. 이미 한도에 닿았으면 false. */
    public function attempt(string $subject, ?int $now = null): bool
    {
        $now ??= time();

        return $this->locked($subject, function (string $key) use ($now): bool {
            $state = $this->read($key, $now) ?? ['count' => 0, 'expires_at' => $now + $this->seconds];

            if ($state['count'] >= $this->max) {
                return false;
            }

            $state['count']++;

            // 기록하지 못하면 제한이 없는 것과 같으므로 통과시키지 않는다.
            return $this->cache->save($key, $state, $state['expires_at'] - $now);
        });
    }

    /** 소모한 시도 1회를 돌려준다. */
    public function release(string $subject, ?int $now = null): void
    {
        $now ??= time();

        $this->locked($subject, function (string $key) use ($now): bool {
            $state = $this->read($key, $now);
            if ($state === null) {
                return true;
            }

            $state['count'] = max(0, $state['count'] - 1);

            return $this->cache->save($key, $state, $state['expires_at'] - $now);
        });
    }

    /** 횟수를 처음으로 되돌린다. */
    public function clear(string $subject): void
    {
        $this->cache->delete($this->key($subject));
    }

    /** 캐시 키에는 예약 문자를 쓸 수 없고 IP·이메일을 그대로 남기지 않도록 해시한다. */
    private function key(string $subject): string
    {
        return 'attempt_' . $this->scope . '_' . hash('sha256', $subject);
    }

    /** @return array{count: int, expires_at: int}|null 기간이 지났거나 기록이 없으면 null */
    private function read(string $key, int $now): ?array
    {
        $state = $this->cache->get($key);

        if (! is_array($state) || ! isset($state['count'], $state['expires_at']) || (int) $state['expires_at'] <= $now) {
            return null;
        }

        return ['count' => (int) $state['count'], 'expires_at' => (int) $state['expires_at']];
    }

    /**
     * 같은 대상의 갱신을 한 번에 하나씩만 실행한다. 잠금을 얻지 못하면 false.
     *
     * @param \Closure(string): bool $callback
     */
    private function locked(string $subject, \Closure $callback): bool
    {
        $key  = $this->key($subject);
        $name = 'attempt_' . substr(hash('sha256', $key), 0, 40);
        $db   = db_connect();

        $row = $db->query('SELECT GET_LOCK(?, 3) AS acquired', [$name])->getRowArray();
        if ((int) ($row['acquired'] ?? 0) !== 1) {
            log_message('warning', "시도 횟수 잠금 획득 실패: scope={$this->scope}");

            return false;
        }

        try {
            return $callback($key);
        } finally {
            $db->query('SELECT RELEASE_LOCK(?)', [$name]);
        }
    }
}
