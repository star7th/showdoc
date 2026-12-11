<?php

namespace App\Common\Helper;

/**
 * 简单限流器实现（开源版无 Redis 依赖，基于 Runtime 文件计数器）。
 *
 * 与 McpHandler::perMinuteAllow 同口径：文件不可写时不拦截（降级放行）。
 * 当前提供「自定义时间窗口计数器」能力（windowIncr / windowCount / windowReset
 * 三件套），供「N 秒内最多 M 次」类限流使用（如项目密码错误尝试频控）；
 * 键由调用方自行保证粒度（如 item_pwd_{itemId}_{ip}）。
 *
 * 窗口过期通过文件 mtime 承载：windowIncr 时把 mtime 推到窗口截止时间，
 * windowCount 发现 mtime 已过期即视为计数归零并顺手删除计数文件。
 */
class Limiter
{
    private function counterDir(): string
    {
        $dir = dirname(__DIR__, 2) . '/Runtime/RateLimit';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        return $dir;
    }

    private function counterFile(string $key): string
    {
        return $this->counterDir() . '/' . md5($key) . '.cnt';
    }

    /**
     * 窗口计数 +1，并续期窗口到期时间。
     *
     * @return int 当前计数；文件不可写时返回 0（降级放行）
     */
    public function windowIncr(string $key, int $seconds): int
    {
        $file = $this->counterFile($key);
        $fh = @fopen($file, 'c+');
        if (!$fh) {
            return 0;
        }
        try {
            flock($fh, LOCK_EX);
            $count = (int) stream_get_contents($fh) + 1;
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, (string) $count);
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
        @touch($file, time() + $seconds);
        return $count;
    }

    /** 读取窗口计数；窗口过期或文件不可读时返回 0 */
    public function windowCount(string $key): int
    {
        $file = $this->counterFile($key);
        if (!is_file($file)) {
            return 0;
        }
        // 过期窗口直接清零（mtime 承载窗口截止时间）
        if ((int) @filemtime($file) < time()) {
            @unlink($file);
            return 0;
        }
        return (int) @file_get_contents($file);
    }

    /** 清零窗口计数（如密码验证成功时） */
    public function windowReset(string $key): void
    {
        @unlink($this->counterFile($key));
    }
}
