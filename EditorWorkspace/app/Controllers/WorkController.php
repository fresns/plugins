<?php

/*
 * Fresns (https://fresns.org)
 * Copyright (C) 2021-Present Jevan Tang
 * Released under the Apache-2.0 License.
 */

namespace Plugins\EditorWorkspace\Controllers;

use App\Fresns\Api\Http\Controllers\GroupController;
use App\Helpers\CacheHelper;
use App\Helpers\ConfigHelper;
use App\Helpers\FileHelper;
use App\Models\Account;
use App\Models\AppUsage;
use App\Models\Config;
use App\Models\File;
use App\Models\FileUsage;
use App\Models\Post;
use App\Utilities\ConfigUtility;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Str;

class WorkController extends Controller
{
    public function index(Request $request)
    {
        // check access token
        $fresnsResp = \FresnsCmdWord::plugin('Fresns')->verifyAccessToken([
            'accessToken' => $request->accessToken,
            'userLogin' => true,
        ]);

        if ($fresnsResp->isErrorResponse()) {
            return view('EditorWorkspace::error', [
                'code' => $fresnsResp->getCode(),
                'message' => $fresnsResp->getMessage(),
            ]);
        }

        $headers = $fresnsResp->getData();

        // verify the right to use
        $wordBody = [
            'fskey' => 'EditorWorkspace',
            'type' => AppUsage::TYPE_FEATURE,
            'uid' => $headers['uid'],
        ];
        $permResp = \FresnsCmdWord::plugin('Fresns')->checkExtendPerm($wordBody);

        if ($permResp->isErrorResponse()) {
            return view('EditorWorkspace::error', [
                'code' => $permResp->getCode(),
                'message' => $permResp->getMessage(),
            ]);
        }

        $authUlid = (string) Str::ulid();
        $cacheTags = ['fresnsPlugins', 'pluginEditorWorkspace', 'fresnsPluginAuth'];

        CacheHelper::put($headers, $authUlid, $cacheTags, 120); // valid for 2 hours

        return redirect()->to(route('editor-workspace.work.editor', [
            'authUlid' => $authUlid,
        ]));
    }

    public function editor(Request $request)
    {
        $authUlid = $request->authUlid;

        if (! $authUlid) {
            return view('EditorWorkspace::error', [
                'code' => 35301,
                'message' => ConfigUtility::getCodeMessage(35301),
            ]);
        }

        $cacheTags = ['fresnsPlugins', 'pluginEditorWorkspace', 'fresnsPluginAuth'];
        $headers = CacheHelper::get($authUlid, $cacheTags);

        if (! $headers) {
            return view('EditorWorkspace::error', [
                'code' => 35301,
                'message' => ConfigUtility::getCodeMessage(35301),
            ]);
        }

        $fsConfigs = ConfigHelper::fresnsConfigByItemKeys([
            'post_editor_group',
            'post_editor_group_required',
            'post_editor_title',
            'post_editor_title_view',
            'post_editor_title_required',
            'post_editor_title_length',
            'post_editor_image',
            'group_name',
            'publish_post_name',
        ]);
        $fileAccept = FileHelper::fresnsFileAcceptByType();
        $fsLang = ConfigHelper::fresnsConfigLanguagePack($headers['langTag']);

        $topGroups = static::topGroups();

        $users = static::accountUsers();

        return view('EditorWorkspace::work.editor', compact('authUlid', 'headers', 'fsConfigs', 'fileAccept', 'fsLang', 'topGroups', 'users'));
    }

    // users of the accounts configured in the admin panel
    public static function accountUsers(): Collection
    {
        $accountConfig = Config::where('item_key', 'editor_workspace_accounts')->first();

        $accountIds = $accountConfig?->item_value ?? [];

        if (empty($accountIds)) {
            return collect();
        }

        return Account::with(['users'])->whereIn('id', $accountIds)->get()->pluck('users')->collapse();
    }

