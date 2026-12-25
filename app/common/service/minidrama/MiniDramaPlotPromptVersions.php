<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use InvalidArgumentException;
use think\db\exception\PDOException;
use think\facade\Db;

/** 平台共用的爆款提炼规则。仅追加版本，输出协议始终由程序提供。 */
final class MiniDramaPlotPromptVersions
{
    public const TABLE = 'minidrama_plot_prompt_version';
    private const CONFLICT = '提炼指令已更新，请刷新并对比最新版本后再保存';

    /** 每次读取主库，避免常驻进程沿用旧指令。 */
    public static function current(): array
    {
        $default = ['version' => 0, 'prompt' => MiniDramaPlotSkills::EXTRACT_RULES];
        if (!class_exists(Db::class)) {
            return $default;
        }
        try {
            $row = Db::name(self::TABLE)->master()->field('version,prompt')->order('version', 'desc')->find();
        } catch (PDOException|\PDOException $error) {
            if (self::driverCode($error) !== 1146) {
                throw $error;
            }
            return $default;
        }
        return $row ? ['version' => (int)$row['version'], 'prompt' => (string)$row['prompt']] : $default;
    }

    public static function settings(): array
    {
        $current = self::current();
        $history = [];
        if ($current['version'] > 0) {
            // 两次读取之间可能已有新版本，历史只列到本次返回的指令。
            $rows = Db::name(self::TABLE)->master()->where('version', '<=', $current['version'])
                ->field('version,editor,update_time')->order('version', 'desc')->select();
            foreach ($rows as $row) {
                $history[] = self::metadata($row);
            }
        }
        return $current + [
            'default_prompt' => MiniDramaPlotSkills::EXTRACT_RULES,
            'protocol' => MiniDramaPlotSkills::EXTRACT_PROTOCOL,
            'update_time' => $history[0]['update_time'] ?? 0,
            'history' => $history,
        ];
    }

    public static function detail(int $id): array
    {
        if ($id === 0) {
            return ['version' => 0, 'prompt' => MiniDramaPlotSkills::EXTRACT_RULES, 'editor' => '系统默认', 'update_time' => 0];
        }
        $row = Db::name(self::TABLE)->master()->where('version', $id)
            ->field('version,prompt,editor,update_time')->find();
        if (!$row) {
            throw new InvalidArgumentException('找不到该版本的提炼指令');
        }
        return self::metadata($row) + ['prompt' => (string)$row['prompt']];
    }

    public static function save(int $admin, array $input): array
    {
        $version = $input['version'] ?? null;
        if ((!is_int($version) && !is_string($version)) || !preg_match('/\A(?:0|[1-9][0-9]{0,9})\z/', (string)$version)) {
            throw new InvalidArgumentException('缺少有效的版本号，请刷新后重试');
        }
        $version = (int)$version;
        $prompt = is_string($input['prompt'] ?? null) ? trim($input['prompt']) : '';
        if (!preg_match('/\S/u', $prompt) || mb_strlen($prompt, 'UTF-8') > 12000) {
            throw new InvalidArgumentException('提炼指令请填写 1 至 12000 个字符');
        }
        return Db::transaction(static function () use ($admin, $version, $prompt): array {
            $actor = Db::name('admin')->where(['id' => $admin, 'disable' => 0])->whereNull('delete_time')
                ->field('id,name')->lock(true)->find();
            if (!$actor) {
                throw new InvalidArgumentException('当前管理员不可用');
            }
            if ($version !== self::current()['version']) {
                throw new InvalidArgumentException(self::CONFLICT);
            }
            // 并发编辑同一版本时只能有一人插入 N+1；首次保存也由主键保护。
            try {
                Db::name(self::TABLE)->insert([
                    'version' => $version + 1,
                    'prompt' => $prompt,
                    'admin_id' => $admin,
                    'editor' => trim((string)$actor['name']) ?: '管理员 #' . $admin,
                    'update_time' => time(),
                ]);
            } catch (PDOException|\PDOException $error) {
                throw match (self::driverCode($error)) {
                    1062 => new InvalidArgumentException(self::CONFLICT),
                    1146 => new InvalidArgumentException('请先完成爆款提炼指令数据库升级'),
                    default => $error,
                };
            }
            return self::settings();
        });
    }

    private static function metadata(array $row): array
    {
        return ['version' => (int)$row['version'], 'editor' => (string)$row['editor'], 'update_time' => (int)$row['update_time']];
    }

    private static function driverCode(PDOException|\PDOException $error): int
    {
        return (int)($error instanceof PDOException
            ? ($error->getData()['PDO Error Info']['Driver Error Code'] ?? 0)
            : ($error->errorInfo[1] ?? 0));
    }
}
