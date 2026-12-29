<?php

namespace App\Api\Controller;

use App\Common\BaseController;
use App\Common\Helper\UrlHelper;
use App\Model\Options;
use App\Model\User;
use App\Model\UserToken;
use Illuminate\Database\Capsule\Manager as DB;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\ResponseInterface as Response;
use League\OAuth2\Client\Provider\GenericProvider;
use GuzzleHttp\Client;

/**
 * 企业认证登录控制器
 * 支持：SecretKey、OAuth2、CAS 登录
 */
class ExtLoginController extends BaseController
{
    /**
     * 检查 PHP 版本是否满足 Composer 包要求
     * 
     * @return bool 是否满足要求
     */
    private function checkComposerPHPVersion(): bool
    {
        // OAuth2 和 CAS 需要 PHP 7.0+
        if (version_compare(PHP_VERSION, '7.0.0', '<=')) {
            return false;
        }
        return true;
    }

    /**
     * SecretKey 登录
     * 
     * 根据用户名和 LoginSecretKey 登录
     */
    public function bySecretKey(Request $request, Response $response): Response
    {
        $username = $this->getParam($request, 'username', '');
        $key = $this->getParam($request, 'key', '');
        $time = $this->getParam($request, 'time', 0);
        $token = $this->getParam($request, 'token', '');
        $redirect = $this->getParam($request, 'redirect', '');
        $name = $this->getParam($request, 'name', '');

        // Open Redirect 防护：redirect 必须是安全的相对路径
        if ($redirect && (!preg_match('#^/[^/\\\\]#', $redirect) || strpos($redirect, '://') !== false)) {
            $redirect = '';
        }

        if ($time < (time() - 60)) {
            return $this->error($response, 10101, '已过期');
        }

        $loginSecretKey = Options::get('login_secret_key');
        if (!$loginSecretKey) {
            return $this->error($response, 10101, '未配置 SecretKey');
        }

        $newToken = md5($username . $loginSecretKey . $time);
        if ($token !== $newToken) {
            return $this->error($response, 10101, 'token不正确');
        }

        // 查找或创建用户（仅按用户名查找，不包含邮箱）
        $user = User::findByUsername($username);
        if (!$user) {
            // 输入卫生：SSO 自动注册的用户名同样必须满足白名单，防注入/异常字符入库
            if (!preg_match('/^[a-zA-Z0-9_\-\x{4e00}-\x{9fa5}]{2,30}$/u', $username)) {
                return $this->error($response, 10101, '用户名只允许字母、数字、下划线、横线、中文，2-30个字符');
            }
            $newUid = User::register($username, bin2hex(random_bytes(16)));
            if (!$newUid) {
                return $this->error($response, 10101, '用户注册失败');
            }
            $user = User::findById($newUid);
            if ($name && $user) {
                User::updateName($newUid, $name);
                $user = User::findById($newUid);
            }
        }

        if (!$user) {
            return $this->error($response, 10101, '用户不存在');
        }

        // 禁止管理员通过这种方式登录
        if ((int) ($user->groupid ?? 0) === 1) {
            return $this->error($response, 10101, '为了安全，禁止管理员通过这种方式登录');
        }

        $uid = (int) $user->uid;
        if ($name) {
            User::updateName($uid, $name);
        }

        User::setLastTime($uid);
        User::updateSso($uid, 1);

        // 生成 token
        $tokenTtl = 60 * 60 * 24 * 180; // 180 天
        $userToken = UserToken::createToken($uid, $tokenTtl);

        // 重定向到 LoginByUserToken 页面，让前端处理 localStorage 和 cookie
        $baseUrl = UrlHelper::siteUrl();
        $redirectUri = $redirect ? urldecode($redirect) : '/item/index';
        $loginUrl = $baseUrl . '/web/#/user/loginByUserToken?user_token=' . urlencode($userToken) . '&redirect_uri=' . urlencode($redirectUri);
        return $response->withStatus(302)->withHeader('Location', $loginUrl);
    }

