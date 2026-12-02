<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

class LoginThrottleService
{
    public const int MAX_ACCOUNT_ATTEMPTS = 5;

    public const int MAX_IP_ATTEMPTS = 30;

    public const int LOCK_SECONDS = 900; // 15 menit

    public function lockVersion(?int $userId): int
    {
        if ($userId === null) {
            return 0;
        }

        /** @var int|numeric-string $version */
        $version = Cache::get("user_lock_version:{$userId}", 0);

        return (int) $version;
    }

    public function isLocked(string $login, string $ip, ?int $userId = null): bool
    {
        return $this->ipAttempts($ip) >= self::MAX_IP_ATTEMPTS
            || $this->accountAttempts($login, $ip, $userId) >= self::MAX_ACCOUNT_ATTEMPTS;
    }

    public function recordFailure(string $login, string $ip, ?int $userId = null): void
    {
        RateLimiter::hit($this->ipKey($ip), self::LOCK_SECONDS);
        RateLimiter::hit($this->accountKey($login, $ip, $userId), self::LOCK_SECONDS);
    }

    public function clearAccountFailures(string $login, string $ip, int $userId): void
    {
        RateLimiter::clear($this->accountKey($login, $ip, $userId));
    }

    public function unlockUser(int $userId): int
    {
        $versionKey = "user_lock_version:{$userId}";
        Cache::add($versionKey, 0);

        return (int) Cache::increment($versionKey);
    }

    public function accountAttempts(string $login, string $ip, ?int $userId = null): int
    {
        return RateLimiter::attempts($this->accountKey($login, $ip, $userId));
    }

    public function ipAttempts(string $ip): int
    {
        return RateLimiter::attempts($this->ipKey($ip));
    }

    private function accountKey(string $login, string $ip, ?int $userId): string
    {
        if ($userId !== null) {
            return "login_fail:user:{$userId}:{$ip}:v{$this->lockVersion($userId)}";
        }

        return 'login_fail:unknown:'.mb_strtolower(trim($login)).":{$ip}";
    }

    private function ipKey(string $ip): string
    {
        return "login_ip:{$ip}";
    }
}