    public static function topGroups(): array
    {
        $apiController = new GroupController();

        $topGroups = [];
        $page = 1;

        // The api returns up to 30 groups per page, and the paginator reads the page from the current request
        do {
            \request()->merge(['page' => $page]);

            $request = Request::create('/api/fresns/v1/group/list', 'GET', [
                'topGroups' => 1,
                'pageSize' => 30,
                'page' => $page,
            ]);

            $response = $apiController->list($request);

            $resultContent = $response->getContent();
            $result = json_decode($resultContent, true);

            $topGroups = array_merge($topGroups, data_get($result, 'data.list', []) ?? []);

            $lastPage = data_get($result, 'data.pagination.lastPage', 1);
            $page++;
        } while ($page <= $lastPage);

        \request()->offsetUnset('page');

        return $topGroups;
    }

    public function groups(Request $request, string $gid): JsonResponse
    {
        $cacheTags = ['fresnsPlugins', 'pluginEditorWorkspace', 'fresnsPluginAuth'];
        $headers = $request->authUlid ? CacheHelper::get($request->authUlid, $cacheTags) : null;

        if (! $headers) {
            return Response::json([
                'code' => 35301,
                'message' => ConfigUtility::getCodeMessage(35301),
            ], 403);
        }

        $query = [
            'gid' => $gid,
            'pageSize' => $request->pageSize ?? 20,
            'page' => $request->page ?? 1,
        ];

        $internalRequest = Request::create('/api/fresns/v1/group/list', 'GET', $query);

        $request->headers->set('X-Fresns-Uid', $headers['uid']);

        $apiController = new GroupController();
        $response = $apiController->list($internalRequest);

        $resultContent = $response->getContent();
        $result = json_decode($resultContent, true);

        return Response::json(data_get($result, 'data', []) ?? []);
    }

    public function quickPublish(Request $request)
    {
        $result = [
            'code' => 0,
            'message' => 'ok',
            'data' => null,
        ];

        // check authUlid
        $authUlid = $request->authUlid;
        if (! $authUlid) {
            $result['code'] = 35301;
            $result['message'] = ConfigUtility::getCodeMessage(35301);

            return Response::json($result);
        }

        $cacheTags = ['fresnsPlugins', 'pluginEditorWorkspace', 'fresnsPluginAuth'];
        $headers = CacheHelper::get($authUlid, $cacheTags);

        if (! $headers) {
            $result['code'] = 35301;
            $result['message'] = ConfigUtility::getCodeMessage(35301);

            return Response::json($result);
        }

        // check uid
        $uid = $request->uid;
        if (! $uid) {
            $result['code'] = 31602;
            $result['message'] = ConfigUtility::getCodeMessage(31602);

            return Response::json($result);
        }

        // only the users configured in the admin panel can publish
        if (! static::accountUsers()->contains('uid', $uid)) {
            $result['code'] = 35301;
            $result['message'] = ConfigUtility::getCodeMessage(35301);

            return Response::json($result);
        }

        $wordBody = [
            'uid' => $uid,
            'type' => 1,
            'gid' => $request->gid,
            'title' => $request->title,
            'content' => $request->content,
            'isMarkdown' => $request->isMarkdown,
            'requireReview' => false,
        ];

        $fresnsResp = \FresnsCmdWord::plugin('Fresns')->contentQuickPublish($wordBody);

        if ($fresnsResp->isErrorResponse()) {
            return $fresnsResp->getErrorResponse();
        }

        // upload file
        if ($request->image) {
            $fileWordBody = [
                'platformId' => 4,
                'usageType' => FileUsage::TYPE_POST,
                'tableName' => 'posts',
                'tableColumn' => 'id',
                'tableId' => $fresnsResp->getData('id'),
                'tableKey' => null,
                'aid' => null,
                'uid' => $uid,
                'type' => File::TYPE_IMAGE,
                'file' => $request->image,
                'warningType' => null,
                'moreInfo' => null,
            ];

            \FresnsCmdWord::plugin('Fresns')->uploadFile($fileWordBody);
        }

        if ($request->datetime) {
            $post = Post::where('id', $fresnsResp->getData('id'))->first();

            $post?->update([
                'created_at' => $request->datetime,
            ]);
        }

        return Response::json($result);
    }
}