    /**
     * OAuth2 用户名字段的默认查找顺序。
     * 安全性要求：默认值不能包含 name 这类用户可自行修改的显示名字段，
     * 否则攻击者改显示名即可冒充他人账号（CVSS 8.1）。
     */
    private function defaultOauth2UsernameFields(): array
    {
        return ["preferred_username", "username", "login"];
    }

    /**
     * 从 oauth2_form 配置解析用户名字段优先级列表（逗号分隔）。
     * 未配置/空配置时回退到安全默认值。
     */
    private function parseOauth2UsernameFields(array $oauth2Form): array
    {
        $raw = trim((string) ($oauth2Form['username_fields'] ?? ''));
        if ($raw === '') {
            return $this->defaultOauth2UsernameFields();
        }
        $fields = array_values(array_filter(array_map('trim', explode(',', $raw)), function ($v) {
            return $v !== '';
        }));
        return $fields ?: $this->defaultOauth2UsernameFields();
    }

    /**
     * 从 OAuth2 返回的用户信息中提取用户名
     *
     * 安全修复（CVSS 8.1）：旧实现按 IdP 返回数组的键顺序取第一个命中的字段，
     * Gitea 等平台 name（用户可改的显示名）排在 login 之前，改显示名即可登入他人账号。
     * 现按管理员配置的字段优先级顺序查找，第一个非空、非数组值；配置为空时用安全默认顺序。
     *
     * @param array $array 用户信息数组
     * @param array|null $keysToCheck 用户名字段优先级列表，null 用默认值
     * @return string|false 用户名或 false
     */
    private function getUserNameFromOAuth2(array $array, $keysToCheck = null)
    {
        if ($keysToCheck === null) {
            $keysToCheck = $this->defaultOauth2UsernameFields();
        }

        foreach ($keysToCheck as $key) {
            if (!isset($array[$key]) || is_array($array[$key])) {
                continue;
            }
            $value = $array[$key];
            if ($value) {
                return $value;
            }
        }

        foreach ($array as $value) {
            if (is_array($value)) {
                $username = $this->getUserNameFromOAuth2($value, $keysToCheck);
                if ($username) {
                    return $username;
                }
            }
        }

        return false;
    }

