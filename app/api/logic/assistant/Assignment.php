<?php
declare(strict_types=1);

namespace app\api\logic\assistant;

use app\api\logic\mobile_ops\{Directory, Dispatch, Problem, Scope};

final class Assignment
{
    public function __construct(private Scope $scope, private bool $mobilePicker = false) {}

    public static function recognizes(string $text): bool
    {
        return (bool)preg_match('/派(?:发)?(?:一[个项条]|个)?(?:手机端?|门店|经营台?)?任务|分派给|指派|给.{1,32}(?:安排|布置|发个|发一项|下发)|(?:新建|建个|创建|安排|布置|下发|分配|分派).{0,16}任务|任务(?:给|交给)|让.{1,24}(?:今天|明天|后天)/u', $text)
            && !preg_match('/^(?:查|看|哪些|有多少)|记录|查看|进度|任务列表|任务状态|待分派任务/u', $text);
    }

    public function preview(string $text): array
    {
        $s = $this->scope;
        if ($s->role === 'employee') {
            return ['text' => '派任务需要总部或店长权限。你可以查看分给自己的任务并提交回执。',
                'links' => [Guides::link('tasks', '查看我的任务')]];
        }
        $stores = $s->stores()->order('id')->field('id,name')->select()->toArray();
        if (!$stores) {
            return ['text' => '先添加一家门店，再安排任务。', 'links' => [Guides::link('stores', '管理门店')]];
        }
        $target = $this->target($text, $stores);
        if (!isset($target['task'])) {
            $tail = preg_split('/[，,]|(?=今天|今日|明天|明日|后天|\d{4}-\d{1,2}-)/u', $text, 2)[1] ?? '';
            $target['_slot'] = ['type' => 'recipient', 'prefix' => '给', 'tail' => $tail];
            return $target;
        }
        $timed = self::numericTime($text);
        $schedule = preg_split('/(?<!\d)[：:]|[：:](?!\d)|\n/u', $timed, 2)[0];
        $due = self::deadline($schedule);
        $brief = self::brief($timed);
        if (!$due || $brief === '' || mb_strlen($brief) > 1500) {
            $hint = !$due ? '请给出未来的截止时间，按北京时间执行。' : '请补充任务要求，最多 1500 字。';
            $answer = $this->prompt($hint, $target['recipient'], $brief);
            if ($due) {
                $time = (new \DateTimeImmutable('@' . $due))->setTimezone(new \DateTimeZone('Asia/Shanghai'))->format('Y-m-d H:i');
                $answer['example'] = str_replace('明天 17:00', $time, $answer['example']);
            }
            $answer['_slot'] = ['type' => 'requirements',
                'prefix' => explode('，', $answer['example'], 2)[0] . '，',
                'due' => $time ?? '',
                'brief' => $brief];
            $answer['text'] = $target['recipient'] . ' · ' . $hint;
            return $answer;
        }
        $title = mb_substr(preg_split('/[\n。；]/u', $brief)[0] ?: $brief, 0, 80);
        $platform = preg_match('/抖音|小红书|快手|朋友圈/u', $text, $m) ? $m[0] : '门店执行';
        $review = !isset($target['task']['self']) &&
            !preg_match('/无需验收|不用验收|不需要验收|免验收/u', preg_split('/[：:](?!\d\d)/u', $timed, 2)[0]);
        $target['task'] += compact('title', 'brief', 'platform', 'due', 'review');
        $time = (new \DateTimeImmutable('@' . $due))->setTimezone(new \DateTimeZone('Asia/Shanghai'))->format('Y-m-d H:i');
        return [
            'text' => '确认创建经营任务',
            'detail' => $brief, 'topic' => 'assign',
            'rows' => ['接收人 · ' . $target['recipient'], '截止 · ' . $time . '（北京时间）',
                '平台 · ' . $platform, $review ? '提交回执后需验收' : '无需验收'],
            'note' => '仅在经营台内分派，由接收人完成实际操作。',
            'confirm' => '确认创建任务', '_plan' => ['kind' => 'assign'] + $target,
        ];
    }

    private function prompt(string $text, string $recipient = '', string $brief = ''): array
    {
        $template = '给' . ($recipient ? str_replace([' · ', '自己执行', '（由门店分派）'], ['的', '自己', ''], $recipient) : '员工姓名') . '派任务，明天 17:00 前：' . ($brief ?: '拍摄三张新品照片');
        return ['text' => $text, 'topic' => 'assign', 'example' => $template,
            'links' => [Guides::link('assign', '打开任务表单')]];
    }

