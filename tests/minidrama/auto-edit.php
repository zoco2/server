<?php

declare(strict_types=1);

namespace think\facade {
    final class Db {
        public static function transaction(callable $action): mixed { return $action(); }
    }
}

namespace app\common\model\minidrama {
    final class MiniDramaAutoEditPlan extends \ArrayObject {
        public static array $rows = [];
        public function save(array $values): void { foreach ($values as $key => $value) $this[$key] = $value; }
        public function refresh(): self { return $this; }
        public static function create(array $values): self {
            $id = count(self::$rows) + 1;
            return self::$rows[$id] = new self($values + ['id' => $id, 'error_message' => '']);
        }
        public static function where(array $where): PlanQuery { return new PlanQuery($where); }
    }

    final class PlanQuery {
        public function __construct(private array $where) {}
        public function lock(bool $lock): self { return $this; }
        public function select(): array {
            return array_filter(MiniDramaAutoEditPlan::$rows, fn($row) =>
                !array_diff_assoc($this->where, array_intersect_key($row->getArrayCopy(), $this->where)));
        }
        public function find(): ?MiniDramaAutoEditPlan { return array_values($this->select())[0] ?? null; }
        public function findOrFail(): MiniDramaAutoEditPlan { return $this->find() ?? throw new \LogicException(); }
    }
}

namespace app\common\service\minidrama {
    final class MiniDramaLibrary {
        public static function id(mixed $value): ?int { return is_int($value) && $value > 0 ? $value : null; }
    }
    final class MiniDramaScripts {
        public static function project(int $user, int $id, bool $lock = false): array {
            return ['tenant_id' => 7, 'name' => 'Test project'];
        }
    }
    final class MiniDramaShotVideos {
        public static array $states = [];
        public static function autoEditSources(int $user, int $projectId, array $ids, bool $withDialogue = false): array {
            return array_map(static fn(int $id) => [
                'state' => self::$states[$id] ?? 'waiting', 'video_id' => 'video-' . $id, 'size' => '720x1280',
            ] + ($withDialogue ? ['dialogue' => $id === 19 ? '' : "line-$id"] : []), $ids);
        }
    }
    final class MiniDramaVideoMerge {
        public static function aspectRatio(string $size): string { return '9:16'; }
    }
}

namespace app\common\service\smart_edit {
    final class SmartEditBillingService {
        public static int $points = 5;
        public static array $charges = [];
        public static function unitPoints(): int { return self::$points; }
        public static function reserve(int $tenant, int $user, int $points, int $count, string $no): void {
            self::$charges[] = [$tenant, $user, $points, $count, $no];
        }
    }
    final class SmartEditService {
        public const MAX_CLIPS = 20;
        public static array $tasks = [];
        public static array $dispatched = [];
        public static function lockOutputGroup(int $tenant, int $user, array $params): int {
            return $params['work_group_id'];
        }
        public static function createTask(int $tenant, int $user, array $options, array $clips, int $workGroupId, array $modelHubVideoIds): array {
            $id = count(self::$tasks) + 1;
            return self::$tasks[$id] = ['id' => $id, 'task_no' => 'task-' . $id, 'options' => $options, 'group' => $workGroupId, 'videos' => $modelHubVideoIds];
        }
        public static function dispatch(array $task): void { self::$dispatched[] = $task['id']; }
    }
}

namespace {
    use app\common\model\minidrama\MiniDramaAutoEditPlan;
    use app\common\service\minidrama\MiniDramaAutoEdit;
    use app\common\service\minidrama\MiniDramaShotVideos;
    use app\common\service\smart_edit\SmartEditBillingService;
    use app\common\service\smart_edit\SmartEditService;

    require __DIR__ . '/../../app/common/service/smart_edit/SmartEditSubtitleStyle.php';
    require __DIR__ . '/../../app/common/service/smart_edit/VideoEditService.php';
    require __DIR__ . '/../../app/common/service/minidrama/MiniDramaAutoEdit.php';

