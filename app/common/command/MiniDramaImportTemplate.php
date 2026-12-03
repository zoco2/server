<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\service\minidrama\MiniDramaTemplates;
use InvalidArgumentException;
use JsonException;
use think\console\Command;
use think\console\Input;
use think\console\input\Argument;
use think\console\input\Option;
use think\console\Output;

final class MiniDramaImportTemplate extends Command
{
    protected function configure(): void
    {
        $this->setName('minidrama:import-template')->setDescription('检查或迁移旧短剧模板')
            ->addArgument('tenant-id', Argument::REQUIRED, '旧模板所属租户 ID')
            ->addArgument('template-id', Argument::OPTIONAL, '旧模板 ID')
            ->addOption('platform', null, Option::VALUE_NONE, '以平台模板导入一条记录')
            ->addOption('batch', null, Option::VALUE_NONE, '核对租户现有共享模板，按清单导入平台')
            ->addOption('manifest', null, Option::VALUE_REQUIRED, '以旧模板 ID 为键的审核和素材配置 JSON 文件')
            ->addOption('apply', null, Option::VALUE_NONE, '写入 V1 并转存批准的平台素材；默认只检查');
    }

    protected function execute(Input $input, Output $output): int
    {
        $tenant = filter_var($input->getArgument('tenant-id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $rawTemplate = $input->getArgument('template-id');
        $template = filter_var($rawTemplate, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $batch = (bool)$input->getOption('batch');
        if (!$tenant || ($batch ? $rawTemplate !== null : !$template)) {
            $output->writeln('请填写有效的租户 ID，并指定旧模板 ID 或 --batch');
            return 1;
        }
        try {
            $apply = (bool)$input->getOption('apply');
            $platform = $batch || (bool)$input->getOption('platform');
            $manifest = self::manifest($input->getOption('manifest'), $platform);
            if ($platform && $apply && $manifest === []) {
                throw new InvalidArgumentException('导入平台需提供审核清单 --manifest');
            }
            if (!$batch) {
                $result = MiniDramaTemplates::importLegacy($tenant, $template, $apply, $manifest[$template] ?? null, $platform);
                self::write($output, ['apply_requested' => $apply] + $result);
                return $apply && $result['blockers'] !== [] ? 1 : 0;
            }

            $inventory = MiniDramaTemplates::platformImportInventory($tenant);
            $unexpected = array_diff(array_keys($manifest), $inventory['eligible_ids']);
            if ($unexpected !== []) {
                throw new InvalidArgumentException('审核清单包含不属于本租户共享范围的模板 ID：' . implode(', ', $unexpected));
            }
            $items = [];
            foreach ($inventory['eligible_ids'] as $id) {
                $approval = $manifest[$id] ?? null;
                try {
                    $items[] = MiniDramaTemplates::importLegacy($tenant, $id, $apply && $approval !== null, $approval, true);
                } catch (InvalidArgumentException | JsonException $error) {
                    $items[] = ['source_id' => $id, 'blockers' => [$error->getMessage()]];
                }
            }
            self::write($output, ['apply_requested' => $apply, 'source_tenant_id' => $tenant,
                'private_excluded' => $inventory['private_excluded'], 'items' => $items]);
            return $apply && array_filter($items, static fn(array $item): bool =>
                isset($manifest[$item['source_id']]) && $item['blockers'] !== []) !== [] ? 1 : 0;
        } catch (InvalidArgumentException | JsonException $error) {
            $output->writeln($error->getMessage());
            return 1;
        }
    }

    private static function manifest(?string $path, bool $platform): array
    {
        if ($path === null) {
            return [];
        }
        if (!is_file($path) || !is_readable($path)) {
            throw new InvalidArgumentException('审核清单文件不可读');
        }
        $json = file_get_contents($path);
        if ($json === false) {
            throw new InvalidArgumentException('审核清单文件不可读');
        }
        $manifest = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($manifest) || !str_starts_with(ltrim($json), '{')) {
            throw new InvalidArgumentException('审核清单必须以旧模板 ID 为键');
        }
        foreach ($manifest as $id => $entry) {
            if (!is_int($id) || $id <= 0 || !is_array($entry)
                || array_diff(array_keys($entry), ['approved', 'revision', 'publish_media', 'material_slots', 'platform_media', 'resume_template_id'])) {
                throw new InvalidArgumentException('审核清单包含无效的旧模板配置');
            }
            if (array_key_exists('resume_template_id', $entry) && (!$platform || !is_int($entry['resume_template_id']) || $entry['resume_template_id'] <= 0)) {
                throw new InvalidArgumentException('恢复 ID 必须是有效的平台模板 ID');
            }
        }
        return $manifest;
    }

    private static function write(Output $output, array $result): void
    {
        $output->writeln(json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }
}