    private function target(string $text, array $stores): array
    {
        $s = $this->scope;
        $names = array_column($stores, 'name', 'id');
        $object = preg_split('/[：:\n]|(?:今天|今日|明天|明日|后天|\d{4}-\d{1,2}-)/u', $text, 2)[0];
        $object = trim(preg_replace('/[，,]\s*(?:免验收|无需验收|不需要验收|不用验收)?\s*$/u', '', $object));
        $object = preg_replace('/^(?:请|麻烦|帮我|请帮我|我要|我想|给我|为我|在|\s)+/u', '', $object);
        if ($s->brandName !== '' && str_starts_with($object, $s->brandName)) {
            $object = ltrim(mb_substr($object, mb_strlen($s->brandName)));
        }
        $object = preg_replace('/[「」“”"\s]/u', '', $object);
        $object = preg_replace('/(?:派发?|安排|布置|下发|发|分配|创建|新建|分派)(?:一[个项条]|个)?(?:手机端?|门店|经营台?)?任务/u', '派任务', $object);
        $isSelf = preg_match('/自己执行|我来执行|给自己|的自己|自己做|给我本人/u', $object);
        $recipient = preg_replace('/^(?:把任务交给|把任务分配给|派任务给|派任务到|分派给|指派给|交给|发给|给|向|到|让|安排|指派|为|派任务|任务给)/u', '', $object);
        $recipient = preg_replace('/(?:派任务|分派|安排|下发|布置|去执行|，|,)+$/u', '', $recipient);
        $matches = array_filter($names, fn($name) => $name !== '' && str_contains($object, $name));
        $store = count($matches) === 1 ? (int)array_key_first($matches) : 0;
        if (!$store && count($names) === 1 && $isSelf) {
            $store = (int)array_key_first($names);
        }
        if ($store && $isSelf && in_array($recipient, ['自己', '自己执行', '我本人', '我来执行', '自己做', $names[$store] . '的自己', $names[$store] . '自己执行'], true)) {
            return ['task' => ['self' => true, 'selfStore' => $store], 'store' => $store,
                'storeName' => $names[$store], 'recipient' => $names[$store] . ' · 自己执行'];
        }
        if ($store && !$isSelf && $s->role === 'brand' && $recipient === $names[$store]) {
            return ['task' => ['stores' => [$store]], 'store' => $store, 'storeName' => $names[$store],
                'recipient' => $names[$store] . '（由门店分派）'];
        }
        $members = (new Directory($s))->members(['access' => 'active'] + ($store ? ['store' => $store] : []));
        $people = array_filter($members['list'], fn($p) => $p['enabled'] && ($s->role === 'brand' || $p['role'] === 'employee'));
        $candidates = array_filter($people, fn($p) => $p['name'] !== '' && str_contains($object, $p['name']));
        if ($members['more'] && preg_match('/(?:给|让|指派|分派)(.{1,60}?)(?:派任务|安排|布置|发个|下发|$)/u', $object, $m)) {
            $filter = trim(preg_replace('/^.*?店的/u', '', $m[1]), ' ');
            if ($filter !== '') {
                $members = (new Directory($s))->members(['access' => 'active', 'search' => $filter] + ($store ? ['store' => $store] : []));
                $candidates = array_filter($members['list'], fn($p) => $p['enabled'] && $p['name'] === $filter
                    && ($s->role === 'brand' || $p['role'] === 'employee'));
            }
        }
        $unavailable = preg_match('/(?:给|向|让|指派|交给)([^，、:：]{1,36}店)的/u', $object, $unknown)
            && !in_array($unknown[1], $names, true);
        if (!$isSelf && !$unavailable && count($matches) <= 1 && count($candidates) === 1 && !$members['more']) {
            $person = reset($candidates);
            $storeName = $names[$person['store']];
            $without = str_replace([$storeName, $person['name']], '', $recipient);
            $exact = $recipient;
            if (str_starts_with($exact, $storeName)) {
                $exact = preg_replace('/^的/u', '', mb_substr($exact, mb_strlen($storeName)));
            }
            $roleName = $person['role'] === 'manager' ? '店长' : '员工';
            if ($exact !== $person['name'] && $exact !== $roleName . $person['name']) {
                return $this->prompt('请提供一位接收人的门店和姓名，避免误派给同名员工。');
            }
            // “给小王和小李”不能在只识别到一人时缩减收件范围。
            if (preg_match('/、|以及|和|还有|全部|所有|每个人|全体|同时|多人|多店/u', $without)) {
                return $this->prompt('请一次指定一位员工，或打开新建任务表单选择多人。');
            }
            $store = (int)$person['store'];
            $data = ['staff' => [(int)$person['id']]];
            $resolved = (new Dispatch($s))->targets($data);
            return ['receiver' => (int)$resolved[0]['member_id'], 'revision' => $person['revision'], 'task' => $data, 'store' => $store, 'storeName' => $names[$store], 'person' => $person['name'],
                'recipient' => $names[$store] . ' · ' . $person['name']];
        }
        $choices = [];
        foreach (array_slice($people, 0, 4) as $person) {
            $choices[] = $names[$person['store']] . '的' . $person['name'];
        }
        if ($s->role === 'brand') {
            $choices = array_merge($choices, array_slice(array_values($names), 0, 3));
        }
        $sample = $choices[0] ?? (reset($names) . '的自己');
        $hint = '请在任务中写明门店或执行人、截止时间和要求。重名时请打开表单选择。';
        $result = $this->prompt($hint, $sample, str_contains($text, '：') ? self::brief($text) : '');
        if ($choices) {
            $result['rows'] = ['可选对象 · ' . implode('、', $choices)];
        }
        if ($this->mobilePicker) {
            // 只提供可编辑的示例文本。选人后仍须重新解析、核对接收人权限并单独确认。
            $tail = preg_split('/[，,]|(?=今天|今日|明天|明日|后天|\d{4}-\d{1,2}-)/u', $text, 2)[1] ?? '';
            $labels = [];
            if (count($names) === 1 || $store) {
                $labels['自己执行'] = ($names[$store] ?? reset($names)) . '的自己';
            }
            foreach ($choices as $name) {
                $labels[$name] = $name;
            }
            foreach ($labels as $label => $value) {
                $command = $tail !== '' ? '给' . $value . '派任务，' . $tail : $this->prompt('', $value)['example'];
                if (mb_strlen($command) <= 1800) {
                    $result['recipients'][] = ['title' => (string)$label, 'prompt' => $command];
                }
            }
        }
        return $result;
    }

