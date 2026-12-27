<?php

namespace Tests\Agent;

use PHPUnit\Framework\TestCase;
use App\Mcp\Handler\PageHandler;
use App\Mcp\Handler\CatalogHandler;
use App\Mcp\Handler\RunapiPageHandler;
use App\Mcp\Handler\ItemHandler;
use App\Mcp\Handler\OpenApiHandler;
use App\Mcp\McpException;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * MCP 写操作记录项目变更日志 + delete_page 进回收站（开源版）
 *
 * 对应 GitHub issue #2626（MCP 改动不写 item_change_log），
 * 以及顺带发现的「MCP delete_page 不进回收站」。
 *
 * 直接 new Handler 后 execute()，用 SQLite 内存库验证：
 *   - create/update/delete 页面、update_page_diff、upsert_page（新建/更新）、
 *     batch_upsert_pages 逐页、create_page_by_comment、restore_page_version 各记一条
 *   - 目录 create/update/delete、RunApi create/update 各记一条
 *   - 失败路径不记
 *   - get_recent_changes 读写闭环（含目录删除可见）
 *   - import_openapi 不记（与网页端导入一致）
 *   - delete_page 后 recycle 表有记录；softDeletePage 失败时返回错误且不记日志
 *
 * 开源版说明：item_change_log 为单表（bootstrap 已建）；recycle 表由 bootstrap 建。注意：MCP 工具名是 import_openapi（工具对外名称 import_open_api）。
 */
class McpChangeLogTest extends TestCase
{
    private PageHandler $page;
    private CatalogHandler $catalog;
    private RunapiPageHandler $runapi;

    private int $uid = 100;
    private int $itemId = 1;
    private int $runapiItemId = 3;

    // ------------------------------------------------------------------
    //  辅助
    // ------------------------------------------------------------------

    private function writeToken(object $handler, int $uid = 100): void
    {
        $handler->setTokenInfo([
            'uid'        => $uid,
            'permission' => 'write',
            'scope'      => 'all',
            'token_type' => 'user_token',
        ]);
    }

    private function insertUser(int $uid, string $username): void
    {
        DB::table('user')->insert([
            'uid' => $uid, 'username' => $username, 'groupid' => 0,
        ]);
    }

    private function insertItem(int $itemId, string $name, int $uid = 100, int $itemType = 1): void
    {
        DB::table('item')->insert([
            'item_id' => $itemId, 'item_name' => $name,
            'uid' => $uid, 'item_type' => $itemType, 'is_del' => 0,
        ]);
    }

    private function insertCatalog(int $catId, int $itemId, string $name, int $parentCatId = 0): void
    {
        DB::table('catalog')->insert([
            'cat_id' => $catId, 'item_id' => $itemId, 'cat_name' => $name,
            'parent_cat_id' => $parentCatId, 's_number' => 99, 'addtime' => time(), 'level' => 1,
        ]);
    }

    private function insertPage(int $pageId, int $itemId, string $title, string $content = '内容'): void
    {
        DB::table('page')->insert([
            'page_id' => $pageId, 'item_id' => $itemId, 'cat_id' => 0,
            'page_title' => $title, 'page_content' => $content,
            'is_del' => 0, 'addtime' => time(),
            'author_uid' => $this->uid, 'author_username' => 'testuser',
        ]);
    }

    private function insertPageHistory(int $pageId, int $versionId, string $title, string $content): void
    {
        DB::table('page_history')->insert([
            'page_history_id' => $versionId, 'page_id' => $pageId, 'item_id' => $this->itemId,
            'cat_id' => 0, 'page_title' => $title, 'page_content' => $content,
            'addtime' => time(), 'author_uid' => $this->uid, 'author_username' => 'testuser',
        ]);
    }

    /** 当前全部变更日志（按写入顺序） */
    private function logs(): array
    {
        return DB::table('item_change_log')->orderBy('id')->get()->all();
    }

