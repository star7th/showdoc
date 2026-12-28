<?php

namespace App\Common\Helper;

/**
 * Office 导入 Markdown 净化器。
 *
 * 背景：anydoc 转换出的 Markdown 会原样保留文档正文中的 HTML 片段
 * （实测 Word 正文中输入 <img src=x onerror=...> 会一字不差地出现在输出里），
 * 若不处理直接落库，就是存储型 XSS（编辑器 htmlDecode 配置允许 style/script/iframe）。
 *
 * 策略（对代码块以外的文本）：
 *  1. 整块移除危险标签对（<script>...</script>、<iframe>、<svg> 等）及其内容；
 *  2. 其余 HTML 标签一律「剥除」而非转义：开/闭标签、注释、声明、PI 直接删除。
 *     ⚠️ 不能用 &lt; 转义：Page::updateByTitle 落库前会 htmlspecialchars_decode，
 *     实体会被解回 < 导致净化被存储层反转（回归见 sanitize_persist_test.php）；
 *  3. Markdown 链接/图片的 URL 做协议白名单（http/https/mailto/tel/ftp 与
 *     相对路径），javascript:/vbscript:/data: 等伪协议替换为 #。
 *     判定前先做 HTML 实体解码与控制字符剔除，防 &#106;avascript、
 *     jav&#x09;ascript 之类混淆。
 *
 * 净化前先对非代码段做 HTML 实体解码至不动点（循环解码，上限 5 轮防 DoS）：
 * 文档正文不但会有 &lt;script&gt; 形态，还会有双重/多重实体形态
 * （&amp;lt;script&amp;gt; 等）——单轮解码不足以还原成真实标签，
 * 落库后 Page::updateByTitle 的 htmlspecialchars_decode 会再解一层，
 * 多重编码的恶意 HTML 将逐跳复活。循环解码保证无论编码多少层，
 * 进入剥除流程的都是最终明文（回归见 sanitize_persist_test.php）。
 *
 * 代码块（``` / ~~~ 围栏内）内容不做任何处理：渲染器对代码块本身就按纯文本
 * 展示，且改写代码样本内容会破坏用户数据。
 */
class MarkdownSanitizer
{
    /** 整块移除（含内容）的标签对 */
    private const STRIP_TAGS = 'script|iframe|object|embed|style|noscript|template|frameset|svg|math|form|textarea|title|xmp|noembed|plaintext|base|link|meta';

    /** 链接允许的协议（小写，含 : 结尾比较） */
    private const URL_ALLOWED_SCHEMES = ['http', 'https', 'mailto', 'tel', 'ftp'];

    /** 明确封杀的伪协议前缀（兜底，正常走白名单逻辑） */
    private const URL_BLOCKED_SCHEMES = 'javascript|vbscript|data|file|blob|livescript|mocha|jscript|about|chrome|res|view-source';

    /**
     * 净化 Markdown 文本。
     */
    public static function sanitize(string $markdown): string
    {
        $markdown = self::normalizeNulls($markdown);
        if ($markdown === '') {
            return '';
        }

        $out = [];
        foreach (self::splitCodeFences($markdown) as $seg) {
            $out[] = $seg['code'] ? $seg['text'] : self::sanitizeSegment($seg['text']);
        }
        return implode('', $out);
    }

    /**
     * 判断一个 URL（来自 Markdown 链接/图片）是否安全。
     * 安全 = 相对路径 / #锚点，或白名单协议。
     */
    public static function isSafeUrl(string $url): bool
    {
        // HTML 实体解码（浏览器会解 href 中的实体，判定必须与浏览器同口径）
        $u = html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // 去掉所有控制字符与空白（java\x00script / jav\tascript 混淆）
        $u = preg_replace('/[\x00-\x20\x7f]+/u', '', $u);
        if ($u === '' || $u === '#' || $u[0] === '/' || $u[0] === '#' || $u[0] === '.') {
            return true;
        }
        // 协议白名单：scheme 必须出现在第一个 ':' 且仅含 [a-z0-9+-.
        if (preg_match('~^([a-z0-9+.\-]+)://~i', $u, $m) || preg_match('~^([a-z0-9+.\-]+):~i', $u, $m)) {
            $scheme = strtolower($m[1]);
            return in_array($scheme, self::URL_ALLOWED_SCHEMES, true);
        }
        // 无协议的裸相对路径（含 query）放行
        return true;
    }

