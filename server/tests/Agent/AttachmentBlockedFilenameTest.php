<?php

namespace Tests\Agent;

use PHPUnit\Framework\TestCase;
use App\Model\Attachment;

/**
 * 上传黑名单测试（.phar 等缺口修复）
 *
 * 规则：普通用户只传白名单；管理员可传白名单外文件但同样过黑名单；黑名单对所有人硬拦。
 */
class AttachmentBlockedFilenameTest extends TestCase
{
    /** @dataProvider blockedProvider */
    public function testBlocked(string $name): void
    {
        $this->assertTrue(Attachment::isBlockedFilename($name), "应拦截: {$name}");
    }

    /** @dataProvider allowedProvider */
    public function testAllowed(string $name): void
    {
        $this->assertFalse(Attachment::isBlockedFilename($name), "不应拦截: {$name}");
    }

    public static function blockedProvider(): array
    {
        return [
            'phar' => ['shell.phar'],
            'php upper' => ['shell.PHP'],
            'php-s prefix' => ['shell.php-s'],
            'php12 prefix' => ['shell.php12'],
            'double ext' => ['shell.phar.jpg'],
            'trailing dot' => ['shell.phar.'],
            'mixed case phar' => ['shell.pHar'],
            // 现有「任一扩展名命中即拦」语义：shell.phar.txt 提取出 .phar 和 .txt，命中即拦（保持现状）
            'phar txt (现状即拦)' => ['shell.phar.txt'],
            'user ini' => ['shell.user.ini'],
            'htconfig' => ['.htconfig'],
        ];
    }

    public static function allowedProvider(): array
    {
        return [
            'jpg' => ['photo.jpg'],
            'png' => ['photo.png'],
            'zip' => ['archive.zip'],
        ];
    }

    public function testNonExecutableNamesAreNotBlocked()
    {
        // 负例：这些不该被误伤
        foreach (['photo.jpg', 'notes.user.ini.txt', 'user.ini', 'xuser.ini', 'phpnotes.txt'] as $name) {
            $this->assertFalse(Attachment::isBlockedFilename($name), "不应拦截: {$name}");
        }
    }
}