    /** 断言自 $since 以来新增的第一条日志与期望一致，返回新增条数 */
    private function assertNextLog(int $since, string $action, string $type, ?int $objectId = null, ?string $name = null, ?string $remark = null, int $itemId = 1): int
    {
        $rows = array_slice($this->logs(), $since);
        $count = count($rows);
        $this->assertGreaterThanOrEqual(1, $count, "应记录一条 {$action}/{$type} 变更日志，实际没有");
        $row = $rows[0];
        $this->assertSame($action, $row->op_action_type);
        $this->assertSame($type, $row->op_object_type);
        $this->assertSame($this->uid, (int) $row->uid, '操作人应为当前 token 的 uid');
        $this->assertSame($itemId, (int) $row->item_id, 'item_id 应为对象所属项目');
        if ($objectId !== null) {
            $this->assertSame($objectId, (int) $row->op_object_id);
        }
        if ($name !== null) {
            $this->assertSame($name, $row->op_object_name);
        }
        if ($remark !== null) {
            $this->assertSame($remark, $row->remark);
        }
        return $count;
    }

    private function validRunapiContent(): array
    {
        return [
            'info'     => ['url' => '/api/test', 'method' => 'post', 'name' => '测试接口'],
            'request'  => ['params' => [], 'headers' => [], 'query' => []],
            'response' => [],
        ];
    }

    protected function setUp(): void
    {
        $this->page = new PageHandler();
        $this->catalog = new CatalogHandler();
        $this->runapi = new RunapiPageHandler();

        foreach (['item_change_log', 'recycle', 'page', 'page_history', 'catalog', 'item', 'user'] as $table) {
            DB::table($table)->delete();
        }
        // 上一个用例若失败可能残留触发器
        DB::statement('DROP TRIGGER IF EXISTS fail_page_soft_delete');

        $this->insertUser($this->uid, 'testuser');
        $this->insertItem($this->itemId, '测试项目', $this->uid);
        $this->insertItem($this->runapiItemId, 'RunApi项目', $this->uid, 3);

        $this->writeToken($this->page, $this->uid);
        $this->writeToken($this->catalog, $this->uid);
        $this->writeToken($this->runapi, $this->uid);
    }

    protected function tearDown(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS fail_page_soft_delete');
    }

    // ==================================================================
    //  页面
    // ==================================================================

    public function testCreatePageLogsCreate(): void
    {
        $ret = $this->page->execute('create_page', [
            'item_id' => $this->itemId, 'page_title' => '新建页面', 'page_content' => '内容',
        ]);
        $this->assertSame(1, $this->assertNextLog(0, 'create', 'page', (int) $ret['page_id'], '新建页面'));
    }

    public function testUpdatePageLogsUpdate(): void
    {
        $this->insertPage(10, $this->itemId, '页面A', 'old');
        $this->page->execute('update_page', ['page_id' => 10, 'page_content' => 'new']);
        $this->assertSame(1, $this->assertNextLog(0, 'update', 'page', 10, '页面A'));
    }

    public function testUpdatePageDiffLogsExactlyOneUpdate(): void
    {
        $this->insertPage(10, $this->itemId, '页面A', 'hello world');
        $this->page->execute('update_page_diff', [
            'page_id' => 10,
            'diffs'   => [['old_text' => 'world', 'new_text' => 'showdoc']],
        ]);
        $this->assertSame(1, $this->assertNextLog(0, 'update', 'page', 10, '页面A'));
    }

    public function testUpsertPageLogsCreateThenUpdate(): void
    {
        $ret = $this->page->execute('upsert_page', [
            'item_id' => $this->itemId, 'page_title' => ' Upsert页 ', 'page_content' => 'v1',
        ]);
        $pageId = (int) $ret['page_id'];
        $this->assertSame(1, $this->assertNextLog(0, 'create', 'page', $pageId, 'Upsert页'));

        $this->page->execute('upsert_page', [
            'item_id' => $this->itemId, 'page_title' => 'Upsert页', 'page_content' => 'v2',
        ]);
        $this->assertSame(1, $this->assertNextLog(1, 'update', 'page', $pageId, 'Upsert页'));
    }

    public function testBatchUpsertPagesLogsPerPage(): void
    {
        $ret = $this->page->execute('batch_upsert_pages', [
            'item_id' => $this->itemId,
            'pages'   => [
                ['page_title' => '批量1', 'page_content' => 'a'],
                ['page_title' => '批量2', 'page_content' => 'b'],
                ['page_title' => '批量3', 'page_content' => 'c'],
            ],
        ]);
        $this->assertSame(3, $ret['success_count']);
        $rows = $this->logs();
        $this->assertCount(3, $rows, 'batch_upsert_pages 应逐页记录');
        $this->assertSame(['批量1', '批量2', '批量3'], array_map(function ($r) {
            return $r->op_object_name;
        }, $rows));
        foreach ($rows as $r) {
            $this->assertSame('create', $r->op_action_type);
            $this->assertSame('page', $r->op_object_type);
        }
    }