    /**
     * 净化「渲染后的 HTML 输出」（Parsedown 渲染结果 / 导出 HTML）。
     *
     * 背景：入库内容是 htmlspecialchars 转义态，渲染链路（公开单页 SEO、
     * 导出 HTML）需要 htmlspecialchars_decode 还原富文本（内嵌 HTML 是
     * 产品设计），decode 后恶意标签会复活，因此必须在 decode 之后过一遍
     * 输出侧白名单清洗：
     *  1. 整块移除 script/iframe/object/embed 等危险标签对（含内容），
     *     并删除残留的同类单标签；
     *  2. 剥除所有 on* 事件属性；
     *  3. href/src 等 URL 属性复用 isSafeUrl 协议白名单
     *     （http(s)/mailto/tel/ftp 与相对路径放行，javascript:/data: 等替换为 #），
     *     判定前先实体解码，与浏览器同口径。
     * 常规排版标签（table/div/p/a/img/b 等）不受影响。
     *
     * 代码块保护：<pre>…</pre> 段先切出来不做上述净化，只把内部内容重新
     * 转义后原样放回——代码块里写 <style>/<script> 等示例是技术文档常态，
     * 必须以文本形式保留。未闭合的 <pre> 切不出分段，其后的内容仍走完整
     * 净化（宁可多净化，不能因为一个未闭合 <pre> 把整页跳过）。
     */
    public static function sanitizeRenderedHtml(string $html): string
    {
        // 0. 切出代码块段（成对的 <pre>…</pre>，非贪婪防跨块吞并）。
        //    不切就会误伤代码块：外层管线的 htmlspecialchars_decode 已把
        //    Parsedown 转义过的代码内容还原成原文，下面的整块删除会把代码块
        //    里的 <style>/<script> 示例连内容清掉，同一页两个代码块分含
        //    <style> / </style> 时还会把中间正文整段吞掉。
        $segments = preg_split(
            '~(<pre\b[^>]*>.*?</pre\s*>)~is',
            $html,
            -1,
            PREG_SPLIT_DELIM_CAPTURE
        );
        if ($segments === false || count($segments) === 1) {
            return self::sanitizeRenderedHtmlSegment($html);
        }
        $out = '';
        foreach ($segments as $i => $seg) {
            $out .= ($i % 2 === 1)
                ? self::reEncodePreSegment($seg)
                : self::sanitizeRenderedHtmlSegment($seg);
        }
        return $out;
    }

