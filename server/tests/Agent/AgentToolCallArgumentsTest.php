<?php

namespace Tests\Agent;

use PHPUnit\Framework\TestCase;
use Illuminate\Database\Capsule\Manager as DB;
use DI\Container;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\ResponseInterface as Response;

/**
 * Agent 工具调用 arguments 回传测试（GitHub issue #2625，开源版）
 *
 * 现象：无参数工具调用时，解析阶段 json_decode($args, true) 把 "{}" 变成 []，
 * 回填 assistant 消息时被序列化成 "[]"，严格的 provider 会拒绝。
 *
 * 通过启动 PHP 内置 Web Server 作为 mock LLM（tests/fixtures/mock-llm-arguments/router.php），
 * 走真实的 AgentController::agent() 工具循环：第一轮 LLM 返回 tool_call，
 * 第二轮 LLM 收到的 assistant.tool_calls[].function.arguments 即被测对象。
 *
 * 覆盖：
 *   - 空参数 "{}"  → 回传 "{}"（修复前是 "[]"）
 *   - 嵌套空对象 {"o":{}} 保持对象（修复前变成 "o":[]）
 *   - 非法 / 半截 JSON → 走兜底 "{}"，不崩
 *   - 字面量 null / 空参数 → 走兜底 "{}"
 *   - 顶层是数组 [1,2] → 走兜底（与 callMcpTool 发给 MCP 的 (object) 转换一致）
 *   - 带中文的非空参数原样保留（字节级，含空白格式）
 *
 * 说明：MCP 在测试环境不可用，工具执行返回错误结果，但循环仍会把结果回传给 LLM，
 * 不影响对回传 arguments 的断言。
 */
class AgentToolCallArgumentsTest extends TestCase
{
    /** 日志文件名带进程号，避免多个测试进程并行时互相追加/覆盖 */
    private static function logPath(): string
    {
        return sys_get_temp_dir() . '/showdoc-mock-llm-requests-' . getmypid() . '.log';
    }

    /** @var \Slim\App */
    private $app;

    /** @var resource|null */
    private static $serverProc;

    /** @var int */
    private static $port = 0;

    protected function setUp(): void
    {
        $this->startMockServer();

        foreach (['options', 'user', 'user_token', 'ai_chat_sessions', 'ai_chat_messages', 'item', 'item_member'] as $table) {
            DB::table($table)->delete();
        }
        @unlink(self::logPath());

        DB::table('options')->insert([
            ['option_name' => 'open_ai_host', 'option_value' => 'http://127.0.0.1:' . self::$port],
            ['option_name' => 'open_ai_key', 'option_value' => 'mock-token'],
            ['option_name' => 'ai_model_name', 'option_value' => 'mock-model'],
        ]);
        DB::table('user')->insert(['uid' => 900, 'username' => 'argsuser', 'groupid' => 0]);

        $this->app = $this->createApp();
    }

    protected function tearDown(): void
    {
        if (self::$serverProc) {
            @proc_terminate(self::$serverProc);
            @proc_close(self::$serverProc);
            self::$serverProc = null;
        }
        @unlink(self::logPath());
    }

    // ------------------------------------------------------------------
    //  用例
    // ------------------------------------------------------------------

    /** @return array<string, array{string, string}> 原始 arguments → 期望回传 */
    public static function provider(): array
    {
        return [
            '空参数 {}'              => ['{}', '{}'],
            '字面量 null'            => ['null', '{}'],
            '嵌套空对象保持对象'      => ['{"title":"中文页面","o":{}}', '{"title":"中文页面","o":{}}'],
            '非法 JSON'              => ['not json at all', '{}'],
            '半截 JSON（输出被截断）' => ['{"page_id": 12, "title": "半截', '{}'],
            '纯空白'                 => ['   ', '{}'],
            '顶层是数组'              => ['[1,2]', '{"0":1,"1":2}'],
            '带中文的非空参数原样保留' => ['{ "title": "中文页面", "tags": ["标签A"], "meta": {} }', '{ "title": "中文页面", "tags": ["标签A"], "meta": {} }'],
            '前后带空白的对象'      => ["\n {\"a\": 1} \n", "\n {\"a\": 1} \n"],
            '带 BOM（解码失败走兜底）' => ["\xEF\xBB\xBF{\"a\":1}", '{}'],
        ];
    }

