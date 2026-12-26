<?php

declare(strict_types=1);

// php tests/viral-remix-library.php (pdo_sqlite, mbstring). No app initialization or external storage.
namespace app\common\service {
    final class FileService
    {
        public static function getFileUrlByStorage(string $uri, string $scope, string $engine, string $domain): string
        {
            return $domain . '/' . $uri;
        }
    }
}

namespace app\common\service\model_hub {
    final class ModelHubVideoClient
    {
        public const MP4 = "\0\0\0\x18ftypisom\0\0\0\0isommp42";
        public static array $downloads = [];

        public static function configured(): self { return new self(); }
        public static function isVideoId(mixed $id): bool
        {
            return is_string($id) && preg_match('/\Avid_[a-zA-Z0-9_-]{1,80}\z/', $id) === 1;
        }

        public function downloadForMerge(string $videoId, string $filename): string
        {
            self::$downloads[] = $videoId;
            check(file_put_contents($filename, self::MP4) === strlen(self::MP4), 'Cannot write fixture video');
            return 'video/mp4';
        }
    }
}

namespace app\common\service\storage {
    use app\common\service\model_hub\ModelHubVideoClient;

    final class StorageConfigService
    {
        public static function getEffectiveConfig(int $tenant): array
        {
            check($tenant === 3, 'Storage config requested for the wrong tenant');
            return ['scope' => 'tenant', 'default' => 'fixture', 'domain' => 'https://archive.example.test'];
        }
        public static function getStorageDomain(array $config): string { return $config['domain']; }
    }

    final class Driver
    {
        public static bool $fail = false;
        public static array $attempts = [];
        private string $file;
        private string $target;

        public function __construct(array $config) { check($config['default'] === 'fixture', 'Wrong storage engine'); }

        public function setUploadFileByReal(string $file, string $target): void
        {
            check(str_ends_with($file, '.mp4') && file_get_contents($file) === ModelHubVideoClient::MP4,
                'Wrong temporary file or content');
            $this->file = $file;
            $this->target = $target;
        }

        public function upload(string $directory): bool
        {
            self::$attempts[] = ['file' => $this->file, 'uri' => $directory . '/' . $this->target];
            return !self::$fail;
        }
    }
}

namespace {
    use app\api\controller\FileController;
    use app\api\controller\ViralRemixController;
    use app\common\enum\AdminTerminalEnum;
    use app\common\enum\FileEnum;
    use app\common\service\model_hub\ModelHubVideoClient;
    use app\common\service\model_hub\RemixLibraryService as Library;
    use app\common\service\storage\Driver;
    use app\common\service\WorkspaceAssetService as Assets;
    use app\common\service\WorkspaceSmartEditAssetService as Edits;
    use app\Request;
    use think\App;
    use think\facade\Config;
    use think\facade\Db;
    use think\Model;
    use think\Validate;

    function check(bool $ok, string $message): void
    {
        if (!$ok) throw new RuntimeException($message);
    }

    function verifyEntry(array $entry, string $ref, int $group): void
    {
        check($entry['ref'] === $ref && $entry['group_id'] === $group,
            "Expected $ref in group $group, received " . json_encode($entry));
    }

    function rejectVideo(string $kind, int $id, int $group): void
    {
        try {
            Library::video(3, 8, $kind, $id, $group);
        } catch (InvalidArgumentException) {
            return;
        }
        throw new RuntimeException("Accepted invalid $kind $id for group $group");
    }

    function bindRequest(App $app, array $params, bool $post): void
    {
        $request = new Request();
        if ($post) {
            $request->withServer(['REQUEST_METHOD' => 'POST'])->withPost($params);
        } else {
            $request->withServer(['REQUEST_METHOD' => 'GET'])->withGet($params);
        }
        $request->tenantId = 3;
        $request->userId = 8;
        $request->userInfo = ['tenant_id' => 3, 'user_id' => 8];
        $app->instance('request', $request);
    }

    function materialRequest(App $app, int $id, array $extra = [], bool $post = false): array
    {
        bindRequest($app, $extra + ['owner_id' => 8, 'tenant_id' => 3, 'file_id' => $id], $post);
        return (new ViralRemixController($app))->sourceMaterial()->getData();
    }

