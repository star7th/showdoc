<?php

namespace Tests\Agent;

use PHPUnit\Framework\TestCase;

/**
 * Word 导出净化测试（G3，返工版）
 *
 * ExportController::word() 曾把 Parsedown 渲染 + htmlspecialchars_decode
 * 之后的页面 HTML 直接拼进 Word 文档，是全站唯一不过
 * MarkdownSanitizer::sanitizeRenderedHtml 的导出路径。
 *
 * 本测试不再复刻管线，而是通过反射直接调用 ExportController::
 * renderPageHtmlForExport()——word() 与 renderCatalogPages() 的两处拼接点
 * 调用的正是这个方法。修复被撤销（方法内去掉净化器）时本测试会变红，
 * 具备防回退能力。
 */
class ExportWordSanitizeTest extends TestCase
{
    /**
     * 通过反射调用控制器真实的导出渲染管线
     */
    private function renderViaController(string $pageContent): string
    {
        if (!class_exists('Parsedown')) {
            require_once __DIR__ . '/../../app/Common/Vendor/Parsedown.php';
        }
        require_once __DIR__ . '/../../app/Api/Controller/ExportController.php';

        $controller = new \App\Api\Controller\ExportController();
        $method = new \ReflectionMethod(\App\Api\Controller\ExportController::class, 'renderPageHtmlForExport');
        $method->setAccessible(true);

        return (string) $method->invoke($controller, new \Parsedown(), $pageContent);
    }

    /** 用 FileHelper 的真实 Word 模板骨架拼接（模板头不经过净化）。
     *  不再自拼骨架：此前手写的 border-collapse 断言是自拼自验，无保护作用。 */
    private function buildWordDoc(string $pageHtml): string
    {
        require_once __DIR__ . '/../../app/Common/Helper/FileHelper.php';

        return \App\Common\Helper\FileHelper::wrapWordDocument($pageHtml);
    }

    public function testWordDocStripsMaliciousContent(): void
    {
        $malicious = implode("\n", [
            '<script>/* RAWSCRIPT01 */</script>',
            '<img src=x onerror=alert(1) alt=IMGPAYLOAD>',
            '[link](javascript:alert(1))',
            '<div style="background-image:url(http://evil.example/beacon?o=css)">STYLEBLOCK</div>',
            '<iframe src="http://evil.example/beacon?o=iframe"></iframe>',
            '<style>body { background: url(http://evil.example/beacon?o=pagstyle); }</style>',
        ]);

        $pageHtml = $this->renderViaController($malicious);
        $doc = $this->buildWordDoc($pageHtml);

        $this->assertStringNotContainsString('<script', $doc);
        $this->assertStringNotContainsString('RAWSCRIPT01', $doc);
        $this->assertStringNotContainsString('onerror', $doc);
        $this->assertStringNotContainsString('javascript:', $doc);
        $this->assertStringNotContainsString('<iframe', $doc);
        $this->assertStringNotContainsString('beacon?o=iframe', $doc);
        // 页面里的 <style> 整块（连 CSS 文本）都被移除，不留文本残留（模板头里的 style 不在此口径内）
        $this->assertStringNotContainsString('<style', $pageHtml);
        $this->assertStringNotContainsString('</style>', $pageHtml);
        $this->assertStringNotContainsString('beacon?o=pagstyle', $doc);
        $this->assertStringNotContainsString('display:none', $doc);
    }

    public function testWordDocKeepsTemplateStyleAndLegitContent(): void
    {
        $legit = implode("\n", [
            '# 标题',
            '| 列A | 列B |',
            '|-----|-----|',
            '| a1 | b1 |',
            '```php',
            'echo "hello world";',
            '```',
            '![logo](http://example.com/logo.png)',
            '[普通链接](https://example.com/page)',
        ]);

        $doc = $this->buildWordDoc($this->renderViaController($legit));

        // 导出模板自己的样式头不在净化范围内（模板在 FileHelper::outputWord 拼接，净化之后）
        $this->assertStringContainsString('border-collapse: collapse', $doc);
        // 排版标签与合法内容保留
        $this->assertStringContainsString('<h1>', $doc);
        $this->assertStringContainsString('<table>', $doc);
        $this->assertStringContainsString('hello world', $doc);
        $this->assertStringContainsString('http://example.com/logo.png', $doc);
        $this->assertStringContainsString('https://example.com/page', $doc);
    }

    public function testUnsafeUrlReplacedWithHash(): void
    {
        $html = $this->renderViaController('[x](javascript:alert(1))');
        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertStringContainsString('href="#"', $html);
    }
}
