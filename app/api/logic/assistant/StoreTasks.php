<?php
declare(strict_types=1);

namespace app\api\logic\assistant;

use app\api\logic\mobile_ops\{Identity, Problem, Scope, Tasks};

/** PC 商家本人只能操作自己名下的经营台。品牌不明确时不选择默认品牌。 */
final class StoreTasks
{
    public static function enabled(): bool
    {
        return Availability::flag('mobile_tasks_enabled');
    }

    public static function handle(Actor $actor, string $text, bool $dispatch): array
    {
        if ($actor->mobile) {
            return (new Assignment($actor->mobile, true))->preview($text);
        }
        if (!self::enabled()) {
            return ['text' => '本站未开通跨端经营任务。请在手机经营台操作。'];
        }
        $brands = $actor->merchant('brand')->order('id')->column('name', 'id');
        if (!$brands) {
            return ['text' => '请先联系负责人分配品牌，再给手机端员工派任务。'];
        }
        $header = preg_split('/[：:\n]/u', $text, 2)[0];
        $named = array_filter($brands, fn($brand) => $brand !== '' && str_contains($header, $brand));
        if (count($named) !== 1 && count($brands) !== 1) {
            $stores = $actor->merchant('store')->whereIn('brand_id', array_keys($brands))->field('name,brand_id')->select();
            $ids = [];
            foreach ($stores as $store) {
                if ($store['name'] !== '' && str_contains($header, $store['name'])) {
                    $ids[$store['brand_id']] = $brands[$store['brand_id']];
                }
            }
            if (count($ids) === 1 && !$named) {
                $named = $ids;
            } else {
                return ['text' => '请明确经营任务所属的品牌。', 'rows' => array_slice(array_values($brands), 0, 10),
                    '_slot' => ['type' => 'choice', 'choices' => array_slice(array_values($brands), 0, 10), 'suffix' => ' ' . $text],
                    'example' => reset($brands) . ' ' . $text, 'topic' => 'operations'];
            }
        }
        $brand = (int)array_key_first($named ?: $brands);
        $scope = (new Identity($actor->tenant))->actor($actor->user, $brand, 0);
        if (!$dispatch) {
            return self::list($scope, $text);
        }
        $answer = (new Assignment($scope))->preview($text);
        $answer['topic'] = 'operations';
        unset($answer['links']);
        if (isset($answer['example'])) {
            $answer['example'] = $scope->brandName . ' ' . $answer['example'];
        }
        if (isset($answer['_slot'])) {
            $answer['_slot']['prefix'] = $scope->brandName . ' ' . ($answer['_slot']['prefix'] ?? '');
        }
        if (isset($answer['_plan'])) {
            $answer['_plan']['pcBrand'] = $scope->brand;
            $answer['_plan']['pcName'] = $scope->brandName;
            array_unshift($answer['rows'], '手机经营台 · ' . $scope->brandName);
        }
        return $answer;
    }

    public static function owner(Actor $actor, array $plan): Scope
    {
        Problem::allow(!$actor->mobile && self::enabled() && !empty($plan['pcBrand']));
        $scope = (new Identity($actor->tenant))->actor($actor->user, $plan['pcBrand'], 0);
        Problem::need($scope->brandName === $plan['pcName'], '品牌资料已更改，请重新确认', '', 409);
        return $scope;
    }

    private static function list(Scope $scope, string $text): array
    {
        $filter = preg_match('/待验收|待审核/u', $text) ? 'review'
            : (str_contains($text, '已完成') ? 'done' : (preg_match('/待处理|待办/u', $text) ? 'open' : ''));
        $params = ['filter' => $filter];
        if (preg_match('/[「“]([^」”]{1,60})[」”]/u', $text, $m)) {
            $params['search'] = $m[1];
        }
        $result = (new Tasks($scope))->run('tasks', $params);
        $states = ['done' => '已完成', 'pending' => '待处理', 'opened' => '已查看', 'late' => '已逾期',
            'returned' => '已退回', 'delegate' => '待分派', 'review' => '待验收', 'cancelled' => '已撤回'];
        $rows = [];
        foreach (array_slice($result['list'], 0, 8) as $task) {
            $progress = $task['pending'] ? '待门店分派 ' . $task['pending'] . ' 家' :
                "完成 {$task['done']}/{$task['count']} · 待验收 {$task['review']} 人";
            $rows[] = $task['title'] . ' · ' . ($states[$task['status']] ?? '请核对') . ' · ' . $progress;
        }
        return ['text' => $scope->brandName . ' · 手机经营任务 ' . $result['total'] . ' 项', 'rows' => $rows,
            'note' => ($result['total'] > 8 ? '显示前 8 项。' : '') . '请在手机经营台打开任务详情，核对凭证后验收。',
            'suggestions' => [$scope->brandName . ' 查看待验收经营任务', $scope->brandName . ' 给员工派经营任务'],
            'topic' => 'operations'];
    }
}
