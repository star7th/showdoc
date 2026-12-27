<?php
/**
 * Mock LLM Server（仅用于 #2625 工具调用 arguments 回传测试）
 *
 * 模拟 OpenAI 兼容的流式 chat/completions 接口：
 *   - 第一轮（请求里没有 tool 消息）：从最后一条 user 消息里取 scenario，
 *     形如 "args:<base64>"，把解码出的字符串当作模型产出的 function.arguments，
 *     拆成两段分片下发（覆盖流式拼接），finish_reason=tool_calls。
 *   - 第二轮（请求里已有 tool 消息）：返回纯文本，finish_reason=stop。
 *   - 每次请求把收到的 assistant.tool_calls[].function.arguments 追加写入
 *     环境变量 MOCK_LLM_LOG 指定的文件（JSON 行），供测试断言回传内容。
 */

header('Content-Type: text/event-stream');
header('Cache-Control: no-cache');

$body = json_decode((string) file_get_contents('php://input'), true) ?: [];
$messages = $body['messages'] ?? [];

$assistantArgs = [];
foreach ($messages as $msg) {
    if (($msg['role'] ?? '') === 'assistant' && !empty($msg['tool_calls'])) {
        foreach ($msg['tool_calls'] as $tc) {
            $assistantArgs[] = [
                'name'      => $tc['function']['name'] ?? null,
                'arguments' => $tc['function']['arguments'] ?? null,
            ];
        }
    }
}
$logFile = getenv('MOCK_LLM_LOG') ?: sys_get_temp_dir() . '/showdoc-mock-llm-requests.log';
file_put_contents($logFile, json_encode([
    'messages' => count($messages),
    'assistant_args' => $assistantArgs,
], JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);

$hasToolMessage = false;
$scenario = '';
foreach (array_reverse($messages) as $msg) {
    if (($msg['role'] ?? '') === 'tool') {
        $hasToolMessage = true;
    }
    if ($scenario === '' && ($msg['role'] ?? '') === 'user') {
        $scenario = (string) ($msg['content'] ?? '');
    }
}

function chunk(array $delta, $finishReason = null): string
{
    return 'data: ' . json_encode(['choices' => [['delta' => $delta, 'finish_reason' => $finishReason]]], JSON_UNESCAPED_UNICODE) . "\n\n";
}

if ($hasToolMessage || strpos($scenario, 'args:') !== 0) {
    echo chunk(['content' => '工具已处理'], null);
    echo chunk([], 'stop');
    echo "data: [DONE]\n\n";
    exit;
}

$raw = base64_decode(substr($scenario, 5), true);
// 在 UTF-8 字符边界处切开（真实 provider 的 delta 不会切断多字节字符）
$cut = intdiv(strlen($raw), 2);
while ($cut > 0 && $cut < strlen($raw) && (ord($raw[$cut]) & 0xC0) === 0x80) {
    $cut++;
}
echo chunk(['tool_calls' => [['index' => 0, 'id' => 'call_args_1', 'type' => 'function', 'function' => ['name' => 'get_page', 'arguments' => substr($raw, 0, $cut)]]]], null);
echo chunk(['tool_calls' => [['index' => 0, 'function' => ['arguments' => substr($raw, $cut)]]]], null);
echo chunk([], 'tool_calls');
echo "data: [DONE]\n\n";