    /** 把切出的 <pre>…</pre> 代码段内部内容重新转义后原样放回。
     *  进入本方法时代码内容已被外层管线 htmlspecialchars_decode 还原成原文，
     *  直接放回会让代码示例里的 <script> 以真标签进入导出 HTML 并在浏览器
     *  执行，因此必须重新转义成实体（与 Parsedown 渲染时的转义口径一致）。
     *  Parsedown 的 <pre><code …>…</code></pre> 结构里只转义 <code> 内的
     *  文本，<code> 标签本身原样保留（Word 导出靠它套 codestyle 样式）；
     *  无 <code> 的裸 <pre> 则转义全部内部内容。 */
    private static function reEncodePreSegment(string $seg): string
    {
        $handled = false;
        $out = (string) preg_replace_callback(
            '~^(<pre\b[^>]*>)(\s*<code\b[^>]*>)(.*)(</code\s*>\s*</pre\s*>)$~is',
            function (array $m) use (&$handled) {
                $handled = true;
                return self::keepOnlyClassAttr($m[1])
                    . self::keepOnlyClassAttr($m[2])
                    . htmlspecialchars($m[3], ENT_QUOTES | ENT_HTML5, 'UTF-8')
                    . $m[4];
            },
            $seg
        );
        // 命中与否只看正则是否匹配（$handled），不能用输出与输入是否相同判断：
        // 代码内容不含需转义字符时输出恰好等于输入，会被误判为未命中而落入
        // 裸 pre 分支，把 <code class="language-…"> 标签实体化成显示文本。
        if ($handled) {
            return $out;
        }
        return (string) preg_replace_callback(
            '~^(<pre\b[^>]*>)(.*)(</pre\s*>)$~is',
            function (array $m) {
                return self::keepOnlyClassAttr($m[1])
                    . htmlspecialchars($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8')
                    . $m[3];
            },
            $seg
        );
    }

    /** <pre>/<code> 开标签属性净化（保守方案）：只保留 class 属性，
     *  其余属性（含 on* 事件属性、tabindex/autofocus 等）全部剥除。
     *  不复用 on* 剥除 + URL 白名单那两步的原因：代码块开标签在产品语义上
 *  只需要 class（language-… 高亮标记、Word codestyle 依赖的结构），
 *  没有任何合法场景需要事件属性或 href/src；白名单比黑名单少一类
 *  「未来新出现的事件/属性名被漏剥」的风险，且实现一次成型、无正则
 *  绕过面（属性内塞 > 、未闭合引号等形态在整标签重建时自然消解）。 */
    private static function keepOnlyClassAttr(string $openTag): string
    {
        if (!preg_match('~^<\s*([a-zA-Z]+)\b~', $openTag, $t)) {
            return htmlspecialchars($openTag, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        $name = strtolower($t[1]);
        $class = '';
        if (preg_match('~\bclass\s*=\s*"([^"]*)"~i', $openTag, $c)) {
            $class = $c[1];
        } elseif (preg_match("~\bclass\s*=\s*'([^']*)'~i", $openTag, $c)) {
            $class = $c[1];
        } elseif (preg_match('~\bclass\s*=\s*([^\s>]+)~i', $openTag, $c)) {
            $class = $c[1];
        }
        if ($class === '') {
            return '<' . $name . '>';
        }
        return '<' . $name . ' class="' . htmlspecialchars($class, ENT_QUOTES | ENT_HTML5, 'UTF-8') . '">';
    }

    /** 对非代码段做净化 */
    private static function sanitizeRenderedHtmlSegment(string $html): string
    {
        // 1. 整块移除危险标签对（含内容）。style 也整块移除：CSS 文本在任何
        //    消费方（页面渲染 / 导出 HTML / 导出 Word）都不应作为可见正文出现；
        //    只删标签留文本会让样式表内容泄露到导出文档里。
        $html = (string) preg_replace(
            '~<\s*(script|iframe|object|embed|form|base|noscript|template|frameset|svg|math|xmp|noembed|plaintext|style)\b[^>]*>.*?<\s*/\s*\1\s*>~is',
            '',
            $html
        );
        // 1b. 删除残留的同类单标签（未闭合/自闭合）与 meta/link/style
        $html = (string) preg_replace(
            '~<\s*/?\s*(script|iframe|object|embed|base|meta|link|style)\b[^>]*/?>~is',
            '',
            $html
        );

        // 2. 剥除 on* 事件属性（含单双引号与无引号形态）
        $html = (string) preg_replace(
            '~\s+on[a-z]+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)~i',
            '',
            $html
        );

        // 3. URL 属性协议白名单（判定前实体解码，与浏览器同口径）
        $html = (string) preg_replace_callback(
            '~(href|src|action|formaction|xlink:href|poster)\s*=\s*(["\'])(.*?)\2~is',
            function (array $m) {
                return $m[1] . '=' . $m[2] . (self::isSafeUrl($m[3]) ? $m[3] : '#') . $m[2];
            },
            $html
        );
        // 无引号形态兜底
        $html = (string) preg_replace_callback(
            '~(href|src|action|formaction|xlink:href|poster)\s*=\s*([^\s>]+)~i',
            function (array $m) {
                return $m[1] . '=' . (self::isSafeUrl($m[2]) ? $m[2] : '#');
            },
            $html
        );

        return $html;
    }

    // ------------------------------------------------------------------

    /** 去除 NUL 字节（防截断/绕过），保留换行 */
    private static function normalizeNulls(string $s): string
    {
        return str_replace("\0", '', $s);
    }

    /**
     * 按代码围栏把 Markdown 切成 [code=>bool, text=>string] 段。
     * 围栏判定与 Splitter 同口径：行首 ``` 或 ~~~（含缩进）切换状态。
     */
    private static function splitCodeFences(string $markdown): array
    {
        $segs = [];
        $current = '';
        $inCode = false;
        foreach (preg_split("/(\r\n|\r|\n)/", $markdown) as $i => $line) {
            $eol = $i === 0 ? '' : "\n";
            if (preg_match('/^(\s*)(```|~~~)/', $line)) {
                $segs[] = ['code' => $inCode, 'text' => $current];
                $inCode = !$inCode;
                $current = $line . "\n";
                continue;
            }
            $current .= $eol . $line;
        }
        $segs[] = ['code' => $inCode, 'text' => $current];
        return $segs;
    }

    /** 对非代码段做净化 */
    private static function sanitizeSegment(string $text): string
    {
        // 0. HTML 实体循环解码至不动点：&lt;script&gt;、&amp;lt;script&amp;gt;、
        //    &amp;amp;lt;... 等多重实体形态必须完全还原成真实标签再净化，否则
        //    单轮解码后剩余的实体层会被存储层的 decode 逐跳复活（存储型 XSS）。
        //    上限 5 轮防超长输入下的 DoS；若 5 轮解码后仍在变化（≥6 层实体的
        //    极端输入），剩余实体层在落库 decode 后仍可能复活，绝不放行——
        //    兜底对解码结果递归再走一遍完整净化（每层消耗 5 轮解码，任意层数
        //    实体最终都会被完全展开后剥除），深度上限防御异常构造的自指输入。
        $overflow = false;
        for ($i = 0; $i < 5; $i++) {
            $decoded = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($decoded === $text) {
                break;
            }
            $text = $decoded;
            if ($i === 4) {
                $overflow = true; // 第 5 轮后仍未收敛
            }
        }
        if ($overflow) {
            static $depth = 0;
            if ($depth < 3) {
                $depth++;
                try {
                    return self::sanitizeSegment($text);
                } finally {
                    $depth--;
                }
            }
            // 递归深度超限：剥除一切标签并删除残余实体序列（宁可破坏内容也不
            // 放行可执行载荷；实体是删除而非解码，后续任何 decode 都无从复活）
            $text = (string) preg_replace('~<[^>]*>~s', '', $text);
            return (string) preg_replace('~&(?:[a-zA-Z][a-zA-Z0-9]*|#[0-9]+|#[xX][0-9a-fA-F]+);~', '', $text);
        }

        // 1. 整块移除危险标签对（含内容）
        $text = (string) preg_replace(
            '~<\s*(' . self::STRIP_TAGS . ')\b[^>]*>.*?<\s*/\s*\1\s*>~is',
            '',
            $text
        );

        // 2. 链接/图片 URL 协议净化（在剥标签之前做，此时 url 语法还是原样）
        $text = self::neutralizeUrls($text);

        // 3. 剥除其余一切 HTML 标签形态（含未闭合标签、注释、<!DOCTYPE、</x>、处理指令）。
        //    注意：必须删除而不是转义为 &lt; —— Page::updateByTitle 写库前会
        //    htmlspecialchars_decode，转义出的实体会被解回 < 导致净化被反转
        //    （存储型 XSS，见 sanitize_persist_test.php 回归测试）
        $text = (string) preg_replace('~<!--.*?-->|<\?.*?\?>|<![A-Za-z][^>]*>~s', '', $text); // 注释/PI/声明
        $text = (string) preg_replace('~</?[a-zA-Z][^>]*>~s', '', $text);                       // 开/闭标签

        return $text;
    }

    /** 把段内 Markdown 链接/图片的危险 URL 替换为 #。
     *  目标允许含空白（jav\tascript 混淆：浏览器会把 URL 内控制字符剔除，
     *  lenient 渲染器也可能接受带空白的 destination，判定时同样剔除后校验） */
    private static function neutralizeUrls(string $text): string
    {
        // 行内链接/图片：[text](dest)，dest 可为 <...> 包裹或含引号 title
        $text = (string) preg_replace_callback(
            '/(!?)\[((?:[^\[\]]|\[[^\]]*\])*)\]\(([^)]*)\)/',
            function (array $m) {
                $url = self::splitLinkDest($m[3]);
                if ($url !== null && !self::isSafeUrl($url)) {
                    return $m[1] . '[' . $m[2] . '](#)';
                }
                return $m[0];
            },
            $text
        );

        // 引用式链接定义：[label]: url
        $text = (string) preg_replace_callback(
            '/^(\s{0,3}\[[^\]^]+\]:\s*)(\S.*|<[^>]*>)(\s*)$/m',
            function (array $m) {
                $url = self::splitLinkDest($m[2]);
                if ($url !== null && !self::isSafeUrl($url)) {
                    return $m[1] . '#' . $m[3];
                }
                return $m[0];
            },
            $text
        );

        return $text;
    }

    /** 从链接目标串中取出 URL（剥离 <> 包裹与尾部 "title"/'title'/(title)） */
    private static function splitLinkDest(string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        if ($raw[0] === '<' && substr($raw, -1) === '>') {
            return substr($raw, 1, -1);
        }
        // 尾部引号包裹的 title
        if (preg_match('/^(.*\S)\s+("[^"]*"|\'[^\']*\'|\([^()]*\))\s*$/u', $raw, $m)) {
            $raw = $m[1];
        }
        return $raw;
    }
}