    private static function numericTime(string $text): string
    {
        return preg_replace_callback('/(今天|今日|明天|明日|后天|\d{4}-\d{1,2}-\d{1,2})\s*(上午|中午|下午|晚上|早上)?\s*([零一二两三四五六七八九十]{1,3})(?=[点时])/u', function ($m) {
            $digits = ['一' => 1, '二' => 2, '两' => 2, '三' => 3, '四' => 4, '五' => 5, '六' => 6, '七' => 7, '八' => 8, '九' => 9, '零' => 0];
            if (str_contains($m[3], '十')) {
                [$a, $b] = explode('十', $m[3]);
                $hour = ($a === '' ? 1 : ($digits[$a] ?? 99)) * 10 + ($b === '' ? 0 : ($digits[$b] ?? 99));
            } else {
                $hour = $digits[$m[3]] ?? 99;
            }
            return $m[1] . $m[2] . $hour;
        }, $text, 1);
    }

    private static function brief(string $text): string
    {
        if (preg_match('/(?:(?<!\d)[：:]|[：:](?!\d)|\n)\s*(.*)$/us', $text, $match)) {
            return trim($match[1]);
        }
        if (preg_match('/(?:\d{1,2}点(?:半|\d{1,2}分)?|[:：]\d{2}|\d{1,2}时)(.*)$/us', $text, $match)) {
            return trim(preg_replace('/^\s*(?:之前|前)?[，,、\s]*(?:(?:完成|要求)[：:]\s*)?/u', '', $match[1]));
        }
        return '';
    }

    public static function deadline(string $text, ?\DateTimeImmutable $now = null): ?int
    {
        $zone = new \DateTimeZone('Asia/Shanghai');
        $now = $now ? $now->setTimezone($zone) : new \DateTimeImmutable('now', $zone);
        if (!preg_match('/(今天|今日|明天|明日|后天|\d{4}-\d{1,2}-\d{1,2})\s*(上午|中午|下午|晚上|早上)?\s*(\d{1,2})(?:[:：](\d{2})(?!\d)|[时点](半|\d{1,2}分)?(?!\d))/u', $text, $m)) {
            return null;
        }
        $date = match ($m[1]) {
            '今天', '今日' => $now,
            '明天', '明日' => $now->modify('+1 day'),
            '后天' => $now->modify('+2 days'),
            default => \DateTimeImmutable::createFromFormat('!Y-n-j', $m[1], $zone),
        };
        $hour = (int)$m[3];
        $minute = ($m[5] ?? '') === '半' ? 30 : (int)(($m[4] ?? '') ?: ($m[5] ?? 0));
        if ($m[2] !== '' && ($hour > 12 || $hour === 0 || ($m[2] === '晚上' && $hour === 12))) {
            return null;
        }
        if ($m[2] === '中午' && !in_array($hour, [11, 12, 1, 2], true)) {
            return null;
        }
        if ((in_array($m[2], ['下午', '晚上'], true) && $hour < 12) || ($m[2] === '中午' && $hour < 3)) {
            $hour += 12;
        }
        if (!$date || $hour > 23 || $minute > 59 || (str_contains($m[1], '-') && \DateTimeImmutable::getLastErrors())) {
            return null;
        }
        $deadline = $date->setTime($hour, $minute);
        return $deadline > $now ? $deadline->getTimestamp() : null;
    }
}
