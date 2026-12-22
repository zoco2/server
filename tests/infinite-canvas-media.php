<?php
// Standalone controller contract test with in-memory DB and OSS doubles.
namespace think\facade {
    class Log { static function warning($message) {} static function error($message) {} }
    class Db {
        public static array $rows = [];
        private array $conditions = [];
        function __construct(private string $table) {}
        static function name($name) { return new self($name); }
        function where($key, $value = null) {
            $this->conditions += is_array($key) ? $key : [$key => $value];
            return $this;
        }
        function whereIn($key, $values) { return $this->where($key, $values); }
        function extra($s) { return $this; }
        function field($s) { return $this; }
        function matches() {
            foreach (self::$rows[$this->table] ?? [] as $row) {
                foreach ($this->conditions as $k => $v) {
                    if (!in_array($row[$k], (array)$v, true)) continue 2;
                }
                yield $row;
            }
        }
        function find() { return $this->matches()->current(); }
        function select() { return $this; }
        function toArray() { return iterator_to_array($this->matches()); }
        function column($key) { return array_column(iterator_to_array($this->matches()), $key); }
        function value($key) { return $this->find()[$key] ?? null; }
        function count() { return iterator_count($this->matches()); }
        function insert($row) { self::$rows[$this->table][] = $row + ['id'=>1]; return 1; }
    }
}
namespace app\common\service\storage {
    class StorageConfigService {
        static bool $private = false;
        static function withStoredFileConfigCache(callable $read) { return $read(); }
        static function getConfiguredStorageConfig(...$args) {
            return ['scope'=>'tenant','engine'=>['aliyun'=>[
                'private_access'=>self::$private,
                'domain'=>'https://cdn.example.org/',
                'bucket'=>'test','access_key'=>'dummy','secret_key'=>'dummy','region'=>'oss-cn-beijing',
            ]]];
        }
        static function getStoredFileConfig(...$args) { return self::getConfiguredStorageConfig(); }
    }
    class StorageOperationTimeout { static function oss(...$args) {} }
}
namespace OSS {
    class OssClient {
        const OSS_CONTENT_TYPE='type', OSS_CHECK_MD5='check', OSS_HEADERS='headers',
            OSS_OBJECT_ACL='acl', OSS_RANGE='range';
        static array $data = [];
        static array $headers = [];
        static bool $offline = false;
        function uploadFile($bucket,$uri,$path,$opts) {
            if (self::$offline || !$opts['check']) throw new \RuntimeException();
            self::$headers[$uri] = $opts['headers'];
            self::$data[$uri] = file_get_contents($path);
        }
        function getObjectAcl($bucket,$uri) { return self::$headers[$uri]['acl'] ?? 'default'; }
        function getObject($bucket,$uri,$opts) {
            if (self::$offline) throw new \RuntimeException();
            [$start,$end] = explode('-', $opts['range']);
            return substr(self::$data[$uri], $start, $end - $start + 1);
        }
    }
}
namespace app\api\controller {
    class BaseApiController {
        public $userId = 9, $userInfo = ['tenant_id'=>3], $tenantId = 3, $params = [], $request;
        function __construct() { $this->request = $this; }
        function param($k, $default = null) { return $this->params[$k] ?? $default; }
        function post($k, $default = null) { return $this->param($k, $default); }
        function isPost() { return true; }
        function isGet() { return true; }
        function data($data) { return $data; }
        function fail($error) { return ['error'=>$error]; }
    }
}
namespace {
    use think\facade\Db;
    use OSS\OssClient;
    require __DIR__.'/../app/common/service/InfiniteCanvasMedia.php';
    require __DIR__.'/../app/api/controller/InfiniteCanvasController.php';
    $dir = sys_get_temp_dir().'/canvas-'.bin2hex(random_bytes(8));
    function runtime_path($s) { return $GLOBALS['dir']; }
    function env($key,$default) { return $key === 'canvas.oss_write' ? $GLOBALS['write'] : $default; }
    function check($ok, $case) { if (!$ok) throw new RuntimeException($case); echo "OK $case\n"; }
    $write = true;
    $c = new app\api\controller\InfiniteCanvasController();
    $c->params = ['tenant_id'=>3,'owner_id'=>9,'board_id'=>'b','asset_id'=>'x','mime'=>'image/png','parts'=>3];
    $upload = function($i,$data) use ($c) {
        $c->params['part']=$i; $c->params['content']=base64_encode($data);
        return $c->uploadMedia()['stored'] ?? false;
    };
    $a=str_repeat('a',524288); $b=str_repeat('b',524288);
    try {
        check(!$upload(1,$b) && !$upload(0,'short'), 'missing first / short part');
        check($upload(0,$a) && $upload(0,$a) && !$upload(0,$b), 'retry and conflict');
        check($upload(2,'tail') && !OssClient::$data, 'incomplete upload hidden');
        $c->params['revision']=0;
        $c->params['document']=json_encode(['name'=>'demo','nodes'=>[['generationHistory'=>[['assetId'=>'x']]]],'edges'=>[],'viewport'=>[]]);
        check(isset($c->save()['error']), 'reject missing history');
        OssClient::$offline=true;
        check(!$upload(1,$b) && empty(Db::$rows['infinite_canvas_asset']), 'failed upload not indexed');
        OssClient::$offline=false;
        check($upload(1,$b) && empty(Db::$rows['infinite_canvas_media_chunk']), 'finish out of order without MySQL blobs');
        $index = Db::$rows['infinite_canvas_asset'][0];
        check($index['object_acl'] === 'default' && OssClient::$headers[$index['uri']] === ['x-oss-forbid-overwrite'=>'true'], 'inherit bucket ACL without private cache directives');
        $index['object_acl'] = 'private';
        check(app\common\service\InfiniteCanvasMedia::currentAcl($index) === 'default'
            && app\common\service\InfiniteCanvasMedia::read($index, 2)['content'] === base64_encode('tail'), 'old private index still reads after ACL change');
        check(($c->save()['revision'] ?? 0)===1, 'save indexed history');
        Db::$rows['infinite_canvas_asset'][0]['object_acl']='private';
        $board=$c->detail()['board'];
        check($board['media_urls']->x === 'https://cdn.example.org/'.$index['uri']
            && !isset($board['doc']->media_urls), 'unsigned URL for migrated history outside the document');
        $c->params['include_media']=0;
        check(!isset($c->detail()['board']['media_urls']), 'skip URLs for revision checks');
        unset($c->params['include_media']);
        Db::$rows['infinite_canvas_asset'][0]['user_id']=10;
        check(!(array)$c->detail()['board']['media_urls'], 'exclude another owner');
        Db::$rows['infinite_canvas_asset'][0]=$index;
        Db::$rows['infinite_canvas_asset'][0]['uri'].='/../other';
        check(!(array)$c->detail()['board']['media_urls'], 'invalid URI cannot break board or supply a URL');
        Db::$rows['infinite_canvas_asset'][0]=$index;
        check($upload(2,'tail') && !$upload(2,'different') && count(OssClient::$data)===1, 'final part idempotence');
        foreach ([$a,$b,'tail'] as $i=>$expected) {
            $c->params['part']=$i;
            $chunk=$c->mediaDetail()['chunk'];
            check($chunk['parts']===3 && $chunk['mime']==='image/png' && base64_decode($chunk['content'])===$expected, "range $i");
        }
        $c->params['board_id']='B';
        check($c->mediaDetail()===['chunk'=>null], 'board isolation');
        $c->params['board_id']='b';
        $c->params['owner_id']=$c->userId=10;
        check($c->mediaDetail()===['chunk'=>null], 'user isolation');
        $c->params['owner_id']=$c->userId=9;
        $c->params['tenant_id']=$c->tenantId=$c->userInfo['tenant_id']=4;
        check($c->mediaDetail()===['chunk'=>null] && isset($c->save()['error']), 'tenant isolation');
        $c->params['tenant_id']=$c->tenantId=$c->userInfo['tenant_id']=3;
        OssClient::$offline=true;
        check(isset($c->mediaDetail()['error']), 'OSS-only outage');
        $write=false;
        $c->params['asset_id']='legacy'; $c->params['parts']=2;
        check($upload(0,$a), 'legacy write switch');
        $write=true;
        check($upload(1,'end') && $c->mediaDetail()['chunk']['content']===base64_encode('end'), 'legacy upload during switch');
        $r=Db::$rows['infinite_canvas_asset'][0];
        $r['asset_id']='legacy';$r['source']='legacy';$r['uri']=str_replace('/x/','/legacy/',$r['uri']);
        $r['size_bytes']=524291;
        Db::$rows['infinite_canvas_asset'][]=$r;
        check($c->mediaDetail()['chunk']['content']===base64_encode('end'), 'legacy fallback');
        OssClient::$offline = false;
        app\common\service\storage\StorageConfigService::$private = true;
        check(!(array)$c->detail()['board']['media_urls'], 'no direct URLs for private storage');
        $c->params['asset_id']='private-tenant'; $c->params['parts']=1;
        check($upload(0,'data') && Db::$rows['infinite_canvas_asset'][2]['object_acl']==='private', 'honor explicit private storage');
    } finally {
        foreach (glob($dir.'/*') as $file) unlink($file);
        if (is_dir($dir)) rmdir($dir);
    }
}