    function expectSame(mixed $expected, mixed $actual): void {
        if ($expected !== $actual) {
            throw new \RuntimeException(var_export([$expected, $actual], true));
        }
    }

    $input = ['project_id' => 2, 'job_ids' => [12, 11], 'merge' => true, 'subtitles' => true,
        'expected_unit_points' => 5, 'work_group_id' => 6, 'subtitle_y_percent' => 0,
        'subtitle_font_size' => 72, 'subtitle_font' => 'SimSun'];
    expectSame('waiting', MiniDramaAutoEdit::register(8, $input)['status']);
    MiniDramaShotVideos::$states[11] = 'ready';
    MiniDramaAutoEdit::afterShot(8, 2, 11);
    expectSame([], SmartEditService::$tasks);
    MiniDramaShotVideos::$states[12] = 'ready';
    MiniDramaAutoEdit::afterShot(8, 2, 12);
    MiniDramaAutoEdit::afterShot(8, 2, 12);
    expectSame([1], MiniDramaAutoEdit::register(8, $input)['task_ids']);
    expectSame(['video-12', 'video-11'], SmartEditService::$tasks[1]['videos']);
    expectSame(['y_percent' => 0, 'font_size' => 72, 'font' => 'SimSun'], SmartEditService::$tasks[1]['options']['auto_subtitle_style']);
    expectSame(6, SmartEditService::$tasks[1]['group']);
    expectSame([[7, 8, 5, 1, 'task-1']], SmartEditBillingService::$charges);
    expectSame([1], SmartEditService::$dispatched);

    MiniDramaShotVideos::$states += [13 => 'ready', 14 => 'ready', 15 => 'failed', 16 => 'ready'];
    expectSame([2, 3], MiniDramaAutoEdit::register(8, array_replace($input, ['job_ids' => [13, 14], 'merge' => false]))['task_ids']);
    expectSame(['video-13'], SmartEditService::$tasks[2]['videos']);
    expectSame(['video-14'], SmartEditService::$tasks[3]['videos']);
    expectSame('failed', MiniDramaAutoEdit::register(8, array_replace($input, ['job_ids' => [15]]))['status']);
    SmartEditBillingService::$points = 6;
    expectSame('failed', MiniDramaAutoEdit::register(8, array_replace($input, ['job_ids' => [16]]))['status']);
    expectSame([1, 2, 3], SmartEditService::$dispatched);
    expectSame(3, count(SmartEditBillingService::$charges));
    expectSame(4, count(MiniDramaAutoEditPlan::$rows));
    SmartEditBillingService::$points = 5;
    MiniDramaShotVideos::$states += array_fill_keys(range(17, 23), 'ready');
    $aligned = $input + ['subtitle_options' => ['align_dialogue' => true, 'highlight' => true]];
    $aligned['job_ids'] = [18, 19, 17];
    expectSame([4], MiniDramaAutoEdit::register(8, $aligned)['task_ids']);
    expectSame([4], MiniDramaAutoEdit::register(8, $aligned)['task_ids']);
    expectSame(['line-18', '', 'line-17'], SmartEditService::$tasks[4]['options']['auto_subtitle_style']['alignment_texts']);
    $aligned['job_ids'] = [21, 20];
    $aligned['merge'] = false;
    expectSame([5, 6], MiniDramaAutoEdit::register(8, $aligned)['task_ids']);
    expectSame(['line-21'], SmartEditService::$tasks[5]['options']['auto_subtitle_style']['alignment_texts']);
    expectSame(['line-20'], SmartEditService::$tasks[6]['options']['auto_subtitle_style']['alignment_texts']);
    $aligned['job_ids'] = [22, 23];
    $aligned['merge'] = true;
    $aligned['subtitles'] = false;
    expectSame([7], MiniDramaAutoEdit::register(8, $aligned)['task_ids']);
    expectSame([], SmartEditService::$tasks[7]['options']['auto_subtitle_style']);
    expectSame(7, count(SmartEditBillingService::$charges));
    echo "Auto-edit callback, replay, ordering, subtitles, grouped outputs, and billing checks passed.\n";
}