    public function testCreatePageByCommentLogsCreate(): void
    {
        $comment = "/**\n * showdoc\n * @title 注释建的页面\n * @method post\n * @url /api/comment\n */";
        $ret = $this->page->execute('create_page_by_comment', [
            'item_id' => $this->itemId, 'comment_content' => $comment,
        ]);
        $this->assertSame(1, $this->assertNextLog(0, 'create', 'page', (int) $ret['page_id'], '注释建的页面'));
    }

    public function testCreatePageByCommentLogsUpdateWhenPageExists(): void
    {
        $this->insertPage(10, $this->itemId, '注释建的页面');
        $comment = "/**\n * showdoc\n * @title 注释建的页面\n * @method post\n * @url /api/comment\n */";
        $ret = $this->page->execute('create_page_by_comment', [
            'item_id' => $this->itemId, 'comment_content' => $comment,
        ]);
        $this->assertSame(10, (int) $ret['page_id']);
        $this->assertSame(1, $this->assertNextLog(0, 'update', 'page', 10, '注释建的页面'));
    }

    public function testRestorePageVersionLogsWithRemark(): void
    {
        $this->insertPage(10, $this->itemId, '页面A', 'current');
        $this->insertPageHistory(10, 77, '页面A', 'historical');
        $this->page->execute('restore_page_version', ['page_id' => 10, 'version_id' => 77]);
        $this->assertSame(1, $this->assertNextLog(0, 'update', 'page', 10, '页面A', '恢复到版本 77'));
    }

    // ==================================================================
    //  delete_page：变更日志 + 回收站
    // ==================================================================

    public function testDeletePageLogsDeleteWithOriginalTitle(): void
    {
        $this->insertPage(10, $this->itemId, '要删的页面');
        $this->page->execute('delete_page', ['page_id' => 10]);
        $this->assertSame(1, $this->assertNextLog(0, 'delete', 'page', 10, '要删的页面'));
    }

    public function testDeletePageGoesToRecycle(): void
    {
        $this->insertPage(10, $this->itemId, '要删的页面');
        $ret = $this->page->execute('delete_page', ['page_id' => 10]);
        $this->assertSame('页面已删除', $ret['message']);

        $recycle = DB::table('recycle')->where('page_id', 10)->first();
        $this->assertNotNull($recycle, 'MCP 删除的页面应进入回收站');
        $this->assertSame($this->itemId, (int) $recycle->item_id);
        $this->assertSame('要删的页面', $recycle->page_title);
        $this->assertSame($this->uid, (int) $recycle->del_by_uid);
        $this->assertSame('testuser', $recycle->del_by_username);
        $this->assertSame(1, (int) DB::table('page')->where('page_id', 10)->value('is_del'));
    }