    /** @dataProvider provider */
    public function testArgumentsSentBackToLlm(string $rawArguments, string $expected): void
    {
        $output = $this->callAgent('args:' . base64_encode($rawArguments));
        $this->assertStringContainsString('[DONE]', $output);

        $second = $this->secondRequest();
        $this->assertNotNull($second, 'mock LLM 应收到第二轮请求（工具结果回传后）');
        $this->assertCount(1, $second['assistant_args']);
        $this->assertSame('get_page', $second['assistant_args'][0]['name']);
        $this->assertSame($expected, $second['assistant_args'][0]['arguments']);
    }

    /** 回传的 arguments 必须是合法的 JSON 对象（provider 对 input 的硬性要求） */
    public function testEmptyArgumentsIsJsonObjectNotArray(): void
    {
        $this->callAgent('args:' . base64_encode('{}'));
        $args = $this->secondRequest()['assistant_args'][0]['arguments'];
        $decoded = json_decode($args);
        $this->assertEquals(JSON_ERROR_NONE, json_last_error());
        $this->assertInstanceOf(\stdClass::class, $decoded);
    }

    // ------------------------------------------------------------------
    //  辅助
    // ------------------------------------------------------------------

    private function callAgent(string $message): string
    {
        $token = bin2hex(random_bytes(16));
        DB::table('user_token')->insert([
            'uid' => 900, 'token' => $token, 'token_expire' => time() + 86400,
            'ip' => '127.0.0.1', 'addtime' => time(), 'user_agent' => 'PHPUnit',
        ]);
        $sessionId = (int) DB::table('ai_chat_sessions')->insertGetId([
            'uid' => 900, 'item_id' => 0, 'last_message_at' => time(), 'created_at' => time(), 'is_del' => 0,
        ]);

        $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/ai/agent')
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('X-API-Token', $token);
        $request = $request->withParsedBody([
            'message' => $message, 'session_id' => $sessionId, 'item_id' => 0, 'user_token' => $token,
        ]);

        ob_start();
        ob_start();
        $this->app->handle($request);
        ob_end_flush();
        return (string) ob_get_clean();
    }

    private function secondRequest(): ?array
    {
        $lines = array_values(array_filter(explode("\n", (string) file_get_contents(self::logPath()))));
        $this->assertGreaterThanOrEqual(2, count($lines), 'mock LLM 应收到两轮请求');
        return json_decode(end($lines), true);
    }

    private function createApp(): \Slim\App
    {
        AppFactory::setContainer(new Container());
        $app = AppFactory::create();
        $app->post('/api/ai/agent', function (Request $request, Response $response) {
            return (new \App\Api\Controller\AgentController())->agent($request, $response);
        });
        $app->addBodyParsingMiddleware();
        $app->addErrorMiddleware(true, true, true);
        return $app;
    }

    private function startMockServer(): void
    {
        if (self::$serverProc && proc_get_status(self::$serverProc)['running']) {
            return;
        }
        $router = dirname(__DIR__) . '/fixtures/mock-llm-arguments/router.php';
        // 并行跑时探测到的空闲端口可能被别的进程同时占用（php -S 绑定失败即退出），
        // 所以每个端口启动后都要确认子进程还活着，否则换下一个；起点按进程号错开，减少抢同一端口。
        for ($n = 0; $n < 200; $n++) {
            $port = 18700 + ((getmypid() + $n) % 200);
            $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
            if ($fp) {
                fclose($fp);
                continue;
            }
            self::$port = $port;
            self::$serverProc = proc_open(
                ['php', '-S', '127.0.0.1:' . $port, $router],
                [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
                $pipes,
                null,
                (getenv() ?: []) + ['MOCK_LLM_LOG' => self::logPath()]
            );
            for ($i = 0; $i < 100; $i++) {
                $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
                // 连上的可能不是自己起的进程：确认自己的子进程仍活着才算启动成功
                usleep(100000);
                if (!proc_get_status(self::$serverProc)['running']) {
                    break; // 绑定失败，端口被抢
                }
                if ($fp) {
                    fclose($fp);
                    return;
                }
                usleep(50000);
            }
        }
        $this->fail('mock LLM server 启动失败');
    }
}
