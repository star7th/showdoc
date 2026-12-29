<?php

namespace Tests\Agent;

use PHPUnit\Framework\TestCase;
use App\Api\Controller\ExtLoginController;

/**
 * OAuth2 用户名字段提取测试（开源版）—— 用户名冒充修复（CVSS 8.1）
 *
 * 旧实现按 IdP 返回数组的键顺序取第一个命中的字段，
 * Gitea 下 name（用户可改的显示名）排在 login 之前，改显示名即可冒充他人账号。
 * 修复后按配置的字段优先级顺序查找，默认 preferred_username,username,login（不含 name）。
 */
class OAuth2UsernameFieldTest extends TestCase
{
    /**
     * 通过反射调用 private getUserNameFromOAuth2，可传入自定义字段优先级
     */
    private function extract(array $userInfo, ?array $fields = null)
    {
        $method = new \ReflectionMethod(ExtLoginController::class, 'getUserNameFromOAuth2');
        $method->setAccessible(true);
        return $method->invoke(new ExtLoginController(), $userInfo, $fields);
    }

    private function defaultFields(): array
    {
        $method = new \ReflectionMethod(ExtLoginController::class, 'defaultOauth2UsernameFields');
        $method->setAccessible(true);
        return $method->invoke(new ExtLoginController());
    }

    public function testDefaultOrderPrefersLoginOverName()
    {
        // Gitea 典型返回：name（可改显示名）在前、login 在后
        // 默认顺序不含 name，必须取 login=bob
        $this->assertSame('bob', $this->extract([
            'name' => 'alice',
            'login' => 'bob',
        ], $this->defaultFields()));
    }

    public function testConfiguredOrderLoginFirst()
    {
        // 管理员配置 login,name：即使 name 在返回里靠前，也取 login
        $this->assertSame('bob', $this->extract([
            'name' => 'alice',
            'login' => 'bob',
        ], ['login', 'name']));
    }

    public function testConfiguredNameField()
    {
        // 管理员显式配置 name 时允许取 name（自主选择，不拦）
        $this->assertSame('alice', $this->extract([
            'name' => 'alice',
            'login' => 'bob',
        ], ['name']));
    }

    public function testOnlyNameWithSafeDefaultFails()
    {
        // IdP 只返回 name 时，默认顺序下取不到用户名（返回 false → 登录失败）
        $this->assertFalse($this->extract([
            'name' => 'alice',
        ], $this->defaultFields()));
    }

    public function testNestedSubarrayStillWorks()
    {
        // 递归子数组逻辑保留：字段嵌套在 data 下仍能取到
        $this->assertSame('carol', $this->extract([
            'sub' => [
                'preferred_username' => 'carol',
            ],
            'name' => 'dave',
        ], $this->defaultFields()));
    }

    public function testNestedSubarrayHonorsConfiguredFields()
    {
        // 递归进子数组时也要透传配置字段：配置 login 时，嵌套在 data 里的 login 要能取到
        $this->assertSame('erin', $this->extract([
            'data' => [
                'name' => 'frank',
                'login' => 'erin',
            ],
        ], ['login']));
    }

    public function testEmptyAndArrayValuesSkipped()
    {
        // 空字符串、数组值跳过，取下一个非空非数组字段
        $this->assertSame('bob', $this->extract([
            'preferred_username' => '',
            'username' => ['nested'],
            'login' => 'bob',
        ], $this->defaultFields()));
    }

    public function testParseUsernameFieldsDefaultOnEmpty()
    {
        // 配置为空/缺失时回退安全默认值
        $method = new \ReflectionMethod(ExtLoginController::class, 'parseOauth2UsernameFields');
        $method->setAccessible(true);
        $controller = new ExtLoginController();
        $this->assertSame($this->defaultFields(), $method->invoke($controller, []));
        $this->assertSame($this->defaultFields(), $method->invoke($controller, ['username_fields' => '']));
        $this->assertSame($this->defaultFields(), $method->invoke($controller, ['username_fields' => '  , , ']));
    }

    public function testParseUsernameFieldsCustom()
    {
        $method = new \ReflectionMethod(ExtLoginController::class, 'parseOauth2UsernameFields');
        $method->setAccessible(true);
        $controller = new ExtLoginController();
        $this->assertSame(['login', 'name'], $method->invoke($controller, ['username_fields' => ' login , name ,']));
        $this->assertSame(['sub.user'], $method->invoke($controller, ['username_fields' => 'sub.user']));
    }
}
