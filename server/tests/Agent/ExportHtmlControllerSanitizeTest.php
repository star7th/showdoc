<?php

namespace Tests\Agent;

use PHPUnit\Framework\TestCase;

/**
 * ExportHtmlController 导出 HTML 净化测试（G3e，补「中 A」缺口）
 *
 * ExportHtmlController::sanitizeHtml() 把 <pre>…</pre> 段切出原样放回、
 * 只对其余部分做兜底过滤（sanitizeHtmlSegment）。此前没有任何用例守着
 * 这一层：把 ExportHtmlController.php 换回 HEAD 版（去掉 pre 拆分）时
 * tests/Agent 全绿，修复被静默撤销也不会红。
 *
 * 本测试真正调用导出 HTML 的那段逻辑：先过共享净化器
 * MarkdownSanitizer::sanitizeRenderedHtml（与控制器 281-286 行一致），
 * 再反射调用 sanitizeHtml()。撤销 pre 拆分（代码示例文本里的
 * onerror/&lt;style&gt; 字样被改坏）或撤销 script 删除时都会变红。
 */
class ExportHtmlControllerSanitizeTest extends TestCase
{
    /**
     * 复刻 ExportHtmlController::export() 的净化口径：
     * sanitizeRenderedHtml → $this->sanitizeHtml()
     */
    private function sanitizeForHtmlExport(string $html): string
    {
        require_once __DIR__ . '/../../app/Common/Helper/MarkdownSanitizer.php';
        require_once __DIR__ . '/../../app/Api/Controller/ExportHtmlController.php';

        $html = \App\Common\Helper\MarkdownSanitizer::sanitizeRenderedHtml($html);

        $controller = new \App\Api\Controller\ExportHtmlController();
        $method = new \ReflectionMethod(\App\Api\Controller\ExportHtmlController::class, 'sanitizeHtml');
        $method->setAccessible(true);

        return (string) $method->invoke($controller, $html);
    }

    /** 代码块里的 <style> 示例：导出 HTML 产物中保留为转义文本 */
    public function testCodeBlockStyleExamplePreservedAsTextInHtmlExport(): void
    {
        $out = $this->sanitizeForHtmlExport(
            '<p>before</p><pre><code><style>body{color:red}</style></code></pre><p>after</p>'
        );
        // 不得以真标签形态出现（防浏览器当样式解析），但示例文本要完整保留
        $this->assertStringNotContainsString('<style', $out);
        $this->assertStringContainsString('&lt;style&gt;body{color:red}&lt;/style&gt;', $out);
        $this->assertStringContainsString('<pre><code>', $out);
        $this->assertStringContainsString('before', $out);
        $this->assertStringContainsString('after', $out);
    }

    /** 代码块里的 onerror 示例：导出 HTML 产物中完整保留为文本（G3d 中 3 的关键断言） */
    public function testCodeBlockOnErrorExamplePreservedAsTextInHtmlExport(): void
    {
        $out = $this->sanitizeForHtmlExport(
            '<p>a</p><pre><code><img src=x onerror=alert(9)></code></pre><p>b</p>'
        );
        // 不得以真标签形态出现，但示例文本要完整保留（HEAD 版会把 onerror 段改坏）
        $this->assertStringContainsString('&lt;img src=x onerror=alert(9)&gt;', $out);
        $this->assertStringContainsString('a', $out);
        $this->assertStringContainsString('b', $out);
    }

    /** 代码块外的 <script>：导出 HTML 产物中必须连内容一起删除 */
    public function testScriptOutsideCodeBlockRemovedInHtmlExport(): void
    {
        $out = $this->sanitizeForHtmlExport(
            '<p>a</p><script>alert("HTMLEXPORTXSS")</script><p>b</p>'
        );
        $this->assertStringNotContainsString('<script', $out);
        $this->assertStringNotContainsString('HTMLEXPORTXSS', $out);
        $this->assertStringContainsString('a', $out);
        $this->assertStringContainsString('b', $out);
    }
}
