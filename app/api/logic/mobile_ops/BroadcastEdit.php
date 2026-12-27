<?php
declare(strict_types=1);

namespace app\api\logic\mobile_ops;

use app\common\service\app\smart_clip\SmartClipService as Editor;

/** PC 口播剪辑属于成片后处理工具。输入仅来自本次生成或本人的原片，模型生成仍走 Model Hub。 */
final class BroadcastEdit
{
    public static function fields(array $v): array
    {
        return [
            'id' => Problem::text($v, 'id', 128, '剪辑模板'),
            'name' => Problem::text($v, 'name', 120, '模板名称', false),
            'title' => Problem::text($v, 'title', 120, '剪辑标题', false),
            'speaker' => Problem::text($v, 'speaker', 40, '姓名', false),
            'intro' => Problem::text($v, 'intro', 120, '介绍', false),
        ];
    }

    /** 只接受本账号在当前品牌与门店生成的原片。忽略客户端传入的文件、时长和原片地址。 */
    public static function original(Scope $s, int $movie): array
    {
        $row = $s
            ->rows('movie')
            ->where(['id' => $movie, 'actor' => $s->memberId, 'store_id' => $s->storeId, 'kind' => 'avatar'])
            ->whereIn('state', ['ready', 'error'])
            ->whereIn('engine', ['local', 'hub'])
            ->find();
        Problem::allow($row, '原片不存在或不属于当前身份');
        $d = MovieSpec::read($row);
        $id = !empty($d['edit'])
            ? (int) MoviePlan::rows($row)
                ->whereIn('kind', ['video', 'local'])
                ->where('state', 'done')
                ->value('asset_id')
            : (int) $row['asset_id'];
        Problem::allow(
            $id &&
                $s
                    ->rows('asset')
                    ->where(['id' => $id, 'author' => $s->memberId])
                    ->whereNull('deleted_at')
                    ->find(),
            '未找到可重新剪辑的原片',
        );
        $media = (new Library($s))->media($id, 1);
        Problem::allow($media['video'], '原片已变更，请重新选择');
        return [
            'source' => $movie,
            'sourceAsset' => $id,
            'sourceName' => $media['title'],
            'seconds' => $row['engine'] === 'local' ? $d['duration'] : $d['seconds'],
            'store' => $d['store'],
            'channel' => $d['channel'],
            'brief' => $d['brief'],
            'ratio' => $d['ratio'],
        ];
    }

    private static function params(array $d, int $seconds): array
    {
        $v = $d['edit'];
        return [
            'styleId' => $v['id'],
            'title' => $v['title'],
            'duration' => $seconds,
            'api' => Editor::API_REALMAN,
            'introduceCard' => array_filter(
                ['name' => $v['speaker'], 'description' => $v['intro']],
                fn($s) => $s !== '',
            ),
        ];
    }

    public static function price(Scope $s, array $row, array $d, int $seconds): array
    {
        Problem::allow($s->ai);
        $item = (new StudioCatalog($s))->style($d['edit']['id']);
        Problem::need($item['name'] === $d['edit']['name'], '所选模板已经更新，请重新选择');
        MovieHub::ticket($row, 101, false);
        try {
            $q = Editor::estimate($s->tenant, self::params($d, $seconds));
            Problem::need(
                isset($q['user_charge_points']) && is_numeric($q['user_charge_points']),
                '无法取得剪辑报价',
            );
            $points = (float) $q['user_charge_points'];
            return [
                'reserved' => $points,
                'digest' => hash(
                    'sha256',
                    json_encode(
                        [$q['channel'], $q['quality'], $q['ratio'], $item['id'], $seconds, $points],
                        JSON_THROW_ON_ERROR,
                    ),
                ),
            ];
        } catch (\Throwable) {
            throw new Problem('口播剪辑暂时无法报价，可重试或关闭自动剪辑');
        }
    }

    public static function find(Scope $s, array $row, array $d): int
    {
        return Editor::taskIdForSource(
            $s->tenant,
            $s->user,
            Editor::SOURCE_MOBILE_AVATAR,
            (int) $row['id'],
            $d['edit']['id'],
        );
    }

    public static function submit(Scope $s, array $row, array $d, array $step, callable $mark): int
    {
        Problem::need((int) $row['id'] <= 4294967295, '项目编号超出剪辑范围');
        $q = self::price($s, $row, $d, (int) $step['seconds']);
        Problem::need(hash_equals($step['digest'], $q['digest']), '剪辑价格有变化，原片已保留，请重新确认剪辑');
        $url = MovieHub::ticket($row, 101, true);
        $mark(hash('sha256', $url));
        try {
            $response = Editor::generate(
                $s->tenant,
                $s->user,
                self::params($d, (int) $step['seconds']) + [
                    'videoUrl' => $url,
                    'source_app' => Editor::SOURCE_MOBILE_AVATAR,
                    'source_result_id' => (int) $row['id'],
                ],
            );
            $id = (int) ($response['task_id'] ?? 0);
            Problem::need($id, '剪辑单尚未返回编号');
            return $id;
        } catch (\Throwable) {
            // 编辑服务先写本地任务再派单。即使断连也只能按原片找回任务，禁止自动重复提交。
            $id = self::find($s, $row, $d);
            Problem::need($id, '剪辑未提交，请检查余额与模板设置。原片已保留。');
            return $id;
        }
    }

    public static function status(Scope $s, array $row, array $d, array $step, int $id): array
    {
        $r = Editor::taskDetail($s->tenant, $id, $s->user);
        Problem::allow(
            $r['source_app'] === Editor::SOURCE_MOBILE_AVATAR &&
                (int) $r['source_result_id'] === (int) $row['id'] &&
                $r['style_id'] === $d['edit']['id'] &&
                hash_equals((string) $step['result'], hash('sha256', $r['video_url'])),
            '剪辑单与本作品不匹配，已停止导入',
        );
        if (in_array($r['status'], ['failed', 'canceled'], true)) {
            throw new Problem('自动剪辑失败，已保留原片，可重新选择模板');
        }
        return $r;
    }
}
