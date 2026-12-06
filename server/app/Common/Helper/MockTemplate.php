<?php

namespace App\Common\Helper;

/**
 * Mock 模板生成器（预设 JSON + 最小白名单表）。
 *
 * 取代 mockjs / Node mock 服务：
 *  - 用户保存的模板必须是合法 JSON，原样返回；
 *  - 只对「字符串值」里不带参数的 `@名字` 做替换，键名、数字、布尔、null 一律不处理；
 *  - 名字必须匹配 ^[a-z]+$，且必须是下面写死的白名单表里的自有键，否则原样保留；
 *  - 带括号的写法（如 `@date(yyyy-MM-dd)`）、`|1-10`、`|+1`、字段/路径引用、正则/函数规则一律不认识，原样返回文字；
 *  - 生成函数只返回标量，不读环境变量、不读文件、不发网络请求、不调外部进程；
 *  - 模板最外层必须是 JSON 对象、数组或字符串；模板字节数与单次渲染的替换次数都有上限
 *    （Mock 的访问入口是匿名接口，避免大模板被反复请求消耗 CPU、避免输出被成倍放大）。
 *
 * 本文件不依赖任何框架/第三方库，仅有 namespace 一行，可整文件拷贝到其它项目
 * （改 namespace 或直接引入即可）。
 */
final class MockTemplate
{
    /** 白名单表：名字 => 生成函数。只允许用自有键查这张表，不做任何回退/模糊匹配。 */
    private static $generators = [
        // 人物
        'cname' => [self::class, 'genCname'],
        'cfirst' => [self::class, 'genCfirst'],
        'ctitle' => [self::class, 'genCtitle'],
        'cparagraph' => [self::class, 'genCparagraph'],
        'name' => [self::class, 'genCname'],
        'ename' => [self::class, 'genEname'],
        // 英文文本
        'title' => [self::class, 'genTitle'],
        'word' => [self::class, 'genWord'],
        'sentence' => [self::class, 'genSentence'],
        'paragraph' => [self::class, 'genParagraph'],
        // 基础类型
        'guid' => [self::class, 'genGuid'],
        'uuid' => [self::class, 'genGuid'],
        'id' => [self::class, 'genId'],
        'boolean' => [self::class, 'genBoolean'],
        'integer' => [self::class, 'genInteger'],
        'float' => [self::class, 'genFloat'],
        // 日期时间
        'date' => [self::class, 'genDate'],
        'time' => [self::class, 'genTime'],
        'datetime' => [self::class, 'genDatetime'],
        'now' => [self::class, 'genNow'],
        'timestamp' => [self::class, 'genTimestamp'],
        // 网络
        'url' => [self::class, 'genUrl'],
        'domain' => [self::class, 'genDomain'],
        'email' => [self::class, 'genEmail'],
        'ip' => [self::class, 'genIp'],
        // 地区
        'province' => [self::class, 'genProvince'],
        'city' => [self::class, 'genCity'],
        'county' => [self::class, 'genCounty'],
        'address' => [self::class, 'genAddress'],
        'zip' => [self::class, 'genZip'],
        // 其它
        'color' => [self::class, 'genColor'],
        'phone' => [self::class, 'genPhone'],
        'company' => [self::class, 'genCompany'],
    ];

    /** 模板最大字节数（按 htmlspecialchars_decode 之后的原文计）。256KB 远大于正常使用的 Mock 模板，同时把单次渲染的 CPU 开销压到约 0.1 秒内 */
    const MAX_BYTES = 262144;

    /** 单次渲染最多替换多少个 `@名字`；超出部分原样保留文字（@guid 等长输出名字密集时会把输出放大数倍） */
    const MAX_REPLACEMENTS = 10000;

    /** 传给 json_decode 的嵌套深度上限（默认 512，这里收紧到 64）。实际允许的最大嵌套层数是 63，第 64 层起直接解码失败 */
    const MAX_DEPTH = 64;