    function resultRequest(App $app, int $id, ?int $group = null, array $extra = []): array
    {
        $params = $extra + ['owner_id' => 8, 'tenant_id' => 3, 'kind' => 'result', 'task_id' => $id];
        if ($group !== null) $params['work_group_id'] = $group;
        bindRequest($app, $params, $group !== null);
        $controller = new ViralRemixController($app);
        return ($group === null ? $controller->libraryVideo() : $controller->saveVideo())->getData();
    }

    $root = dirname(__DIR__);
    $loader = require $root . '/vendor/autoload.php';
    $loader->setPsr4('app\\', [$root . '/app']);
    require $root . '/vendor/topthink/framework/src/helper.php';
    $app = new App($root);
    Config::set(['default' => 'test', 'connections' => ['test' => [
        'type' => 'sqlite', 'database' => ':memory:', 'prefix' => 'la_', 'fields_strict' => true, 'trigger_sql' => false,
    ]]], 'database');
    Config::set(['default' => 'file', 'stores' => ['file' => [
        'type' => 'File', 'path' => sys_get_temp_dir() . '/remix-library-' . bin2hex(random_bytes(6)),
    ]]], 'cache');
    Model::setDb($app->make('db'));
    Model::maker(static fn(Model $model) => $model->setDateFormat('Y-m-d H:i:s'));
    Validate::maker(static fn(Validate $validate) => $validate->setRequest(request()));

