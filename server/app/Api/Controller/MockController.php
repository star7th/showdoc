<?php

namespace App\Api\Controller;

use App\Common\BaseController;
use App\Model\Mock;
use App\Model\Page;
use App\Model\User;
use App\Common\Helper\MockTemplate;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\ResponseInterface as Response;

class MockController extends BaseController
{
    /** Mock 模板校验失败的原因 => 中文文案（后端无多语言；前端按 error_key 显示 i18n 文案） */
    private const MOCK_TEMPLATE_ERRORS = [
        'too_large' => 'Mock 模板过大，最大 256KB',
        'invalid_json' => 'Mock 模板必须是符合 json 语法的对象、数组或非空字符串，不能是数字、true/false、null',
        'too_many_placeholders' => 'Mock 模板里的 @占位符 过多，最多 10000 个',
    ];
    /**
     * 添加/更新Mock数据
     * 
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function add(Request $request, Response $response): Response
    {
        $user = [];
        if ($error = $this->requireLoginUser($request, $response, $user)) {
            return $error;
        }

        $uid = (int) ($user['uid'] ?? 0);
        $pageId = $this->getParam($request, 'page_id', 0);
        $template = $this->getParam($request, 'template', '');
        $path = $this->getParam($request, 'path', '/');

        // 获取页面信息
        $page = Page::findById($pageId);
        if (!$page) {
            return $this->error($response, 10101, '页面不存在');
        }

        // 权限检查
        if (!$this->checkItemEdit($uid, (int) ($page['item_id'] ?? 0))) {
            return $this->error($response, 10303, '没有权限');
        }

        // 成员目录级权限：受限成员只能操作被授权目录（含子目录）下的页面
        if (!$this->checkPageCatPermission($uid, (int) ($page['item_id'] ?? 0), (int) ($page['cat_id'] ?? 0))) {
            return $this->error($response, 10302, '没有权限');
        }

        // 路径处理
        if (strpos($path, "~") === 0) {
            // 正则路径：以 ~ 开头
            $regex = substr($path, 1);
            if (strlen($regex) > 500) {
                return $this->error($response, 10101, '正则表达式不能超过500个字符');
            }
            // 验证正则语法（将用户输入的正则包裹在定界符中测试）
            $delimiter = '/';
            $escapedPattern = str_replace($delimiter, '\\' . $delimiter, $regex);
            $testResult = @preg_match($delimiter . $escapedPattern . '/u', '');
            if ($testResult === false) {
                return $this->error($response, 10101, '正则表达式语法错误：' . preg_last_error_msg());
            }
            // 安全检查
            if (!Mock::isSafeRegex($regex)) {
                return $this->error($response, 10101, '正则表达式过于复杂或存在安全风险，请简化');
            }
        } else {
            // 普通路径：确保以 / 开头
            if (substr($path, 0, 1) !== '/') {
                $path = '/' . $path;
            }
        }

        $itemId = (int) $page['item_id'];

        // 验证JSON格式。模板只是一段预设 JSON，不再使用 mockjs，不需要再做占位符语法校验：
        // 字符串值里的 `@名字` 由 MockTemplate 在输出时按写死的白名单表替换，其它写法原样返回文字。
        // 这里的校验与输出时的渲染规则完全一致（合法 JSON、最外层为对象/数组/字符串、大小与占位符数量不超限），
        // 保证能保存的模板一定能访问；error_key 供前端按当前语言显示文案
        $errorKey = MockTemplate::check(htmlspecialchars_decode($template));
        if ($errorKey !== null) {
            return $this->error($response, 10101, self::MOCK_TEMPLATE_ERRORS[$errorKey], 200, ['error_key' => 'mock_' . $errorKey]);
        }

        // 生成唯一key
        $uniqueKey = bin2hex(random_bytes(32));

        // 检查是否已存在该页面的Mock
        $mockPage = Mock::findByPageId($pageId);
        if ($mockPage) {
            // 更新现有Mock
            $uniqueKey = $mockPage['unique_key'];
            Mock::saveByPageId($pageId, [
                'uid' => $uid,
                'template' => $template,
                'path' => $path,
                'last_update_time' => date("Y-m-d H:i:s"),
            ]);
        } else {
            // 新建Mock
            Mock::add([
                'unique_key' => $uniqueKey,
                'uid' => $uid,
                'page_id' => $pageId,
                'item_id' => $itemId,
                'template' => $template,
                'path' => $path,
                'addtime' => date("Y-m-d H:i:s"),
                'last_update_time' => date("Y-m-d H:i:s"),
                'view_times' => 0,
            ]);
        }

        return $this->success($response, [
            'page_id' => $pageId,
            'path' => $path,
            'unique_key' => $uniqueKey,
        ]);
    }

    /**
     * 根据页面ID获取mock信息
     * 
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function infoByPageId(Request $request, Response $response): Response
    {
        $user = [];
        $this->requireLoginUser($request, $response, $user, false); // 非严格模式，允许未登录

        $uid = (int) ($user['uid'] ?? 0);
        $pageId = $this->getParam($request, 'page_id', 0);

        $mock = Mock::findByPageId($pageId);
        // 如果没有数据，返回空数据而不是错误（避免前端显示错误弹窗）
        if (!$mock) {
            return $this->success($response, []);
        }

        // 权限检查
        if (!$this->checkItemVisit($uid, $mock['item_id'], '')) {
            return $this->error($response, 10103, '没有权限');
        }

        // 成员目录级权限：受限成员只能查看被授权目录（含子目录）下页面的 Mock
        // item_id 与 cat_id 统一取页面真实归属，避免 mock 记录陈旧时项目与目录不一致
        $pageRow = \App\Model\Page::findById((int) ($mock['page_id'] ?? 0));
        if (!$this->checkPageCatPermission($uid, (int) ($pageRow['item_id'] ?? 0), (int) ($pageRow['cat_id'] ?? 0))) {
            return $this->error($response, 10103, '没有权限');
        }

        return $this->success($response, $mock);
    }

    /**
     * 根据唯一key获取mock的响应数据
     * 
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function infoByKey(Request $request, Response $response): Response
    {
        $uniqueKey = $this->getParam($request, 'unique_key', '');

        $mock = Mock::findByUniqueKey($uniqueKey);
        if (!$mock) {
            $response->getBody()->write('no such key');
            return $response->withStatus(404);
        }

        return $this->writeMockResponse($response, (string) $mock['template']);
    }

    /**
     * 根据item_id和path获取mock数据
     * 
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function infoByPath(Request $request, Response $response): Response
    {
        // 使用 getParam 获取参数（更安全）
        $itemId = $this->getParam($request, 'item_id', 0);
        $path = $this->getParam($request, 'path', '/');

        if (strlen($path) > 2048) {
            $response->getBody()->write('path too long');
            return $response->withStatus(400);
        }

        // 与 infoByPageId 保持一致的可见性校验：非严格模式取当前用户（游客 uid=0），
        // 公开项目照常放行；私有/密码项目游客不可读（密码项目需带有效的 _item_access_token 参数）。
        $user = [];
        $this->requireLoginUser($request, $response, $user, false); // 非严格模式，允许未登录
        $uid = (int) ($user['uid'] ?? 0);

        $mock = Mock::findByItemIdAndPath($itemId, $path);
        if (!$mock) {
            $response->getBody()->write('no such path');
            return $response->withStatus(404);
        }

        // 权限检查（与 infoByPageId 同一套 checkItemVisit）
        if (!$this->checkItemVisit($uid, (int) $mock['item_id'], '')) {
            $response->getBody()->write('no permission');
            return $response->withStatus(403);
        }

        $result = $this->writeMockResponse($response, (string) $mock['template']);

        // 增加查看次数（渲染成功才计数；旧实现只要 mock 服务有返回就计数，这里更严格）
        if ($result->getStatusCode() === 200) {
            Mock::incrementViewTimes((int) $mock['id']);
        }

        return $result;
    }

    /**
     * 渲染 mock 模板并写出响应。
     * 模板是用户预设的 JSON：原样返回，只把字符串值里不带参数的 `@名字`（写死的白名单表）替换成随机值，
     * 见 App\Common\Helper\MockTemplate。不再转发给 mockjs / mock 服务。
     * 开源版没有敏感词库（BadKeywords），所以不做敏感词替换，其余与主版一致。
     *
     * @param Response $response
     * @param string $template 模板原文（入库时经过 htmlspecialchars）
     * @return Response
     */
    private function writeMockResponse(Response $response, string $template): Response
    {
        $raw = htmlspecialchars_decode($template);
        // 库存数据里的超大模板（保存接口现在会提前拒绝）：匿名接口，不渲染直接拒绝
        if (strlen($raw) > MockTemplate::MAX_BYTES) {
            $response->getBody()->write('mock template too large');
            return $response->withStatus(400);
        }
        // 只处理「字符串值」（键名不处理）；渲染结果本身就是合法 JSON，直接输出，
        // 不再解码后重新编码（那样 {} 会变成 []）
        $json = MockTemplate::render($raw);
        if ($json === null) {
            $response->getBody()->write('为了服务器安全，只允许写符合json语法的字符串');
            return $response->withStatus(400);
        }

        // 输出的 JSON 已带 JSON_HEX_* 转义（< > & " '），保证可以安全嵌入页面
        $response->getBody()->write($json);
        return $response->withHeader('Content-Type', 'application/json');
    }
}
