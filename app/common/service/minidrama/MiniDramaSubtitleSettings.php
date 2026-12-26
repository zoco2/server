<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use app\common\service\smart_edit\SmartEditSubtitleStyle;
use InvalidArgumentException;
use RuntimeException;
use think\db\Query;
use think\facade\Db;

final class MiniDramaSubtitleSettings
{
    private const KEY = 'subtitle_settings';

    public static function read(int $user, mixed $id): array
    {
        $project = MiniDramaLibrary::id($id) ?? throw new InvalidArgumentException('请选择剧本');
        $values = self::values(self::owned($user, $project)->find());
        return ['project_id' => $project, 'settings' => $values->{self::KEY} ?? null];
    }

    public static function save(int $user, array $input): array
    {
        $project = MiniDramaLibrary::id($input['project_id'] ?? null)
            ?? throw new InvalidArgumentException('请选择剧本');
        $patch = $input['settings'] ?? null;
        $migrate = $input['migrate'] ?? false;
        if (!is_array($patch) || !$patch || !is_bool($migrate)) {
            throw new InvalidArgumentException('请提供有效的字幕设置');
        }
        self::validate($patch);
        return Db::transaction(static function () use ($user, $project, $patch, $migrate): array {
            $values = self::values(self::owned($user, $project)->lock(true)->find());
            $current = $values->{self::KEY} ?? null;
            // 旧浏览器只允许首次迁移，不能覆盖另一台设备刚保存的设置。
            if (!$migrate || $current === null) {
                $next = array_replace((array)$current, $patch);
                if (isset($patch['options'])) {
                    $next['options'] = array_replace((array)($current->options ?? []), $patch['options']);
                }
                $values->{self::KEY} = $next;
                // 单独写这一列，避免 ORM 自动修改 update_time，影响分镜的 revision。
                self::owned($user, $project)->update([
                    'form_values_json' => json_encode($values, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                ]);
            }
            return ['project_id' => $project, 'settings' => $values->{self::KEY}];
        });
    }

    private static function owned(int $user, int $project): Query
    {
        $tenant = (int)(request()->tenantId ?? 0);
        $accountTenant = (int)(request()->userInfo['tenant_id'] ?? $tenant);
        if ($tenant <= 0 || $user <= 0 || $accountTenant !== $tenant) {
            throw new InvalidArgumentException('请先登录');
        }
        return Db::name('minidrama_project')->where([
            'id' => $project, 'tenant_id' => $tenant, 'user_id' => $user,
        ])->whereNull('delete_time');
    }

    private static function values(?array $row): object
    {
        if (!$row) {
            throw new InvalidArgumentException('剧本不存在');
        }
        $json = $row['form_values_json'] ?? '';
        if ($json === '') {
            return new \stdClass();
        }
        // 保留同级配置中的嵌套对象，损坏的数据不允许用空配置覆盖。
        $values = json_decode($json);
        if ($values === []) {
            return new \stdClass();
        }
        if (!is_object($values) || (isset($values->{self::KEY}) && !is_object($values->{self::KEY}))) {
            throw new RuntimeException('项目设置读取失败，请稍后重试');
        }
        return $values;
    }

    private static function validate(array $patch): void
    {
        foreach ($patch as $key => $value) {
            $valid = match ($key) {
                'enabled', 'auto_enabled' => is_bool($value),
                'font' => SmartEditSubtitleStyle::validFont($value),
                'options' => SmartEditSubtitleStyle::validOptions($value),
                'font_size' => is_int($value) && $value >= 12 && $value <= 120,
                'y_percent' => is_int($value) && $value >= 8 && $value <= 92,
                'mode' => in_array($value, ['AI_ASR', 'AI_FONT_TEMPLATE'], true),
                'template_id' => is_string($value) && strlen($value) <= 128 && trim($value) === $value
                    && !preg_match('/[\x00-\x1F\x7F]/', $value),
                default => false,
            };
            if (!$valid) {
                throw new InvalidArgumentException('字幕设置无效，请检查字体、样式、位置与模板');
            }
        }
    }
}