    // Keep the fixture column names aligned with the installer.
    $schema = file_get_contents($root . '/public/install/db/like.sql');
    $schema .= file_get_contents($root . '/upgrade/20261128_model_hub_call.sql');
    foreach (['tenant_file', 'user_file_cate', 'smart_edit_task', 'user_asset_state', 'work_group', 'work_item', 'model_hub_call'] as $table) {
        $pattern = '/CREATE TABLE (?:IF NOT EXISTS )?`la_' . $table . '`\s*\((.*?)\)\s*ENGINE/is';
        check((bool)preg_match($pattern, $schema, $match), "Missing installation table $table");
        preg_match_all('/^\s*`(\w+)`\s+(\w+)/m', $match[1], $columns, PREG_SET_ORDER);
        $fields = [];
        foreach ($columns as [, $name, $type]) {
            $sqlType = str_contains(strtolower($type), 'int') ? 'INTEGER' : 'TEXT';
            $fields[] = '"' . $name . '" ' . ($name === 'id' ? 'INTEGER PRIMARY KEY' : $sqlType);
        }
        Db::execute("CREATE TABLE la_$table (" . implode(',', $fields) . ')');
    }
    Db::execute('CREATE UNIQUE INDEX uk_owner_source ON la_work_item(tenant_id, user_id, source_ref)');
    $pdo = Db::connect()->getPdo();
    $pdo->sqliteCreateFunction('CONCAT', static fn(...$args) => implode('', $args));
    Db::execute('CREATE TABLE la_tenant (id INTEGER PRIMARY KEY, tactics INTEGER, sn TEXT, delete_time INTEGER)');
    Db::execute("INSERT INTO la_tenant VALUES (3, 0, 'test', NULL)");
    request()->tenantId = 3;
    request()->source = AdminTerminalEnum::USER;
    Db::execute("INSERT INTO la_user_file_cate (id, tenant_id, user_id, type) VALUES
        (17, 3, 8, 20), (18, 3, 8, 30), (19, 3, 9, 20)");
    Db::execute("INSERT INTO la_work_group (id, tenant_id, user_id, type, delete_time) VALUES
        (10, 3, 8, 'video', NULL), (11, 3, 9, 'video', NULL), (12, 4, 8, 'video', NULL),
        (13, 3, 8, 'copy', NULL), (14, 3, 8, 'video', 500), (15, 3, 8, 'video', NULL)");

    foreach ([
        1 => [], 2 => [], 3 => ['uri' => 'uploads/video/2.mp4'],
        4 => ['source_id' => 9], 5 => ['tenant_id' => 4], 6 => ['source' => FileEnum::SOURCE_ADMIN],
        7 => ['type' => FileEnum::IMAGE_TYPE], 8 => ['delete_time' => 100], 9 => [], 10 => [],
        11 => ['upload_origin' => ''],
        12 => ['upload_origin' => 'finished', 'source_id' => 9, 'uri' => 'uploads/video/1.mp4'],
        13 => ['upload_origin' => 'finished', 'tenant_id' => 4, 'uri' => 'uploads/video/1.mp4'],
        14 => ['type' => FileEnum::FILE_TYPE, 'uri' => 'uploads/video/legacy.WEBM', 'cid' => 0],
        15 => ['type' => FileEnum::FILE_TYPE, 'uri' => 'uploads/file/book.pdf'],
    ] as $id => $changes) {
        Db::name('tenant_file')->insert($changes + [
            'id' => $id, 'tenant_id' => 3, 'source' => FileEnum::SOURCE_USER, 'source_id' => 8, 'cid' => 17,
            'type' => FileEnum::VIDEO_TYPE, 'upload_origin' => 'local', 'name' => "source-$id.mp4",
            'uri' => "uploads/video/$id.mp4", 'storage_scope' => 'tenant', 'storage_engine' => 'fixture',
            'storage_domain' => 'https://media.example.test', 'create_time' => 100,
        ]);
    }
    foreach ([
        1 => [], 2 => [], 3 => ['user_id' => 9], 4 => ['tenant_id' => 4], 5 => ['status' => 'processing'],
        6 => ['status' => 'failed'], 7 => ['output_uri' => ''], 8 => ['storage_domain' => ''],
        9 => ['delete_time' => 100], 10 => [], 11 => [],
        12 => ['params_json' => '{"reference_id":"viral-remix:result:1"}'],
        13 => ['params_json' => '{"reference_id":"viral-remix:merge:invalid"}'],
    ] as $id => $changes) {
        Db::name('smart_edit_task')->insert($changes + [
            'id' => $id, 'tenant_id' => 3, 'user_id' => 8, 'edit_type' => 'merge', 'status' => 'success',
            'params_json' => json_encode(['reference_id' => sprintf('viral-remix:merge:12345678-1234-4321-8123-%012d', $id)]),
            'output_uri' => "merged/$id.mp4", 'storage_domain' => 'https://media.example.test',
            'title' => "merge-$id", 'duration' => 12, 'create_time' => 100,
        ]);
    }
    foreach (['upload:result:9' => 'hidden_at', 'upload:result:10' => 'trashed_at',
              'smart_edit:task:10' => 'hidden_at', 'smart_edit:task:11' => 'trashed_at'] as $ref => $field) {
        Db::name('user_asset_state')->insert(['tenant_id' => 3, 'user_id' => 8, 'asset_ref' => $ref, $field => 100]);
    }
    Db::name('work_item')->insert([
        'tenant_id' => 3, 'user_id' => 8, 'type' => 'video', 'source_ref' => 'smart_edit:task:2', 'group_id' => 10,
    ]);
    $writes = $pdo->query('SELECT total_changes()')->fetchColumn();
    check(materialRequest($app, 1)['data'] === ['file_id' => 1, 'cid' => 17, 'type' => 20], 'Wrong video folder');
    check(materialRequest($app, 14)['data'] === ['file_id' => 14, 'cid' => 0, 'type' => 30], 'Wrong legacy WebM type');
    foreach ([0, 4, 5, 6, 7, 8, 9, 10, 11, 15, 999] as $id) {
        check(materialRequest($app, $id)['code'] === 0, "Unexpected access to material $id");
    }
    check(materialRequest($app, 1, ['owner_id' => 9])['code'] === 0, 'Accepted wrong account');
    check(materialRequest($app, 1, ['tenant_id' => 4])['code'] === 0, 'Accepted wrong tenant');
    check(materialRequest($app, 1, post: true)['code'] === 0, 'Accepted a material POST');
    check($pdo->query('SELECT total_changes()')->fetchColumn() === $writes, 'Material lookup changed data');

    $originals = Db::name('tenant_file')->order('id')->select()->toArray();
    foreach ([18, 19] as $cid) {
        bindRequest($app, ['ids' => [1], 'cid' => $cid], true);
        check((new FileController($app))->move()->getData()['code'] === 0, "Accepted invalid folder $cid");
    }
    foreach ([[1, 0], [1, 17], [14, 18], [14, 0]] as [$id, $cid]) {
        bindRequest($app, ['ids' => [$id], 'cid' => $cid], true);
        check((new FileController($app))->move()->getData()['code'] === 1, "Could not move material $id to folder $cid");
        check(materialRequest($app, $id)['data']['cid'] === $cid, 'Material lookup missed a folder change');
    }
    check(Db::name('tenant_file')->order('id')->select()->toArray() === $originals && Db::name('work_item')->count() === 1,
        'Moving materials changed files or created finished videos');
    echo "PASS remix material lookup, ownership, visibility, and folder moves\n";

    $tasks = Db::name('smart_edit_task')->order('id')->select()->toArray();
    check(Assets::visibleAsset(3, 8, 'upload:result:1') !== null, 'Fixture source is missing');
    check(Assets::visibleGroupVideo(3, 8, 'smart_edit:task:1') !== null, 'Fixture merge is missing');

    $writes = $pdo->query('SELECT total_changes()')->fetchColumn();
    verifyEntry(Library::video(3, 8, 'source', 1), '', 0);
    verifyEntry(Library::video(3, 8, 'merge', 1), 'smart_edit:task:1', 0);
    verifyEntry(Library::video(3, 8, 'merge', 2), 'smart_edit:task:2', 10);
    check($pdo->query('SELECT total_changes()')->fetchColumn() === $writes, 'Lookup wrote to the library');

    foreach ([11, 12, 13, 14, 999, -1] as $group) rejectVideo('source', 1, $group);
    foreach ([4, 5, 6, 7, 8, 9, 10, 11, 999] as $id) rejectVideo('source', $id, 10);
    foreach ([3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 999] as $id) rejectVideo('merge', $id, 10);
    check(Db::name('tenant_file')->count() === count($originals) && Db::name('work_item')->count() === 1,
        'Rejected request left a file or membership behind');

    foreach ([1 => 0, 2 => 10] as $id => $group) {
        $entry = Library::video(3, 8, 'source', $id, $group);
        $ref = $entry['ref'];
        check((bool)preg_match('/^upload:result:([1-9]\d*)$/D', $ref, $match), 'Invalid finished upload reference');
        $file = Db::name('tenant_file')->where('id', (int)$match[1])->find();
        check($file && $file['upload_origin'] === 'finished', 'Source did not produce a finished file');
        check(materialRequest($app, (int)$match[1])['code'] === 0, 'Finished video reported as source material');
        foreach (['tenant_id', 'source', 'source_id', 'type', 'uri', 'storage_scope', 'storage_engine', 'storage_domain'] as $key) {
            check($file[$key] === $originals[$id - 1][$key], "Lost original $key");
        }
        verifyEntry($entry, $ref, $group);
        verifyEntry(Library::video(3, 8, 'source', $id), $ref, $group);
        verifyEntry(Library::video(3, 8, 'source', $id, $group), $ref, $group);
        verifyEntry(Library::video(3, 8, 'source', $id, 15), $ref, $group);
        if ($id === 2) verifyEntry(Library::video(3, 8, 'source', 3, 15), $ref, $group);
        $page = Assets::finishedUploads(3, 8, 'video', $group, 1, 20);
        check(array_column($page['lists'], 'ref') === [$ref], "Unexpected finished uploads in group $group");
    }

    verifyEntry(Library::video(3, 8, 'merge', 1, 0), 'smart_edit:task:1', 0);
    verifyEntry(Library::video(3, 8, 'merge', 2, 10), 'smart_edit:task:2', 10);
    verifyEntry(Library::video(3, 8, 'merge', 2, 15), 'smart_edit:task:2', 10);
    check(array_column(Edits::lists(3, 8, 1, 20, '', 10)['lists'], 'ref') === ['smart_edit:task:2'],
        'Grouped merge was moved or duplicated');
    check(Db::name('tenant_file')->count() === count($originals) + 2, 'Duplicate uploads created');
    check(Db::name('tenant_file')->order('id')->limit(count($originals))->select()->toArray() === $originals,
        'Original uploads changed');
    check(Db::name('smart_edit_task')->order('id')->select()->toArray() === $tasks, 'SmartEdit tasks changed');
    echo "PASS remix library ownership, visibility, grouping and replay\n";

    // Exercise the controller as well: only it may resolve a caller's task to a gateway video.
    foreach ([
        1 => [], 2 => [], 3 => ['user_id' => 9], 4 => ['tenant_id' => 4], 5 => ['status' => 'running'],
        6 => ['capability' => 'image'], 7 => ['result' => ['board_id' => 'unrelated']],
        8 => ['result' => ['node_id' => 'other']], 9 => ['result' => ['video_status' => 'failed']],
        10 => ['result' => ['board_id' => 'tool:viral-remix']],
    ] as $id => $changes) {
        $result = ($changes['result'] ?? []) + [
            'board_id' => 'tool-viral-remix', 'node_id' => 'remix', 'infinite_canvas_video' => true,
            'gateway_video_id' => "vid_fixture_$id", 'video_status' => 'completed',
        ];
        Db::name('model_hub_call')->insert(['result' => json_encode($result)] + $changes + [
            'id' => $id, 'tenant_id' => 3, 'user_id' => 8, 'capability' => 'video', 'status' => 'settled',
            'reason' => '', 'reserved_points' => 1, 'charged_points' => 1,
        ]);
    }
    $calls = Db::name('model_hub_call')->order('id')->select()->toArray();
    $writes = $pdo->query('SELECT total_changes()')->fetchColumn();
    verifyEntry(resultRequest($app, 1)['data'], '', 0);
    verifyEntry(resultRequest($app, 10, null, ['legacy' => 1])['data'], '', 0);
    foreach ([3, 4, 5, 6, 7, 8, 9, 10, 999] as $id) {
        check(resultRequest($app, $id, 15)['code'] === 0, "Unexpected authorization for model task $id");
    }
    check(resultRequest($app, 1, 11)['code'] === 0, 'Accepted foreign model output group');
    check(resultRequest($app, 1, 15, ['owner_id' => 9])['code'] === 0, 'Accepted foreign account');
    check($pdo->query('SELECT total_changes()')->fetchColumn() === $writes && !ModelHubVideoClient::$downloads,
        'Lookup or rejection had side effects');

    $saved = resultRequest($app, 1, 15, ['gateway_video_id' => 'vid_forged']);
    check($saved['code'] === 1, 'Model task could not be archived: ' . $saved['msg']);
    $ref = $saved['data']['ref'];
    verifyEntry($saved['data'], $ref, 15);
    verifyEntry(resultRequest($app, 1)['data'], $ref, 15);
    verifyEntry(resultRequest($app, 1, 0)['data'], $ref, 15);
    check(ModelHubVideoClient::$downloads === ['vid_fixture_1'] && count(Driver::$attempts) === 1,
        'Repeated or misdirected transfer');
    $page = Assets::finishedUploads(3, 8, 'video', 15, 1, 20);
    check(array_column($page['lists'], 'ref') === [$ref] &&
        $page['lists'][0]['raw']['url'] === 'https://archive.example.test/' . Driver::$attempts[0]['uri'],
        'Archived model output missing or does not point to the uploaded object');

    $files = Db::name('tenant_file')->count();
    $members = Db::name('work_item')->count();
    Driver::$fail = true;
    try {
        Library::video(3, 8, 'result', 2, 15, 'vid_fixture_2');
        throw new LogicException('Storage failure reported as success');
    } catch (RuntimeException $error) {
        check(count(Driver::$attempts) === 2, 'Unexpected exception before failed upload');
    }
    check(Db::name('tenant_file')->count() === $files && Db::name('work_item')->count() === $members,
        'Failed transfer left a library entry');
    verifyEntry(resultRequest($app, 2)['data'], '', 0);
    foreach (Driver::$attempts as $attempt) check(!is_file($attempt['file']), 'Temporary video leaked');
    check(Db::name('model_hub_call')->order('id')->select()->toArray() === $calls, 'Model billing record changed');
    echo "PASS remix result authorization, archival, lookup, replay and storage failure\n";
}