    public function testDeletePageReturnsErrorAndLogsNothingWhenSoftDeleteFails(): void
    {
        $this->insertPage(10, $this->itemId, '删不掉的页面');
        // 让 page 表的软删除 update 抛错 → Page::softDeletePage 捕获后静默返回 false
        DB::statement("CREATE TRIGGER fail_page_soft_delete BEFORE UPDATE ON page
            WHEN NEW.is_del = 1 BEGIN SELECT RAISE(ABORT, 'soft delete blocked'); END");

        try {
            $this->page->execute('delete_page', ['page_id' => 10]);
            $this->fail('softDeletePage 失败时 delete_page 不应返回成功');
        } catch (McpException $e) {
            $this->assertStringContainsString('删除失败', $e->getMessage());
        }
        $this->assertCount(0, $this->logs(), '删除失败不应记录变更日志');
        $this->assertSame(0, (int) DB::table('page')->where('page_id', 10)->value('is_del'));
        // 既有行为（网页端同样）：softDeletePage 先写 recycle 再更新 is_del，更新失败时 recycle 行会残留。本次不修，只钉住现状
        $this->assertNotNull(DB::table('recycle')->where('page_id', 10)->first(), 'softDeletePage 失败后 recycle 残留行是既有行为');
    }

    // ==================================================================
    //  目录
    // ==================================================================

    public function testCatalogCreateUpdateDelete(): void
    {
        $ret = $this->catalog->execute('create_catalog', [
            'item_id' => $this->itemId, 'cat_name' => '目录A',
        ]);
        $catId = (int) $ret['cat_id'];
        $this->assertSame(1, $this->assertNextLog(0, 'create', 'catalog', $catId, '目录A'));

        $this->catalog->execute('update_catalog', ['cat_id' => $catId, 'cat_name' => '目录A改']);
        $this->assertSame(1, $this->assertNextLog(1, 'update', 'catalog', $catId, '目录A改'));

        $this->catalog->execute('delete_catalog', ['cat_id' => $catId]);
        $this->assertSame(1, $this->assertNextLog(2, 'delete', 'catalog', $catId, '目录A改'));
    }

    // ==================================================================
    //  RunApi
    // ==================================================================

    public function testRunapiCreateUpdateLogs(): void
    {
        $ret = $this->runapi->execute('create_runapi_page', [
            'item_id' => $this->runapiItemId, 'page_title' => '接口A', 'page_content' => $this->validRunapiContent(),
        ]);
        $pageId = (int) $ret['page_id'];
        $this->assertSame(1, $this->assertNextLog(0, 'create', 'page', $pageId, '接口A', null, $this->runapiItemId));

        $content = $this->validRunapiContent();
        $content['info']['url'] = '/api/test2';
        $this->runapi->execute('update_runapi_page', ['page_id' => $pageId, 'page_content' => $content]);
        $this->assertSame(1, $this->assertNextLog(1, 'update', 'page', $pageId, '接口A', null, $this->runapiItemId));
    }

    // ==================================================================
    //  失败路径 / 不记
    // ==================================================================

    public function testFailedWriteLogsNothing(): void
    {
        $this->insertPage(10, $this->itemId, '页面A', 'old');
        // 无变更
        try {
            $this->page->execute('update_page', ['page_id' => 10]);
            $this->fail('应抛异常');
        } catch (McpException $e) {
        }
        // 标题重复
        try {
            $this->page->execute('create_page', [
                'item_id' => $this->itemId, 'page_title' => '页面A', 'page_content' => 'x',
            ]);
            $this->fail('应抛异常');
        } catch (McpException $e) {
        }
        $this->assertCount(0, $this->logs(), '失败路径不应记录变更日志');
    }

    public function testImportOpenApiLogsNothing(): void
    {
        $json = file_get_contents(dirname(__DIR__) . '/fixtures/openapi3-no-content.json');
        $handler = new OpenApiHandler();
        $this->writeToken($handler, $this->uid);
        $ret = $handler->execute('import_openapi', [
            'item_id' => $this->itemId, 'openapi_content' => $json, 'format' => 'markdown',
        ]);
        $this->assertSame(1, $ret['page_count'], '前置条件：import_open_api 应建 1 个页面');
        $this->assertGreaterThan(0, DB::table('page')->where('item_id', $this->itemId)->count(), '前置条件：导入应落盘页面');
        $this->assertCount(0, $this->logs(), 'import_openapi 不记变更日志（与网页端导入一致）');
    }

    // ==================================================================
    //  get_recent_changes 读写闭环
    // ==================================================================

    public function testGetRecentChangesRoundTrip(): void
    {
        $cat = $this->catalog->execute('create_catalog', ['item_id' => $this->itemId, 'cat_name' => '目录A']);
        $catId = (int) $cat['cat_id'];
        $page = $this->page->execute('create_page', [
            'item_id' => $this->itemId, 'page_title' => '闭环页面', 'page_content' => 'x', 'cat_id' => $catId,
        ]);
        $this->page->execute('update_page', ['page_id' => $page['page_id'], 'page_content' => 'y']);
        $this->page->execute('delete_page', ['page_id' => $page['page_id']]);
        $this->catalog->execute('delete_catalog', ['cat_id' => $catId]);

        $handler = new ItemHandler();
        $handler->setTokenInfo([
            'uid' => $this->uid, 'permission' => 'read', 'scope' => 'all', 'token_type' => 'user_token',
        ]);
        $ret = $handler->execute('get_recent_changes', ['item_id' => $this->itemId, 'limit' => 50]);

        $combos = array_map(function ($r) {
            return $r['op_action_type'] . ':' . $r['op_object_type'] . ':' . $r['op_object_name'];
        }, $ret['list']);
        $this->assertSame([
            'delete:catalog:目录A',
            'delete:page:闭环页面',
            'update:page:闭环页面',
            'create:page:闭环页面',
            'create:catalog:目录A',
        ], $combos);
        $this->assertSame(5, $ret['total']);
        $this->assertSame('testuser', $ret['list'][0]['username']);
    }
}