    /** 本次渲染剩余的可替换次数（render 入口重置） */
    private static $remaining = 0;

    /** 解码时用来临时顶替「字符串开头的 NUL」的控制字符（见 decode），0 表示未使用 */
    private static $nullMark = 0;

    /**
     * 保存前校验模板：可用返回 null，否则返回错误键（too_large / invalid_json / too_many_placeholders）。
     * 最外层为空串、或含有无法重新编码的值（如 1e999 解码成 INF）也算 invalid_json。
     * 与 render 的判定完全一致，保证「能保存的就一定能访问」。
     * @param string $templateJson 解码后的模板原文
     * @return string|null
     */
    public static function check(string $templateJson): ?string
    {
        if (strlen($templateJson) > self::MAX_BYTES) {
            return 'too_large';
        }
        $data = self::decode($templateJson);
        if ($data === null || !self::isTopLevelOk($data) || json_encode($data) === false || json_last_error() !== JSON_ERROR_NONE) {
            return 'invalid_json';
        }
        return self::fillValue($data, true) > self::MAX_REPLACEMENTS ? 'too_many_placeholders' : null;
    }

    /**
     * 渲染模板，返回可直接输出的 JSON 字符串；模板超大、不是合法 JSON、最外层不是对象/数组/字符串时返回 null。
     * 对象解码成 stdClass、数组解码成 array，所以 `{}` 与 `[]`、`{"a":1}` 与 `{"0":1}` 在任意深度都保持原类型。
     * @param string $templateJson 用户保存的模板原文
     * @param callable|null $mapString 对每个「字符串值」（替换之后）再做的一次字符串处理，如调用方的敏感词替换；键名不经过它
     * @return string|null
     */
    public static function render(string $templateJson, ?callable $mapString = null): ?string
    {
        if (strlen($templateJson) > self::MAX_BYTES) {
            return null;
        }
        $data = self::decode($templateJson);
        if ($data === null || !self::isTopLevelOk($data)) {
            return null;
        }
        self::$remaining = self::MAX_REPLACEMENTS;
        $data = self::fillValue($data, false, $mapString);
        $out = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG
            | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_PARTIAL_OUTPUT_ON_ERROR);
        if ($out === false || json_last_error() !== JSON_ERROR_NONE) {
            return null;
        }
        if (self::$nullMark !== 0) {
            // 临时字符只可能来自 decode 的替换（模板里本来没有）：在输出的 JSON 文本层面换回 NUL
            $out = str_replace(sprintf('\u%04x', self::$nullMark), '\u0000', $out);
        }
        return $out;
    }

    /**
     * 按对象模式解码（对象是 stdClass、数组是 array，空的 {} 与 [] 才不会混）。
     * PHP 的对象模式解码拒绝「以 NUL 开头的键名」，而这类模板按合法 JSON 应当原样返回：
     * 这时把每个「以 NUL 开头的字符串」临时换成模板里没出现过的另一个控制字符，输出 JSON 文本时再换回去
     * （stdClass 的属性名不能以 NUL 开头，所以不在内存里还原）。
     */
    private static function decode(string $json)
    {
        self::$nullMark = 0;
        $data = json_decode($json, false, self::MAX_DEPTH);
        if ($data !== null || json_last_error() !== JSON_ERROR_INVALID_PROPERTY_NAME) {
            return $data;
        }
        for ($i = 2; $i <= 31; $i++) {
            $esc = sprintf('\u%04x', $i);
            if (strpos($json, $esc) === false && strpos($json, chr($i)) === false) {
                self::$nullMark = $i;
                // 只动「字符串开头」的 NUL：前面的引号必须是开引号（它前面是偶数个反斜杠或没有反斜杠）
                $bs = chr(92);
                return json_decode(preg_replace('/(?<!' . $bs . $bs . ')((?:' . str_repeat($bs, 4) . ')*)"' . $bs . $bs . 'u0000/', '$1"' . $esc, $json), false, self::MAX_DEPTH);
            }
        }
        return null; // 模板把 2~31 号控制字符全用上了，找不到可用的临时字符：按无法处理拒绝
    }

    /** 最外层只允许 JSON 对象、数组、非空字符串；数字/布尔/null/空串 不算一个可用的 Mock 响应模板 */
    private static function isTopLevelOk($data): bool
    {
        return $data instanceof \stdClass || is_array($data) || ($data === (string) $data && $data !== '');
    }

    /**
     * 递归处理「值」：只对字符串做替换，对象/数组逐个处理，其它类型原样返回。
     * 嵌套过深不用在这里判断：解码时的深度上限已经保证能走到这里的都不超过 63 层。
     * @param mixed $value
     * @param bool $dry true 时只统计会被替换的 `@名字` 个数，不生成任何值、不改动数据
     * @param callable|null $map 对每个字符串值（替换之后）再做的处理，见 render
     * @return mixed 处理后的值；$dry 时返回命中总数
     */
    private static function fillValue($value, bool $dry = false, ?callable $map = null)
    {
        $isObj = $value instanceof \stdClass;
        if ($isObj || is_array($value)) {
            $hits = 0;
            foreach ($isObj ? get_object_vars($value) : $value as $k => $v) {
                $filled = self::fillValue($v, $dry, $map); // 键名 $k 不做任何处理
                if ($dry) {
                    $hits += $filled;
                } elseif ($isObj) {
                    $value->{$k} = $filled;
                } else {
                    $value[$k] = $filled;
                }
            }
            return $dry ? $hits : $value;
        }
        if (is_string($value)) {
            $filled = self::fillString($value, $dry); // 字符串做替换
            return $dry ? $filled : ($map !== null && is_string($filled) ? (string) $map($filled) : $filled);
        }
        return $dry ? 0 : $value; // 数字/布尔/null 不处理
    }

    /**
     * 替换字符串里的 `@名字`。
     *  - 一个 `@名字` 独占整串时，返回生成值的原生标量类型（如 @boolean 得到 true/false）；
     *  - 否则所有命中的 `@名字` 被替换成字符串后拼接，结果始终是字符串；
     *  - 没有任何命中时返回原串；
     *  - 本次渲染的替换次数用完后，剩下的 `@名字` 原样保留文字。
     * @param bool $dry true 时只返回命中个数，不生成、不拼接
     */
    private static function fillString(string $s, bool $dry = false)
    {
        // `@` 后面连续的「标识符类字符」（字母/数字/_ . - $）作为一个“记号”，记号必须整体是 ^[a-z]+$ 才算合格，
        // 这样 @name-dash / @name_1 / @name.space / @Name / @cname2 都因为记号不合格而原样保留；
        // 非 ASCII 字符（如中文）不属于记号，`@名字` 取不到记号，同样原样保留。
        // 记号后面（允许夹着空白）紧跟 `(` 的属于带参数写法，不解析；
        // 记号后面紧跟空白或引号的也不解析（名字与后面的文字必须由明确的标点/边界隔开）。
        if (strpos($s, '@') === false) {
            return $dry ? 0 : $s;
        }
        if (!preg_match_all('/@([A-Za-z0-9_\.\-\$]+)/', $s, $m, PREG_OFFSET_CAPTURE)) {
            return $dry ? 0 : $s;
        }
        $out = '';
        $cursor = 0;
        $hits = 0;
        $whole = null;       // 整串恰好是一个 @名字 时，暂存生成值
        foreach ($m[1] as [$token, $tokenOffset]) {
            $offset = $tokenOffset - 1; // 记号前那个 `@` 的位置
            $name = substr($token, 0, strspn($token, 'abcdefghijklmnopqrstuvwxyz'));
            $next = substr($s, $offset + 1 + strlen($token), 20);
            $valid = $name !== '' && strlen($name) === strlen($token)       // 规矩2：记号整体 ^[a-z]+$
                && array_key_exists($name, self::$generators)              // 规矩3：只查表的自有键
                && preg_match('/^(?:[ \t\r\n]*\(|\s|[\'\"])/', $next) !== 1; // 规矩1：带括号不解析；名字后紧跟空白/引号不合格
            if (!$valid) {
                continue;
            }
            if ($dry) {
                $hits++;
                continue;
            }
            if (self::$remaining <= 0) {
                continue;
            }
            self::$remaining--;
            $value = call_user_func(self::$generators[$name]);
            $hits++;
            $out .= substr($s, $cursor, $offset - $cursor) . self::scalarToString($value);
            $cursor = $offset + 1 + strlen($token);
            if ($hits === 1 && $cursor === strlen($s) && $offset === 0) {
                $whole = $value;
            }
        }
        if ($dry) {
            return $hits;
        }
        if ($hits === 0) {
            return $s;
        }
        return $whole !== null ? $whole : $out . substr($s, $cursor);
    }

    /** 生成值只可能是 bool/int/float/string，转成字符串用于拼接 */
    private static function scalarToString($v): string
    {
        return is_bool($v) ? ($v ? 'true' : 'false') : (string) $v;
    }

    // ======================= 生成函数（每个只返回标量） =======================

    private static function pick(array $list)
    {
        return $list[array_rand($list)];
    }

    private static function int(int $min, int $max): int
    {
        return random_int($min, $max);
    }

    private static function chars(string $pool, int $len): string
    {
        $max = strlen($pool) - 1;
        $out = '';
        for ($i = 0; $i < $len; $i++) {
            $out .= $pool[self::int(0, $max)];
        }
        return $out;
    }

    private static function hex(int $bytes): string
    {
        return bin2hex(random_bytes($bytes));
    }

    private static $surnames = ['赵', '钱', '孙', '李', '周', '吴', '郑', '王', '冯', '陈', '褚', '卫', '蒋', '沈', '韩', '杨', '朱', '秦', '尤', '许', '何', '吕', '施', '张', '孔', '曹', '严', '华', '金', '魏', '陶', '姜', '谢', '邹', '苏', '潘', '葛', '范', '彭', '郎', '刘', '黄', '周', '吴', '林', '罗', '高', '郑'];
    private static $givenNames = ['伟', '芳', '娜', '敏', '静', '磊', '军', '洋', '勇', '艳', '杰', '涛', '明', '超', '秀英', '霞', '平', '刚', '桂英', '建华', '文', '鑫', '宇', '欣', '婷', '浩', '子轩', '梓涵', '雨泽', '思远', '嘉怡', '晨曦', '一鸣', '可', '言', '若曦', '天佑'];
    private static $enFirst = ['James', 'Mary', 'John', 'Patricia', 'Robert', 'Jennifer', 'Michael', 'Linda', 'David', 'Elizabeth', 'William', 'Susan', 'Richard', 'Jessica', 'Joseph', 'Sarah', 'Thomas', 'Karen', 'Charles', 'Lisa', 'Daniel', 'Nancy', 'Matthew', 'Emily', 'Anthony', 'Anna', 'Wei', 'Lei', 'Fang', 'Min'];
    private static $enLast = ['Smith', 'Johnson', 'Williams', 'Brown', 'Jones', 'Garcia', 'Miller', 'Davis', 'Wilson', 'Anderson', 'Taylor', 'Thomas', 'Moore', 'Martin', 'Lee', 'Clark', 'Lewis', 'Walker', 'Hall', 'Young', 'King', 'Wright', 'Scott', 'Green', 'Baker', 'Zhang', 'Wang', 'Li', 'Liu', 'Chen'];
    private static $words = ['alias', 'sit', 'amet', 'consectetur', 'adipiscing', 'elit', 'quam', 'vestibulum', 'felis', 'lacinia', 'eros', 'sed', 'dictum', 'nunc', 'commodo', 'duis', 'ligula', 'mus', 'donec', 'vitae', 'sapien', 'nibh', 'tortor', 'mauris', 'magna', 'porta', 'cras', 'aliquam', 'augue', 'lectus', 'nulla', 'dolor', 'tempus', 'pulvinar', 'mattis', 'integer', 'suscipit', 'pharetra', 'sem', 'urna'];
    private static $cnWords = ['天', '和', '的', '一', '是', '在', '不', '了', '有', '人', '我', '他', '这', '中', '大', '来', '上', '国', '个', '到', '说', '们', '为', '子', '和', '你', '地', '出', '道', '也', '时', '年', '得', '就', '那', '要', '下', '以', '生', '会', '自', '着', '去', '之', '过', '家', '学', '对', '可', '她', '里', '后', '小', '么', '心', '多', '天', '而', '能', '好', '都', '然', '没', '日', '于', '起', '还', '发', '成', '事', '只', '作', '当', '想', '看', '文', '无', '开', '手', '十', '用', '主', '行', '方', '又', '如', '前', '所', '本', '见', '经', '头', '面', '公', '同', '三', '已', '老', '从', '动', '两', '长', '知', '民', '样', '现', '分', '将', '外', '但', '身', '些', '与', '高', '意', '进', '把', '法', '此', '实', '回', '二', '理', '美', '点', '月', '明', '其', '种', '声', '全', '工', '己', '话', '儿', '者', '向', '情', '部', '正', '名', '定', '女', '问', '力', '机', '给', '等', '几', '很', '业', '最', '间', '新', '什', '打', '便', '位', '因', '重', '被', '走', '电', '四', '第', '门', '相', '次', '东', '政', '海', '口', '使', '教', '西', '再', '平', '真', '听', '世', '气', '信', '北', '少', '关', '并', '内', '加', '化', '由', '却', '代', '军', '产', '入', '先', '五', '图', '水', '集', '眼', '林', '样', '目', '话', '常', '果', '夜', '九', '元', '定', '向', '巴', '神', '光', '太'];
    // 省份 => 若干城市 => 城市 => 若干区县（保证 @address 生成的省市区互相对应）
    private static $regions = [
        '北京市' => ['北京市' => ['朝阳区', '海淀区', '丰台区', '西城区']],
        '上海市' => ['上海市' => ['浦东新区', '徐汇区', '静安区', '杨浦区']],
        '广东省' => ['广州市' => ['天河区', '越秀区', '海珠区', '白云区'], '深圳市' => ['南山区', '福田区', '宝安区', '龙岗区'], '佛山市' => ['禅城区', '南海区'], '东莞市' => ['松山湖', '南城']],
        '浙江省' => ['杭州市' => ['西湖区', '滨江区', '余杭区', '萧山区'], '宁波市' => ['鄞州区', '海曙区'], '温州市' => ['鹿城区', '瓯海区']],
        '江苏省' => ['南京市' => ['鼓楼区', '玄武区', '建邺区', '江宁区'], '苏州市' => ['姑苏区', '工业园区', '吴中区'], '无锡市' => ['滨湖区', '梁溪区']],
        '四川省' => ['成都市' => ['武侯区', '锦江区', '高新区', '青羊区'], '绵阳市' => ['涪城区']],
        '湖北省' => ['武汉市' => ['江岸区', '武昌区', '洪山区', '汉阳区'], '宜昌市' => ['西陵区']],
        '陕西省' => ['西安市' => ['雁塔区', '碑林区', '未央区', '莲湖区'], '宝鸡市' => ['金台区']],
        '天津市' => ['天津市' => ['和平区', '南开区', '河西区']],
        '重庆市' => ['重庆市' => ['渝中区', '江北区', '南岸区', '沙坪坝区']],
        '湖南省' => ['长沙市' => ['岳麓区', '芙蓉区', '天心区'], '株洲市' => ['天元区']],
        '山东省' => ['青岛市' => ['市南区', '崂山区', '黄岛区'], '济南市' => ['历下区', '市中区'], '烟台市' => ['芝罘区']],
        '福建省' => ['厦门市' => ['思明区', '湖里区', '集美区'], '福州市' => ['鼓楼区', '台江区'], '泉州市' => ['鲤城区']],
        '河南省' => ['郑州市' => ['金水区', '中原区', '郑东新区'], '洛阳市' => ['洛龙区']],
        '安徽省' => ['合肥市' => ['蜀山区', '包河区', '政务区'], '芜湖市' => ['镜湖区']],
        '云南省' => ['昆明市' => ['五华区', '盘龙区', '西山区'], '大理市' => ['大理古城']],
        '辽宁省' => ['沈阳市' => ['浑南区', '和平区', '沈河区'], '大连市' => ['中山区', '甘井子区'], '锦州市' => ['古塔区']],
        '黑龙江省' => ['哈尔滨市' => ['道里区', '南岗区', '香坊区'], '齐齐哈尔市' => ['龙沙区']],
        '河北省' => ['石家庄市' => ['长安区', '桥西区', '裕华区'], '唐山市' => ['路北区']],
        '山西省' => ['太原市' => ['小店区', '迎泽区'], '大同市' => ['平城区']],
        '江西省' => ['南昌市' => ['东湖区', '西湖区', '红谷滩'], '九江市' => ['浔阳区']],
        '贵州省' => ['贵阳市' => ['南明区', '云岩区', '观山湖'], '遵义市' => ['红花岗区']],
        '广西壮族自治区' => ['南宁市' => ['青秀区', '兴宁区'], '柳州市' => ['城中区']],
        '甘肃省' => ['兰州市' => ['城关区', '七里河'], '天水市' => ['秦州区']],
        '新疆维吾尔自治区' => ['乌鲁木齐市' => ['天山区', '沙依巴克', '新市区']],
        '海南省' => ['海口市' => ['美兰区', '龙华区'], '三亚市' => ['吉阳区']],
        '西藏自治区' => ['拉萨市' => ['城关区']],
        '内蒙古自治区' => ['呼和浩特市' => ['新城区', '回民区'], '包头市' => ['昆都仑区']],
    ];
    private static $roads = ['中山路', '人民路', '解放路', '建设路', '和平路', '新华路', '幸福大道', '长安街', '南京路', '北京路', '振兴街', '文化路', '育才街', '望江路', '梧桐街'];
    private static $companyPre = ['华', '中', '天', '新', '恒', '博', '创', '联', '星', '云', '瑞', '宏', '泰', '安', '鑫', '金', '远', '智', '正', '佳'];
    private static $companyMid = ['星', '达', '信', '腾', '联', '创', '科', '润', '诚', '威', '丰', '泽', '睿', '航', '凯', '锐', '安', '盛', '特', '立'];
    private static $companySuf = ['科技有限公司', '网络有限公司', '信息技术有限公司', '贸易有限公司', '实业有限公司', '文化传媒有限公司', '电子商务有限公司', '软件有限公司'];
    private static $tlds = ['com', 'net', 'org', 'cn', 'com.cn', 'io', 'cc', 'info'];
    private static $protocols = ['http', 'https'];
    private static $paths = ['/index.html', '/api/list', '/about', '/news', '/detail', '/search?q=mock', '/user/1', '/docs'];

    private static function genCname(): string
    {
        return self::pick(self::$surnames) . self::pick(self::$givenNames);
    }

    private static function genCfirst(): string
    {
        return self::pick(self::$surnames);
    }

    private static function genCtitle(): string
    {
        $n = self::int(3, 8);
        $out = '';
        for ($i = 0; $i < $n; $i++) {
            $out .= self::pick(self::$cnWords);
        }
        return $out;
    }

    private static function genCparagraph(): string
    {
        $n = self::int(2, 5);
        $sentences = [];
        for ($i = 0; $i < $n; $i++) {
            $sentences[] = self::genCtitle() . '。';
        }
        return implode('', $sentences);
    }

    private static function genEname(): string
    {
        return self::pick(self::$enFirst) . ' ' . self::pick(self::$enLast);
    }

    private static function genTitle(): string
    {
        $n = self::int(3, 6);
        $out = '';
        for ($i = 0; $i < $n; $i++) {
            $out .= ($i ? ' ' : '') . ucfirst(self::pick(self::$words));
        }
        return $out;
    }

    private static function genWord(): string
    {
        return self::pick(self::$words);
    }

    private static function genSentence(): string
    {
        $n = self::int(5, 15);
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $out[] = self::pick(self::$words);
        }
        return ucfirst(implode(' ', $out)) . '.';
    }

    private static function genParagraph(): string
    {
        $n = self::int(3, 7);
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $out[] = self::genSentence();
        }
        return implode(' ', $out);
    }

    private static function genGuid(): string
    {
        $h = self::hex(16);
        return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-4' . substr($h, 13, 3)
            . '-' . dechex((random_int(0, 3)) | 8) . substr($h, 17, 3) . '-' . substr($h, 20, 12);
    }

    private static function genId(): string
    {
        return (string) self::int(1, 1000000);
    }

    private static function genBoolean(): bool
    {
        return (bool) random_int(0, 1);
    }

    private static function genInteger(): int
    {
        return self::int(1, 10000);
    }

    private static function genFloat(): float
    {
        return self::int(0, 1000000) / 100;
    }

    private static function genDate(): string
    {
        return date('Y-m-d', self::int(strtotime('-1 year'), strtotime('+1 year')));
    }

    private static function genTime(): string
    {
        return date('H:i:s', self::int(0, 86399));
    }

    private static function genDatetime(): string
    {
        return date('Y-m-d H:i:s', self::int(strtotime('-1 year'), strtotime('+1 year')));
    }

    private static function genNow(): string
    {
        return date('Y-m-d H:i:s');
    }

    private static function genTimestamp(): int
    {
        return time();
    }

    private static function genUrl(): string
    {
        return self::pick(self::$protocols) . '://www.' . self::genDomain() . self::pick(self::$paths);
    }

    private static function genDomain(): string
    {
        return self::chars('abcdefghijklmnopqrstuvwxyz', self::int(4, 10)) . '.' . self::pick(self::$tlds);
    }

    private static function genEmail(): string
    {
        $pools = ['abcdefghijklmnopqrstuvwxyz', '0123456789'];
        return self::chars($pools[0], self::int(3, 6)) . self::chars($pools[1], self::int(0, 3))
            . '@' . self::pick(['qq.com', '163.com', 'gmail.com', '126.com', 'outlook.com', 'sina.com', 'yahoo.com', self::genDomain()]);
    }

    private static function genIp(): string
    {
        return self::int(1, 254) . '.' . self::int(0, 255) . '.' . self::int(0, 255) . '.' . self::int(1, 254);
    }

    private static function genProvince(): string
    {
        return self::pick(array_keys(self::$regions));
    }

    private static function genCity(): string
    {
        return self::pick(array_keys(self::pick(self::$regions)));
    }

    private static function genCounty(): string
    {
        return self::pick(self::pick(self::pick(self::$regions)));
    }

    private static function genAddress(): string
    {
        $cities = self::pick(self::$regions);
        $city = self::pick(array_keys($cities));
        $county = self::pick($cities[$city]);
        return $county . self::pick(self::$roads) . self::int(1, 999) . '号';
    }

    private static function genZip(): string
    {
        return sprintf('%06d', self::int(100000, 999999));
    }

    private static function genColor(): string
    {
        return '#' . self::hex(3);
    }

    private static function genPhone(): string
    {
        return '1' . self::pick(['3', '5', '7', '8', '9']) . self::chars('0123456789', 9);
    }

    private static function genCompany(): string
    {
        return self::pick(self::$companyPre) . self::pick(self::$companyMid) . self::pick(self::$companySuf);
    }
}
