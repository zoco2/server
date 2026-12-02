<?php
// php tests/storefront-card-actions.php
namespace app\common\logic {
    class BaseLogic
    {
        public static function setError(string $message): void { throw new \RuntimeException($message); }
    }
}

namespace app\common\model\merchant {
    class StorefrontRow extends \ArrayObject
    {
        public function isEmpty(): bool { return $this->count() === 0; }
        public function toArray(): array { return $this->getArrayCopy(); }
    }
    class StorefrontQuery
    {
        public function __construct(private array $row) {}
        public function where(...$args): self { return $this; }
        public function field(string $fields): self { return $this; }
        public function findOrEmpty(): StorefrontRow { return new StorefrontRow($this->row); }
        public function update(array $data): void { MerchantStoreDesign::$record = array_replace($this->row, $data); }
    }
    class MerchantStore
    {
        public static function where(...$args): StorefrontQuery
        {
            return new StorefrontQuery([
                'id' => 40, 'brand_id' => 1, 'tenant_id' => 1, 'user_id' => 7,
                'status' => 1, 'name' => '验收门店', 'logo_url' => '',
            ]);
        }
    }
    class MerchantStoreDesign
    {
        public static array $record = [];
        public static function create(array $data): void { self::$record = $data; }
        public static function where(...$args): StorefrontQuery { return new StorefrontQuery(self::$record); }
    }
}

namespace {
    use app\api\logic\merchant\StoreDesignLogic;
    use app\common\model\merchant\MerchantStoreDesign;
    require dirname(__DIR__) . '/app/api/logic/merchant/StoreDesignLogic.php';
    require dirname(__DIR__) . '/app/api/logic/merchant/MerchantScope.php';

    function request(): object { return (object)['tenantId' => 1, 'userId' => 7]; }
    function check(bool $condition, string $message): void
    {
        if (!$condition) throw new RuntimeException($message);
    }
    $shop = 'https://example.test/shops/123?a=1&b=2';
    $input = [
        'features' => ['video_kuaishou' => true, 'review_dianping' => true, 'service_wifi' => false],
        'link' => [
            'title' => '旧版通用链接',
            'video_kuaishou' => '/videos/42',
            'service_drive' => ['phone' => '010-55550123'],
            'follow_channels' => ['fallbackUrl' => '/wechat', 'qrImageUrl' => '/sample.png'],
            'notes_moments' => ['copyText' => '演示分享文案'],
            'review_dianping' => ['actionType' => 'ai_copy', 'actionParams' => [
                'href' => $shop, 'schemeUrl' => 'dianping://shop/123', 'copyText' => '店铺文案',
                'internal' => '不要公开',
            ]],
            'service_wifi' => ['actionType' => 'wifi_connect', 'ssid' => '门店网络', 'password' => ' guest '],
        ],
    ];
    $normalize = new ReflectionMethod(StoreDesignLogic::class, 'normalize');
    $saved = $normalize->invoke(null, $input);
    check($saved['link']['title'] === '旧版通用链接', '原有通用链接字段应保留');
    check($saved['link']['service_wifi']['password'] === ' guest ', 'Wi-Fi 密码需保留空格');
    MerchantStoreDesign::$record = ['config' => json_encode($saved), 'files' => '[]'];
    $links = (array)StoreDesignLogic::storefront(40)['feature_links'];
    check($links['service_drive']['phone'] === '010-55550123', '代驾电话应能往返');
    check($links['follow_channels']['qrImageUrl'] === '/sample.png', '微信入口应能读取二维码');
    check($links['notes_moments']['copyText'] === '演示分享文案', '朋友圈入口应能读取文案');
    check($links['video_kuaishou']['fallbackUrl'] === '/videos/42', '已启用卡片应返回站内链接');
    check($links['review_dianping'] === [
        'actionType' => 'ai_copy', 'fallbackUrl' => $shop, 'schemeUrl' => 'dianping://shop/123', 'copyText' => '店铺文案',
    ], '点评的店铺链接、App 和文案应通过保存和公开读取往返');
    check(!array_key_exists('service_wifi', $links) && !array_key_exists('title', $links),
        '隐藏功能和后台通用字段不可公开');
    foreach (['javascript:alert(1)', '//example.test', 'https://user@example.test'] as $bad) {
        $input['link']['video_kuaishou'] = $bad;
        try {
            $normalize->invoke(null, $input);
            throw new RuntimeException('无效链接被保存');
        } catch (InvalidArgumentException $expected) {}
    }
    $input['link']['video_kuaishou'] = '/videos/42';
    $input['link']['review_dianping'] = ['schemeUrl' => 'dianping://shop/123'];
    try {
        $normalize->invoke(null, $input);
        throw new RuntimeException('点评卡缺少店铺网页仍被保存');
    } catch (InvalidArgumentException $expected) {}
    $files = [];
    $legacy = $normalize->invokeArgs(null, [$input, &$files, false]);
    check(!isset($legacy['link']['review_dianping']) && isset($legacy['link']['video_kuaishou']),
        '单张旧卡片的无效配置不能阻塞整页');
    MerchantStoreDesign::$record = [];
    $config = StoreDesignLogic::detail(['store_id' => 40])['config'];
    $config['features']['follow_douyin'] = $config['features']['follow_channels'] = true;
    $channelAction = ['actionType' => 'wechat_link', 'qrImageUrl' => '/channel-qr.png'];
    $config['link']['follow_channels'] = $channelAction;
    foreach (['/pc/seed-card-experience?feature=follow_douyin', 'https://example.test/profile/shop', ''] as $index => $url) {
        if ($url === '') {
            unset($config['link']['follow_douyin']);
        } else {
            $config['link']['follow_douyin'] = ['fallbackUrl' => $url];
        }
        $result = StoreDesignLogic::save(['store_id' => 40, 'config' => $config]);
        check($result['revision'] === $index + 1, '保存应更新装修版本');
        $config = StoreDesignLogic::detail(['store_id' => 40])['config'];
        $public = (array)StoreDesignLogic::storefront(40)['feature_links'];
        foreach ([$config['link'], $public] as $links) {
            check(($links['follow_douyin']['fallbackUrl'] ?? '') === $url, '关注抖音的新增、修改、清空应可回读');
            check($links['follow_channels'] === $channelAction, '无网页链接的视频号应保留二维码');
        }
    }
    echo "Storefront card save, detail and public read checks passed.\n";
}
