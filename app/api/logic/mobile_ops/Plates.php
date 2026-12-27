<?php
declare(strict_types=1);

namespace app\api\logic\mobile_ops;

use app\common\service\merchant\NfcCodeService;
use think\facade\Db;

/** 只向本店管理者发放平台生成的公开落地页，不接收客户端自定义链接或芯片 UID。 */
final class Plates
{
    public function __construct(private Scope $s) {}

    public function run(string $op, int $store, array $v): array
    {
        $rows = Db::name('merchant_nfc_code')->where(['tenant_id' => $this->s->tenant, 'store_id' => $store]);
        if ($op === 'nfc') {
            $search = Problem::text($v, 'search', 60, '码牌', false);
            if ($search !== '') {
                $rows->whereLike('code|remark', '%' . addcslashes($search, '_%\\') . '%');
            }
            $count = (clone $rows)->count();
            $list = $rows
                ->field('id,code,remark')
                ->order('id desc')
                ->page(max(1, (int) ($v['page'] ?? 1)), 30)
                ->select()
                ->toArray();
            $this->s->audit('nfc.read', $store);
            return [
                'list' => array_map([$this, 'present'], $list),
                'total' => $count,
                'more' => max(1, (int) ($v['page'] ?? 1)) * 30 < $count,
            ];
        }
        $code = strtoupper(Problem::text($v, 'code', 6, '码牌编号'));
        Problem::need(preg_match('/^(?=.*[A-Z])(?=.*\d)[A-Z0-9]{6}$/D', $code), '请输入 6 位字母和数字组合', 'code');
        if ($op === 'nfcBind') {
            (new Identity($this->s->tenant))->throttle('plate:' . $this->s->user . ':' . $this->s->memberId, 30);
            try {
                return Db::transaction(function () use ($rows, $store, $code) {
                    $this->s->store($store, true);
                    $binding = NfcCodeService::activate($this->s->user, ['store_id' => $store, 'code' => $code]);
                    $row = $rows->where('id', $binding['id'])->find();
                    Problem::allow($row, '未能核实码牌归属，请刷新门店');
                    $this->s->audit('nfc.bind', (int) $row['id']);
                    return $this->present($row);
                });
            } catch (\DomainException $e) {
                throw new Problem($e->getMessage(), 'code');
            }
        }
        $row = $rows->where('code', $code)->find();
        Problem::allow($row, '此码牌未绑定到当前门店，请重新选择');
        $plate = $this->present($row);
        Problem::need($plate['url'] !== '', $plate['reason']);
        $this->s->audit($op === 'nfcVerified' ? 'nfc.client_verified' : 'nfc.prepare', (int) $row['id']);
        return $plate;
    }

    private function present(array $row): array
    {
        $code = (string) $row['code'];
        $url = NfcCodeService::publicUrl($code);
        $host = (string) parse_url($url, PHP_URL_HOST);
        $valid =
            str_contains($host, '.') &&
            filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) &&
            !filter_var($host, FILTER_VALIDATE_IP) &&
            !preg_match('/\.(local|test|invalid|example|internal|localhost)$/iD', $host) &&
            $url === 'https://' . $host . NfcCodeService::PUBLIC_PAGE_PATH . '?code=' . $code &&
            preg_match('/^[A-Z0-9]{6}$/D', $code);
        return [
            'code' => $code,
            'name' => $row['remark'] ?: '门店码牌',
            'url' => $valid ? $url : '',
            'reason' => $valid ? '' : '还没有可用的公开地址，请先在服务端配置 NFC_PUBLIC_ORIGIN 为正式 HTTPS 域名。',
        ];
    }
}
