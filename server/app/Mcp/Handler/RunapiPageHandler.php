<?php

namespace App\Mcp\Handler;

use App\Mcp\McpHandler;
use App\Mcp\McpError;
use App\Mcp\McpException;
use App\Model\Page;
use App\Model\PageHistory;
use App\Model\Catalog;
use App\Model\Item;
use App\Common\Helper\ContentCodec;
use Illuminate\Database\Capsule\Manager as DB;

class RunapiPageHandler extends McpHandler
{
  public function getSupportedOperations(): array
  {
    return [
      'get_runapi_page',
      'create_runapi_page',
      'update_runapi_page',
      'upsert_runapi_page',
    ];
  }

  public function execute(string $operation, array $params = [])
  {
    switch ($operation) {
      case 'get_runapi_page':
        return $this->getRunapiPage($params);

      case 'create_runapi_page':
        return $this->createRunapiPage($params);

      case 'update_runapi_page':
        return $this->updateRunapiPage($params);

      case 'upsert_runapi_page':
        return $this->upsertRunapiPage($params);

      default:
        McpError::throw(McpError::METHOD_NOT_FOUND, "操作不存在: {$operation}");
    }
  }

  private function getRunapiPage(array $params): array
  {
    $pageId = (int) ($params['page_id'] ?? 0);
    $itemId = (int) ($params['item_id'] ?? 0);
    $pageTitle = trim($params['page_title'] ?? '');

    if ($pageId <= 0 && ($itemId <= 0 || $pageTitle === '')) {
      McpError::throw(McpError::INVALID_PARAMS, '请提供 page_id 或 item_id + page_title');
    }

    if ($pageId <= 0 && $itemId > 0 && $pageTitle !== '') {
      $tableName = Page::tableForItem($itemId);
      $pageRow = DB::table($tableName)
        ->where('item_id', $itemId)
        ->where('page_title', $pageTitle)
        ->where('is_del', 0)
        ->first();
      if (!$pageRow) {
        McpError::throw(McpError::RESOURCE_NOT_FOUND, '页面不存在或无权访问');
      }
      $pageId = (int) $pageRow->page_id;
    }

    $shard = $this->findPageInShard($pageId);
    $pageObj = $shard['page'];
    $itemId = $shard['itemId'];

    // 先做页面级权限校验，再区分 item_type/存在性，避免差异化报错泄露页面存在性
    $this->requirePageReadPermission($itemId);

    $item = Item::findById($itemId);
    if (!$item || (int) $item->item_type !== 3) {
      McpError::throw(McpError::OPERATION_FAILED, '该页面不属于RunApi项目（item_type不为3）');
    }

    $page = (array) $pageObj;
    if ((int) ($page['is_del'] ?? 0) === 1) {
      McpError::throw(McpError::RESOURCE_NOT_FOUND, '页面不存在或无权访问');
    }

    // 成员目录级权限：受限成员只能读取被授权目录下的页面
    $this->requirePageCatPermission($itemId, (int) ($page['cat_id'] ?? 0));

    if (($page['is_draft'] ?? 0) == 1) {
      $authorUid = (int) ($page['author_uid'] ?? 0);
      $currentUid = $this->getUid();
      if ($currentUid <= 0 || $currentUid !== $authorUid) {
        McpError::throw(McpError::RESOURCE_NOT_FOUND, '该页面是草稿状态，暂不可访问');
      }
    }

    $content = $page['page_content'] ?? '';
    $pageContent = json_decode($content, true);
    if ($pageContent === null && $content !== '') {
      $pageContent = ['raw' => $content];
    }

    $contentHash = substr(md5($page['page_content'] ?? ''), 0, 12);

    $catId = (int) ($page['cat_id'] ?? 0);
    $catName = '';
    if ($catId > 0) {
      $catalog = DB::table('catalog')
        ->where('cat_id', $catId)
        ->first();
      if ($catalog) {
        $catName = $catalog->cat_name ?? '';
      }
    }

    $addtime = date('Y-m-d H:i:s', (int) ($page['addtime'] ?? time()));

    return [
      'page_id' => (int) $page['page_id'],
      'page_title' => $page['page_title'],
      'item_id' => $itemId,
      'cat_id' => $catId,
      'cat_name' => $catName,
      'type' => 'runapi',
      'page_content' => $pageContent,
      'content_hash' => $contentHash,
      's_number' => (int) ($page['s_number'] ?? 0),
      'addtime' => $addtime,
      'author_uid' => (int) ($page['author_uid'] ?? 0),
      'author_username' => $page['author_username'] ?? '',
    ];
  }

