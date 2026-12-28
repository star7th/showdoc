<?php

namespace Tests\Agent;

use PHPUnit\Framework\TestCase;

/**
 * MarkdownSanitizer::sanitizeRenderedHtml 整块移除测试（G3 返工）
 *
 * <style>/<script>/<svg> 等危险标签对必须连内容一起删除：
 * - script/svg 内容是可执行载荷或可含外联引用；
 * - style 内容是 CSS 文本，任何消费方（页面渲染 / 导出 HTML / 导出 Word）
 *   都不应把它显示为可见正文（此前只删标签留下 CSS 文本的回归）。
 */
class MarkdownSanitizerStripTest extends TestCase
{
    private function sanitize(string $html): string
    {
        require_once __DIR__ . '/../../app/Common/Helper/MarkdownSanitizer.php';

        return \App\Common\Helper\MarkdownSanitizer::sanitizeRenderedHtml($html);
    }

    public function testStyleBlockRemovedWithContent(): void
    {
        $html = '<p>before</p><style>body { background: url(http://evil.example/beacon?o=style); } .hide { display:none; }</style><p>after</p>';
        $out = $this->sanitize($html);
        $this->assertStringNotContainsString('<style', $out);
        $this->assertStringNotContainsString('</style>', $out);
        $this->assertStringNotContainsString('beacon?o=style', $out);
        $this->assertStringNotContainsString('display:none', $out);
        $this->assertStringContainsString('before', $out);
        $this->assertStringContainsString('after', $out);
    }

    public function testScriptBlockRemovedWithContent(): void
    {
        $out = $this->sanitize('<p>a</p><script>alert("RAWSCRIPT02")</script><p>b</p>');
        $this->assertStringNotContainsString('<script', $out);
        $this->assertStringNotContainsString('RAWSCRIPT02', $out);
        $this->assertStringContainsString('a', $out);
        $this->assertStringContainsString('b', $out);
    }

    public function testSvgBlockRemovedWithContent(): void
    {
        $out = $this->sanitize('<p>a</p><svg width="10"><text>SVGPAYLOAD</text></svg><p>b</p>');
        $this->assertStringNotContainsString('<svg', $out);
        $this->assertStringNotContainsString('SVGPAYLOAD', $out);
        $this->assertStringContainsString('a', $out);
        $this->assertStringContainsString('b', $out);
    }

    public function testUnclosedStyleTagRemoved(): void
    {
        // 未闭合的 <style> 只能删标签本身，无法确定内容边界（继续吞到文档末尾
        // 会误伤正文）；已闭合形态由 testStyleBlockRemovedWithContent 覆盖
        $out = $this->sanitize('<style>body{color:red}');
        $this->assertStringNotContainsString('<style', $out);
    }

    /** G3c：代码块（<pre><code>）保护——代码示例以文本形式完整保留 */
    public function testCodeBlockStyleExampleKept(): void
    {
        // 输入口径与真实管线一致：Parsedown 渲染 + htmlspecialchars_decode 之后
        $out = $this->sanitize('<p>a</p><pre><code><style>body{color:red}</style></code></pre><p>b</p>');
        // <style> 不得以真标签形态出现（防代码示例被浏览器/Word 当样式解析）
        $this->assertStringNotContainsString('<style', $out);
        $this->assertStringContainsString('&lt;style&gt;body{color:red}&lt;/style&gt;', $out);
        $this->assertStringContainsString('<pre><code>', $out);
        $this->assertStringContainsString('a', $out);
        $this->assertStringContainsString('b', $out);
    }

    public function testBodyBetweenTwoCodeBlocksKept(): void
    {
        $out = $this->sanitize(
            '<pre><code><style></code></pre><p>中间重要正文KEEPMIDDLE</p><pre><code></style></code></pre>'
        );
        $this->assertStringNotContainsString('<style', $out);
        // 两代码块之间的正文不得被整块删除吞掉
        $this->assertStringContainsString('中间重要正文KEEPMIDDLE', $out);
        $this->assertStringContainsString('&lt;style&gt;', $out);
        $this->assertStringContainsString('&lt;/style&gt;', $out);
    }

    public function testCodeBlockScriptExampleKeptAsText(): void
    {
        $out = $this->sanitize('<p>a</p><pre><code><script>alert("X")</script></code></pre><p>b</p>');
        // 不得以真标签形态出现（防导出 HTML 中可执行），但示例文本要保留
        $this->assertStringNotContainsString('<script', $out);
        $this->assertStringContainsString('&lt;script&gt;alert(&quot;X&quot;)&lt;/script&gt;', $out);
        $this->assertStringContainsString('a', $out);
        $this->assertStringContainsString('b', $out);
    }

    public function testUnclosedPreContentStillSanitized(): void
    {
        // 未闭合的 <pre> 切不出受保护分段，宁可多净化：其后的 <script> 仍须删
        $out = $this->sanitize('<pre><code>oops<script>EVILUNCLOSEDPRE</script><p>tail</p>');
        $this->assertStringNotContainsString('EVILUNCLOSEDPRE', $out);
        $this->assertStringNotContainsString('<script', $out);
    }

    public function testLegitFormattingKept(): void
    {
        $html = '<table><tr><td style="color:red">cell</td></tr></table><p><a href="https://example.com">link</a></p>';
        $out = $this->sanitize($html);
        $this->assertStringContainsString('<table>', $out);
        $this->assertStringContainsString('cell', $out);
        $this->assertStringContainsString('https://example.com', $out);
    }

    /** G3d 高1：<pre>/<code> 开标签属性必须净化（保守：只留 class） */
    public function testPreOpenTagEventAttributesStripped(): void
    {
        $out = $this->sanitize('<pre tabindex=0 autofocus onfocus="window.__x=1">EVIL_PRE_ATTR</pre>');
        $this->assertStringNotContainsString('onfocus', $out);
        $this->assertStringNotContainsString('autofocus', $out);
        $this->assertStringNotContainsString('tabindex', $out);
        $this->assertStringContainsString('<pre>', $out);
    }

    public function testPreOpenTagHoverAndAnimAttributesStripped(): void
    {
        $out = $this->sanitize('<pre class="keepme" style="animation-name:x" onanimationstart="window.__y=2">y</pre>');
        $this->assertStringNotContainsString('onanimationstart', $out);
        $this->assertStringNotContainsString('animation-name', $out);
        $this->assertStringContainsString('<pre class="keepme">', $out);
    }

    public function testCodeOpenTagEventAttributesStripped(): void
    {
        $out = $this->sanitize('<pre><code onclick="alert(1)" class="x">a<b</code></pre>');
        $this->assertStringNotContainsString('onclick', $out);
        $this->assertStringContainsString('<code class="x">', $out);
        $this->assertStringContainsString('a&lt;b', $out);
    }

    /** G3d 高2：不含特殊字符的普通代码块，<code> 标签不得被实体化成显示文本 */
    public function testPlainCodeBlockKeepsCodeTag(): void
    {
        $out = $this->sanitize('<pre><code class="language-php">echo 1 + 2;\n$a = [1,2];</code></pre>');
        $this->assertSame('<pre><code class="language-php">echo 1 + 2;\n$a = [1,2];</code></pre>', $out);
    }

    public function testPlainIndentedCodeBlockKeepsCodeTag(): void
    {
        $out = $this->sanitize('<pre><code>plain code here</code></pre>');
        $this->assertSame('<pre><code>plain code here</code></pre>', $out);
    }
}