    /**
     * OAuth2 登录
     */
    public function oauth2(Request $request, Response $response): Response
    {
        if (!$this->checkComposerPHPVersion()) {
            return $this->error($response, 10101, '该功能需要 PHP 7.0 以上版本');
        }

        $redirect = $this->getParam($request, 'redirect', '');
        // Open Redirect 防护：redirect 必须是安全的相对路径
        if ($redirect && (!preg_match('#^/[^/\\\\]#', $redirect) || strpos($redirect, '://') !== false)) {
            $redirect = '';
        }
        if ($redirect) {
            $_SESSION['redirect'] = $redirect;
        }

        $oauth2Open = Options::get('oauth2_open');
        $oauth2Form = Options::get('oauth2_form');
        $oauth2Form = htmlspecialchars_decode($oauth2Form ?? '');
        $oauth2Form = json_decode($oauth2Form, true);

        if (!$oauth2Open || !$oauth2Form) {
            return $this->error($response, 10101, '尚未启用 OAuth2');
        }

        $clientId = $oauth2Form['client_id'] ?? '';
        $clientSecret = $oauth2Form['client_secret'] ?? '';
        $redirectUri = $oauth2Form['redirectUri'] ?? '';
        $urlAuthorize = $oauth2Form['protocol'] . "://" . $oauth2Form['host'] . $oauth2Form['authorize_path'];
        $urlAccessToken = $oauth2Form['protocol'] . "://" . $oauth2Form['host'] . $oauth2Form['token_path'];
        $urlResourceOwnerDetails = $oauth2Form['protocol'] . "://" . $oauth2Form['host'] . $oauth2Form['resource_path'];
        
        if (strstr($oauth2Form['userinfo_path'] ?? '', "://")) {
            $urlUserInfo = $oauth2Form['userinfo_path'];
        } else {
            $urlUserInfo = $oauth2Form['protocol'] . "://" . $oauth2Form['host'] . $oauth2Form['userinfo_path'];
        }

        // 可选 scope：兼容 OIDC 提供方（如 Authelia、Keycloak）。
        // 这类提供方的 userinfo 端点要求携带 openid scope，否则会返回 insufficient_scope。
        // 留空时保持原有行为（不传 scope），避免对 GitHub/GitLab 等不支持 openid 的提供方造成破坏。
        $scope = trim((string) ($oauth2Form['scope'] ?? ''));

        $providerConfig = [
            'clientId' => $clientId,
            'clientSecret' => $clientSecret,
            'redirectUri' => $redirectUri,
            'urlAuthorize' => $urlAuthorize,
            'urlAccessToken' => $urlAccessToken,
            'urlResourceOwnerDetails' => $urlResourceOwnerDetails,
        ];
        if ($scope !== '') {
            $providerConfig['scopes'] = $scope;
            $providerConfig['scopeSeparator'] = ' ';
        }

        // TLS 证书验证：由 oauth2_form.verify_ssl 开启，未开启时保持历史行为一致
        $verifySsl = in_array($oauth2Form['verify_ssl'] ?? null, [true, 1, '1', 'true'], true);

        $provider = new GenericProvider($providerConfig, [
            'httpClient' => new Client(['verify' => $verifySsl]),
        ]);

        // 如果没有授权码，获取授权 URL
        $code = $this->getParam($request, 'code', '');
        if (!$code) {
            $authorizationUrl = $provider->getAuthorizationUrl($scope !== '' ? ['scope' => $scope] : []);
            $_SESSION['oauth2state'] = $provider->getState();
            return $response->withStatus(302)->withHeader('Location', $authorizationUrl);
        }

        // 检查 state 参数（CSRF 防护）
        // fail-closed：会话里必须存过 state、请求必须带 state、且两者一致才通过。
        // 无论成功失败都清除，state 只能用一次。
        $state = $this->getParam($request, 'state', null);
        $sessionState = $_SESSION['oauth2state'] ?? null;
        unset($_SESSION['oauth2state']);
        if (!is_string($state) || $state === '' || !is_string($sessionState) || !hash_equals($sessionState, $state)) {
            return $this->error($response, 10101, 'Invalid state');
        }

        try {
            // 获取 access token
            $accessToken = $provider->getAccessToken('authorization_code', [
                'code' => $code
            ]);

            $accessTokenString = $accessToken->getToken();

            // 兼容 GitLab：GitLab 不允许同时通过 URL 参数和 Header 传递 token
            $isGitlab = false;
            if (
                (isset($oauth2Form['host']) && stripos($oauth2Form['host'], 'gitlab') !== false)
                || stripos($urlUserInfo, 'gitlab') !== false
                || stripos($urlAccessToken, 'gitlab') !== false
            ) {
                $isGitlab = true;
            }

            if ($isGitlab) {
                // GitLab 不允许同时通过 URL 参数和 Header 传递 token，只走 Header
                $attemptUrls = [$urlUserInfo];
            } else {
                // 标准做法是 Authorization: Bearer 头（RFC 6750）。
                // 部分严格按规范实现的 IdP 会在 URL 带 token 时拒绝请求（如返回 401 invalid_token），
                // 而少数老旧 IdP 又只认 URL 参数，因此先走 Header，失败后降级用 URL 参数重试。
                $attemptUrls = [
                    $urlUserInfo,
                    $urlUserInfo . "?access_token=" . rawurlencode($accessTokenString),
                ];
            }

            // 获取用户信息
            $attemptResults = [];
            $resArray = null;
            foreach ($attemptUrls as $i => $userInfoUrl) {
                $curlHeaders = [
                    "user-agent: showdoc",
                    "accept:application/json"
                ];
                if ($i === 0) {
                    $curlHeaders[] = "Authorization: Bearer {$accessTokenString}";
                }
                $oCurl = curl_init();
                curl_setopt($oCurl, CURLOPT_URL, $userInfoUrl);
                curl_setopt($oCurl, CURLOPT_RETURNTRANSFER, 1);
                curl_setopt($oCurl, CURLOPT_SSL_VERIFYPEER, $verifySsl);
                curl_setopt($oCurl, CURLOPT_SSL_VERIFYHOST, $verifySsl ? 2 : 0);
                curl_setopt($oCurl, CURLOPT_HEADER, 0);
                curl_setopt($oCurl, CURLOPT_HTTPHEADER, $curlHeaders);
                $res = curl_exec($oCurl);
                curl_close($oCurl);
                $attemptResults[] = '第' . ($i + 1) . '次请求（' . ($i === 0 ? 'Bearer头' : 'URL参数') . '）返回：' . $res;
                $resArray = json_decode($res, true);
                if ($resArray) {
                    break;
                }
            }

            if (!$resArray) {
                return $this->error($response, 10101, '登录成功但无法获取用户信息。' . implode('；', $attemptResults));
            }

            $usernameFields = $this->parseOauth2UsernameFields($oauth2Form);
            $username = $this->getUserNameFromOAuth2($resArray, $usernameFields);
            if (!$username) {
                return $this->error(
                    $response,
                    10101,
                    '未在 OAuth2 返回中找到用户名（查找字段：' . implode(', ', $usernameFields) . '）。如果你的平台只返回其他字段，请到 管理后台 → 登录设置 → OAuth2 → 用户名字段 填写。'
                    . ' / Username not found in OAuth2 response (fields checked: ' . implode(', ', $usernameFields) . '). If your IdP only returns other fields, please set them in Admin → Login Settings → OAuth2 → Username Fields.'
                    . ' 返回的内容如下：' . $res
                );
            }

            // 查找或创建用户
            $user = User::findByUsername($username);
            if (!$user) {
                // 输入卫生：SSO 自动注册的用户名同样必须满足白名单，防注入/异常字符入库
                if (!preg_match('/^[a-zA-Z0-9_\-\x{4e00}-\x{9fa5}]{2,30}$/u', $username)) {
                    return $this->error($response, 10101, '用户名只允许字母、数字、下划线、横线、中文，2-30个字符');
                }
                $randomPassword = bin2hex(random_bytes(24));
                $newUid = User::register($username, $randomPassword);
                if (!$newUid) {
                    return $this->error($response, 10101, '用户注册失败');
                }
                $user = User::findById($newUid);
                if (isset($resArray['name']) && $resArray['name']) {
                    User::updateName($newUid, $resArray['name']);
                    $user = User::findById($newUid);
                }
            } else {
                // 禁止管理员通过这种方式登录
                if ((int) ($user->groupid ?? 0) === 1) {
                    return $this->error($response, 10101, '为了安全，禁止管理员通过这种方式登录');
                }

                // 更新用户姓名（如果 OAuth2 返回了 name）
                if (isset($resArray['name']) && $resArray['name']) {
                    User::updateName((int) $user->uid, $resArray['name']);
                }
            }

            if (!$user) {
                return $this->error($response, 10101, '用户不存在');
            }

            User::setLastTime((int) $user->uid);
            User::updateSso((int) $user->uid, 1);

            // 生成 token
            $tokenTtl = 60 * 60 * 24 * 180; // 180 天
            $userToken = UserToken::createToken((int) $user->uid, $tokenTtl);

            // 重定向到 LoginByUserToken 页面，让前端处理 localStorage 和 cookie
            $baseUrl = UrlHelper::siteUrl();
            $redirectUri = isset($_SESSION['redirect']) && $_SESSION['redirect'] ? urldecode($_SESSION['redirect']) : '/item/index';
            if (isset($_SESSION['redirect'])) {
                unset($_SESSION['redirect']);
            }
            $loginUrl = $baseUrl . '/web/#/user/loginByUserToken?user_token=' . urlencode($userToken) . '&redirect_uri=' . urlencode($redirectUri);
            return $response->withStatus(302)->withHeader('Location', $loginUrl);
        } catch (\League\OAuth2\Client\Provider\Exception\IdentityProviderException $e) {
            return $this->error($response, 10101, $e->getMessage());
        } catch (\GuzzleHttp\Exception\TransferException $e) {
            return $this->error($response, 10101, '无法连接OAuth服务器');
        }
    }

