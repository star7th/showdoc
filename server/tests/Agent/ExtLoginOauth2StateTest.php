<?php

namespace Tests\Agent;

use PHPUnit\Framework\TestCase;
use Illuminate\Database\Capsule\Manager as DB;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\ResponseFactory;
use App\Api\Controller\ExtLoginController;

/**
 * OAuth2 回调 state 校验测试（开源版）—— GHSA-4pxc-mhr8-8h26（登录 CSRF）
 *
 * 覆盖 ExtLoginController::oauth2() 的 state 校验：
 * 会话里必须有 state、请求必须带 state、两者一致（hash_equals）才通过，且校验后一次性清除。
 *
 * 测试环境没有真实 IdP：oauth2_form 指向本机关闭端口（127.0.0.1:9），
 * state 校验通过后会卡在换 token 那步并返回「无法连接OAuth服务器」，
 * 因此「通过校验」的断言是「不是 Invalid state」。
 */
class ExtLoginOauth2StateTest extends TestCase
{
    private const DEAD_HOST = 'http://127.0.0.1:9';

    protected function setUp(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            @session_start();
        }
        $_SESSION = [];

        DB::table('options')->delete();
        $form = [
            'client_id' => 'test-client',
            'client_secret' => 'test-secret',
            'redirectUri' => 'http://localhost/server/Api/extLogin/oauth2',
            'protocol' => 'http',
            'host' => '127.0.0.1:9',
            'authorize_path' => '/authorize',
            'token_path' => '/token',
            'resource_path' => '/resource',
            'userinfo_path' => '/userinfo',
        ];
        DB::table('options')->insert([
            ['option_name' => 'oauth2_open', 'option_value' => '1'],
            ['option_name' => 'oauth2_form', 'option_value' => json_encode($form)],
        ]);
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    /** 直接调用控制器，返回 [http状态码, 解码后的JSON] */
    private function call(array $query): array
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/server/Api/extLogin/oauth2')
            ->withQueryParams($query);
        $response = (new ResponseFactory())->createResponse();
        $res = (new ExtLoginController())->oauth2($request, $response);
        return [$res->getStatusCode(), json_decode((string) $res->getBody(), true) ?: []];
    }

    private function assertInvalidState(array $result): void
    {
        $this->assertSame(10101, $result[1]['error_code'] ?? null, '应返回 10101，实际：' . json_encode($result));
        $this->assertSame('Invalid state', $result[1]['error_message'] ?? null);
    }

    // a. 会话无 state + 请求带任意 state → 拒绝
    public function testNoSessionStateIsRejected(): void
    {
        $this->assertInvalidState($this->call(['code' => 'attacker-code', 'state' => 'x']));
    }

    // b. 会话有 state + 请求 state 不一致 → 拒绝
    public function testMismatchedStateIsRejected(): void
    {
        $_SESSION['oauth2state'] = 'expected-state';
        $this->assertInvalidState($this->call(['code' => 'c', 'state' => 'other-state']));
    }

    // c. 会话有 state + 请求 state 一致 → 通过校验（走到换 token）
    public function testMatchingStatePassesCheck(): void
    {
        $_SESSION['oauth2state'] = 'expected-state';
        $result = $this->call(['code' => 'c', 'state' => 'expected-state']);
        $this->assertNotSame('Invalid state', $result[1]['error_message'] ?? null, json_encode($result));
        $this->assertArrayNotHasKey('oauth2state', $_SESSION, '通过后 state 也应被清除');
    }

    // d. 请求不带 state → 拒绝
    public function testMissingRequestParamIsRejected(): void
    {
        $_SESSION['oauth2state'] = 'expected-state';
        $this->assertInvalidState($this->call(['code' => 'c']));
        $this->assertArrayNotHasKey('oauth2state', $_SESSION, '失败后 state 应被清除');
    }

    // e. 一次性：同一 state 再来一次应被拒绝
    public function testStateIsSingleUse(): void
    {
        $_SESSION['oauth2state'] = 'once';
        $first = $this->call(['code' => 'c', 'state' => 'once']);
        $this->assertNotSame('Invalid state', $first[1]['error_message'] ?? null, json_encode($first));

        $this->assertArrayNotHasKey('oauth2state', $_SESSION);
        $this->assertInvalidState($this->call(['code' => 'c', 'state' => 'once']));
    }

    public function testStateIsClearedAfterFailedCheck(): void
    {
        $_SESSION['oauth2state'] = 'expected-state';
        $this->assertInvalidState($this->call(['code' => 'c', 'state' => 'wrong']));
        $this->assertArrayNotHasKey('oauth2state', $_SESSION);
        // 原本正确的 state 也不能再用
        $this->assertInvalidState($this->call(['code' => 'c', 'state' => 'expected-state']));
    }

    // f. 类型边界：数组
    public function testArrayStateIsRejectedWithoutError(): void
    {
        $_SESSION['oauth2state'] = 'expected-state';
        $this->assertInvalidState($this->call(['code' => 'c', 'state' => ['1']]));
        $this->assertArrayNotHasKey('oauth2state', $_SESSION);
    }

    public function testArrayStateWithNoSessionIsRejectedWithoutError(): void
    {
        $this->assertInvalidState($this->call(['code' => 'c', 'state' => ['1', '2']]));
    }

    // f. 超长串
    public function testVeryLongStateIsRejected(): void
    {
        $_SESSION['oauth2state'] = 'expected-state';
        $this->assertInvalidState($this->call(['code' => 'c', 'state' => str_repeat('A', 100000)]));
    }

    public function testVeryLongMatchingStatePassesCheck(): void
    {
        $long = str_repeat('a', 100000);
        $_SESSION['oauth2state'] = $long;
        $result = $this->call(['code' => 'c', 'state' => $long]);
        $this->assertNotSame('Invalid state', $result[1]['error_message'] ?? null, json_encode($result));
    }

    // f. 特殊字符：前缀相同不算匹配；完全相同（含特殊字符）应通过
    public function testSpecialCharPrefixDoesNotMatch(): void
    {
        $_SESSION['oauth2state'] = 'abc"\'<>&%?=#中文';
        $this->assertInvalidState($this->call(['code' => 'c', 'state' => 'abc"\'<>&%?=#']));
        $this->assertInvalidState($this->call(['code' => 'c', 'state' => 'abc"\'<>&%?=#中文x']));
    }

    public function testSpecialCharExactMatchPassesCheck(): void
    {
        $s = "abc\"'<>&%?=#中文\x7f\x00tail";
        $_SESSION['oauth2state'] = $s;
        $result = $this->call(['code' => 'c', 'state' => $s]);
        $this->assertNotSame('Invalid state', $result[1]['error_message'] ?? null, json_encode($result));
    }

    public function testNonStringSessionStateIsRejected(): void
    {
        $_SESSION['oauth2state'] = ['weird'];
        $this->assertInvalidState($this->call(['code' => 'c', 'state' => 'weird']));
        $this->assertArrayNotHasKey('oauth2state', $_SESSION);
    }
}