  private function createRunapiPage(array $params, bool $skipPermissionCheck = false): array
  {
    $itemId = (int) ($params['item_id'] ?? 0);
    if ($itemId <= 0) {
      McpError::throw(McpError::INVALID_PARAMS, '项目ID不能为空');
    }

    $pageTitle = trim($params['page_title'] ?? '');
    if ($pageTitle === '') {
      McpError::throw(McpError::INVALID_PARAMS, '接口名称不能为空');
    }

    $pageContent = $params['page_content'] ?? null;
    if ($pageContent === null) {
      McpError::throw(McpError::INVALID_PARAMS, 'page_content不能为空');
    }

    $this->validateRunapiContent($pageContent);

    $catName = trim($params['cat_name'] ?? '');
    $catIdParam = (int) ($params['cat_id'] ?? 0);
    $sNumber = (int) ($params['s_number'] ?? 99);

    if (!$skipPermissionCheck) {
      $this->requireWritePermission($itemId);
    }

    try {
    $item = Item::findById($itemId);
    if (!$item) {
      McpError::throw(McpError::RESOURCE_NOT_FOUND, '项目不存在');
    }
    if ((int) $item->item_type !== 3) {
      McpError::throw(McpError::OPERATION_FAILED, '该操作仅适用于RunApi项目（item_type必须为3）');
    }

    $contentString = json_encode($pageContent, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    if (empty($contentString)) {
      McpError::throw(McpError::INVALID_PARAMS, '不允许保存空内容，请随便写点什么');
    }

    $maxContentSize = 10 * 1024 * 1024;
    if (strlen($contentString) > $maxContentSize) {
      $maxMB = round($maxContentSize / 1024 / 1024, 1);
      McpError::throw(McpError::OPERATION_FAILED, "页面内容大小超出限制（{$maxMB}MB），请精简内容或拆分为多个页面");
    }

    $tableName = Page::tableForItem($itemId);

    $maxPagesPerItem = 10000;
    $currentPageCount = DB::table($tableName)
      ->where('item_id', $itemId)
      ->where('is_del', 0)
      ->count();
    if ($currentPageCount >= $maxPagesPerItem) {
      McpError::throw(
        McpError::OPERATION_FAILED,
        "该项目已达到页面数量上限（{$maxPagesPerItem}个），无法继续创建。如有特殊需求，请联系网站管理员"
      );
    }

    $catId = $this->resolveCatId($itemId, $catIdParam, $catName);

    // 成员目录级权限：受限成员只能在被授权目录下创建页面
    $this->requirePageCatPermission($itemId, $catId);

    $existingPage = DB::table($tableName)
      ->where('item_id', $itemId)
      ->where('cat_id', $catId)
      ->where('page_title', $pageTitle)
      ->where('is_del', 0)
      ->first();
    if ($existingPage) {
      McpError::throw(McpError::OPERATION_FAILED, "页面标题已存在: {$pageTitle}");
    }

      $now = time();
      $data = [
        'page_title' => $pageTitle,
        'page_content' => $contentString,
        'item_id' => $itemId,
        'cat_id' => $catId,
        's_number' => $sNumber,
        'addtime' => $now,
        'author_uid' => $this->getUid(),
        'author_username' => $this->getUsername(),
      ];

      $pageId = Page::addPage($itemId, $data);

      if ($pageId <= 0) {
        McpError::throw(McpError::OPERATION_FAILED, '创建页面失败');
      }

      // 项目变更日志（#2626；upsert_runapi_page 复用此方法，自动继承）
      $this->logChange($itemId, 'create', 'page', (int) $pageId, $pageTitle);

      DB::table('item')
        ->where('item_id', $itemId)
        ->update(['last_update_time' => $now]);

      Item::deleteCache($itemId);

      usleep(800000);

      return [
        'page_id' => $pageId,
        'page_title' => $pageTitle,
        'item_id' => $itemId,
        'cat_id' => $catId,
        'message' => 'RunApi页面创建成功',
      ];
    } catch (McpException $e) {
      throw $e;
    } catch (\Throwable $e) {
      McpError::throw(McpError::OPERATION_FAILED, '页面创建失败: ' . $e->getMessage());
    }
  }

  private function updateRunapiPage(array $params, bool $skipPermissionCheck = false): array
  {
    $pageId = (int) ($params['page_id'] ?? 0);
    if ($pageId <= 0) {
      McpError::throw(McpError::INVALID_PARAMS, '页面ID不能为空');
    }

    $shard = $this->findPageInShard($pageId);
    $page = $shard['page'];
    $itemId = $shard['itemId'];

    $item = Item::findById($itemId);
    if (!$item || (int) $item->item_type !== 3) {
      McpError::throw(McpError::OPERATION_FAILED, '该页面不属于RunApi项目（item_type不为3）');
    }

    if (!$skipPermissionCheck) {
      $this->requireWritePermission($itemId);
    }

    // 成员目录级权限：受限成员只能更新被授权目录下的页面
    $this->requirePageCatPermission($itemId, (int) ($page->cat_id ?? 0));

    try {
    $updateData = [];
    $pageTitle = trim($params['page_title'] ?? '');
    $pageContent = $params['page_content'] ?? null;
    $catName = trim((string) ($params['cat_name'] ?? ''));
    $catIdParam = (int) ($params['cat_id'] ?? 0);
    $targetCatId = (int) ($page->cat_id ?? 0);

    if ($pageContent !== null) {
      $this->validateRunapiContent($pageContent);

      $contentString = json_encode($pageContent, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

      if (empty($contentString)) {
        McpError::throw(McpError::INVALID_PARAMS, '不允许保存空内容，请随便写点什么');
      }

      $maxContentSize = 10 * 1024 * 1024;
      if (strlen($contentString) > $maxContentSize) {
        $maxMB = round($maxContentSize / 1024 / 1024, 1);
        McpError::throw(McpError::OPERATION_FAILED, "页面内容大小超出限制（{$maxMB}MB），请精简内容或拆分为多个页面");
      }

      $updateData['page_content'] = $contentString;
    }

    if ($catName !== '' || $catIdParam > 0) {
      $targetCatId = $this->resolveCatId($itemId, $catIdParam, $catName);
      $updateData['cat_id'] = $targetCatId;
      // 成员目录级权限：目标目录同样需在授权范围内
      $this->requirePageCatPermission($itemId, $targetCatId);
    }

    if ($pageTitle !== '') {
      $tableName = $shard['tableName'];
      $existingPage = DB::table($tableName)
        ->where('item_id', $itemId)
        ->where('cat_id', $targetCatId)
        ->where('page_title', $pageTitle)
        ->where('page_id', '<>', $pageId)
        ->where('is_del', 0)
        ->first();
      if ($existingPage) {
        McpError::throw(McpError::OPERATION_FAILED, "页面标题已存在: {$pageTitle}");
      }
      $updateData['page_title'] = $pageTitle;
    }

    if ($pageTitle === '' && ($catName !== '' || $catIdParam > 0)) {
      // 仅改目录时，也要保证目标目录下标题不冲突
      $existingInTargetCat = DB::table($shard['tableName'])
        ->where('item_id', $itemId)
        ->where('cat_id', $targetCatId)
        ->where('page_title', (string) ($page->page_title ?? ''))
        ->where('page_id', '<>', $pageId)
        ->where('is_del', 0)
        ->first();
      if ($existingInTargetCat) {
        McpError::throw(McpError::OPERATION_FAILED, '目标目录下已存在同名页面，无法移动');
      }
    }

    if (empty($updateData) && ($params['expected_hash'] ?? null) === null) {
      McpError::throw(McpError::INVALID_PARAMS, '没有需要更新的内容');
    }

    $expectedHash = $params['expected_hash'] ?? null;
    if ($expectedHash !== null) {
      $currentHash = substr(md5($page->page_content ?? ''), 0, 12);
      if ($expectedHash !== $currentHash) {
        McpError::throw(
          McpError::VERSION_CONFLICT,
          '版本冲突：文档已被其他人修改',
          [
            'error_type' => 'version_conflict',
            'your_hash' => $expectedHash,
            'current_hash' => $currentHash,
            'suggestion' => '请重新获取最新内容，合并您的修改后重新提交',
          ]
        );
      }
    }

      $now = time();

      $historyData = [
        'page_id'         => $pageId,
        'item_id'         => $itemId,
        'cat_id'          => $page->cat_id ?? 0,
        'page_title'      => $page->page_title ?? '',
        'page_comments'   => $page->page_comments ?? '',
        'page_content'    => $page->page_content ?? '',
        's_number'        => $page->s_number ?? 0,
        'addtime'         => $page->addtime ?? $now,
        'author_uid'      => $page->author_uid ?? 0,
        'author_username' => $page->author_username ?? '',
        'ext_info'        => $page->ext_info ?? '',
      ];
      PageHistory::add($pageId, $historyData);

      $updateData['addtime'] = $now;
      $updateData['author_uid'] = $this->getUid();
      $updateData['author_username'] = $this->getUsername();

      $ret = Page::savePage($pageId, $itemId, $updateData);
      if (!$ret) {
        McpError::throw(McpError::OPERATION_FAILED, '保存失败');
      }

      // 项目变更日志（#2626）
      $this->logChange($itemId, 'update', 'page', $pageId, (string) ($updateData['page_title'] ?? ($page->page_title ?? '')));

      DB::table('item')
        ->where('item_id', $itemId)
        ->update(['last_update_time' => $now]);

      $keepCount = 20;
      $historyCount = PageHistory::getCount($pageId);
      if ($historyCount > $keepCount) {
        PageHistory::deleteOldVersions($pageId, $keepCount);
      }

      Page::deleteCache($pageId);
      Item::deleteCache($itemId);

      $newContent = $updateData['page_content'] ?? $page->page_content;
      $newHash = substr(md5($newContent), 0, 12);

      return [
        'page_id' => $pageId,
        'content_hash' => $newHash,
        'message' => 'RunApi页面更新成功',
      ];
    } catch (McpException $e) {
      throw $e;
    } catch (\Throwable $e) {
      McpError::throw(McpError::OPERATION_FAILED, '页面更新失败: ' . $e->getMessage());
    }
  }

  private function upsertRunapiPage(array $params): array
  {
    $itemId = (int) ($params['item_id'] ?? 0);
    if ($itemId <= 0) {
      McpError::throw(McpError::INVALID_PARAMS, '项目ID不能为空');
    }

    $pageTitle = trim($params['page_title'] ?? '');
    if ($pageTitle === '') {
      McpError::throw(McpError::INVALID_PARAMS, '接口名称不能为空');
    }

    $pageContent = $params['page_content'] ?? null;
    if ($pageContent === null) {
      McpError::throw(McpError::INVALID_PARAMS, 'page_content不能为空');
    }

    $this->validateRunapiContent($pageContent);

    $this->requireWritePermission($itemId);

    $item = Item::findById($itemId);
    if (!$item) {
      McpError::throw(McpError::RESOURCE_NOT_FOUND, '项目不存在');
    }
    if ((int) $item->item_type !== 3) {
      McpError::throw(McpError::OPERATION_FAILED, '该操作仅适用于RunApi项目（item_type必须为3）');
    }

    $tableName = Page::tableForItem($itemId);

    $catName = trim($params['cat_name'] ?? '');
    $catIdParam = (int) ($params['cat_id'] ?? 0);
    $catId = $this->resolveCatId($itemId, $catIdParam, $catName);

    // 检查页面是否已存在
    // 当传入 cat_name 时，按 item_id + page_title 查找（忽略 cat_id），支持跨目录移动
    // 当传入 cat_id 或未传任何目录参数时，按 item_id + cat_id + page_title 判重
    $query = DB::table($tableName)
      ->where('item_id', $itemId)
      ->where('page_title', $pageTitle)
      ->where('is_del', 0);

    if ($catName === '') {
      $query->where('cat_id', $catId);
    }

    $existingPage = $query->first();

    if ($existingPage) {
      $updateParams = [
        'page_id' => $existingPage->page_id,
        'page_content' => $pageContent,
      ];
      // 传入 cat_id 或 cat_name 以支持移动目录
      if ($catIdParam > 0) {
        $updateParams['cat_id'] = $catIdParam;
      } elseif ($catName !== '') {
        $updateParams['cat_name'] = $catName;
      }
      return $this->updateRunapiPage($updateParams, true);
    }

    return $this->createRunapiPage($params, true);
  }

  private function validateRunapiContent($content): void
  {
    if (!is_array($content)) {
      McpError::throw(McpError::INVALID_PARAMS, 'page_content必须是JSON对象');
    }

    $depth = $this->getJsonDepth($content);
    if ($depth > 10) {
      McpError::throw(McpError::INVALID_PARAMS, 'page_content JSON层级不能超过10层');
    }

    if (empty($content['info']['url'] ?? '')) {
      McpError::throw(McpError::INVALID_PARAMS, 'page_content缺少必填字段 info.url');
    }

    if (empty($content['info']['method'] ?? '')) {
      McpError::throw(McpError::INVALID_PARAMS, 'page_content缺少必填字段 info.method');
    }

    $allowedMethods = ['get', 'post', 'put', 'delete', 'patch', 'options', 'head'];
    $method = strtolower($content['info']['method'] ?? '');
    if (!in_array($method, $allowedMethods, true)) {
      McpError::throw(McpError::INVALID_PARAMS, 'info.method 无效，允许值: ' . implode(', ', $allowedMethods));
    }
  }

  private function getJsonDepth($data): int
  {
    if (!is_array($data)) {
      return 0;
    }
    $maxDepth = 1;
    foreach ($data as $value) {
      if (is_array($value)) {
        $depth = 1 + $this->getJsonDepth($value);
        if ($depth > $maxDepth) {
          $maxDepth = $depth;
        }
      }
    }
    return $maxDepth;
  }

  private function getUsername(): string
  {
    $uid = $this->getUid();
    if ($uid <= 0) {
      return '';
    }

    $user = \App\Model\User::findById($uid);
    return $user ? ($user->username ?? '') : '';
  }

  private function findPageInShard(int $pageId): array
  {
    if ($pageId <= 0) {
      McpError::throw(McpError::INVALID_PARAMS, '页面ID不能为空');
    }

    $pageRow = DB::table('page')
      ->where('page_id', $pageId)
      ->where('is_del', 0)
      ->first();

    if (!$pageRow) {
      McpError::throw(McpError::RESOURCE_NOT_FOUND, '页面不存在或无权访问');
    }

    $itemId = (int) $pageRow->item_id;
    $tableName = Page::tableForItem($itemId);

    $page = DB::table($tableName)
      ->where('page_id', $pageId)
      ->where('is_del', 0)
      ->first();

    if (!$page) {
      McpError::throw(McpError::RESOURCE_NOT_FOUND, '页面不存在或无权访问');
    }

    $pageArr = (array) $page;
    if (!empty($pageArr['page_content'])) {
      $decoded = ContentCodec::decompress($pageArr['page_content']);
      if ($decoded !== '' && $decoded !== $pageArr['page_content']) {
        $pageArr['page_content'] = $decoded;
        $page = (object) $pageArr;
      }
    }

    return [
      'page' => $page,
      'itemId' => $itemId,
      'tableName' => $tableName,
    ];
  }
}