    /**
     * CAS 单点登录
     */
    public function cas(Request $request, Response $response): Response
    {
        if (!$this->checkComposerPHPVersion()) {
            return $this->error($response, 10101, '该功能需要 PHP 7.0 以上版本');
        }

        // CAS 配置从 Options 读取
        $casOpen = Options::get('cas_open');
        $casForm = Options::get('cas_form');
        $casForm = htmlspecialchars_decode($casForm ?? '');
        $casForm = json_decode($casForm, true);

        if (!$casOpen || !$casForm) {
            return $this->error($response, 10101, '尚未启用 CAS');
        }

        define("CAS_VERSION_1_0", '1.0');
        define("CAS_VERSION_2_0", '2.0');
        define("CAS_VERSION_3_0", '3.0');

        // 开启 phpCAS debug（可选）
        // \phpCAS::setDebug();

        // 初始化 phpCAS
        $casVersion = $casForm['version'] ?? CAS_VERSION_2_0;
        $casHost = $casForm['host'] ?? '';
        $casPort = (int) ($casForm['port'] ?? 443);
        $casPath = $casForm['path'] ?? '/cas';
        $casServiceUrl = \App\Common\Helper\UrlHelper::siteUrl() . '/server/index.php?s=Api/ExtLogin/cas';

        \phpCAS::client($casVersion, $casHost, $casPort, $casPath, $casServiceUrl);

        // 设置 SSL 验证（可选）
        if (isset($casForm['ca_cert_path']) && $casForm['ca_cert_path']) {
            \phpCAS::setCasServerCACert($casForm['ca_cert_path']);
        } else {
            \phpCAS::setNoCasServerValidation();
        }

        // 处理登出请求
        \phpCAS::handleLogoutRequests();

        // 强制认证
        \phpCAS::forceAuthentication();

        // 获取用户名
        $userName = \phpCAS::getUser();
        if (!$userName) {
            return $this->error($response, 10101, 'CAS 认证失败');
        }

        // 查找或创建用户
        $user = User::findByUsername($userName);
        if (!$user) {
            // 输入卫生：SSO 自动注册的用户名同样必须满足白名单，防注入/异常字符入库
            if (!preg_match('/^[a-zA-Z0-9_\-\x{4e00}-\x{9fa5}]{2,30}$/u', $userName)) {
                return $this->error($response, 10101, '用户名只允许字母、数字、下划线、横线、中文，2-30个字符');
            }
            $newUid = User::register($userName, md5($userName . time() . rand()));
            if (!$newUid) {
                return $this->error($response, 10101, '用户注册失败');
            }
            $user = User::findById($newUid);

            // 尝试获取用户属性（如姓名）
            $attrs = \phpCAS::getAttributes();
            if (isset($attrs['name']) && $attrs['name']) {
                User::updateName($newUid, $attrs['name']);
                $user = User::findById($newUid);
            }
        }

        if (!$user) {
            return $this->error($response, 10101, '用户不存在');
        }

        User::setLastTime((int) $user->uid);
        User::updateSso((int) $user->uid, 1);

        // 生成 token
        $tokenTtl = 60 * 60 * 24 * 180; // 180 天
        $userToken = UserToken::createToken((int) $user->uid, $tokenTtl);

        // 重定向到 LoginByUserToken 页面，让前端处理 localStorage 和 cookie
        $baseUrl = UrlHelper::siteUrl();
        $loginUrl = $baseUrl . '/web/#/user/loginByUserToken?user_token=' . urlencode($userToken) . '&redirect_uri=' . urlencode('/item/index');
        return $response->withStatus(302)->withHeader('Location', $loginUrl);
    }
}

