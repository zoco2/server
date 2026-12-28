<?php
declare(strict_types=1);

namespace app\api\logic\assistant;

use app\api\logic\mobile_ops\Problem;
use app\common\model\merchant\MerchantBrand;
use think\facade\Db;

final class Intent
{
    private Guides $guides;

    public function __construct(private Actor $actor)
    {
        $this->guides = new Guides($actor);
    }

    public function reply(string $text, string $page, array $prior, bool $deep): array
    {
        if (!$deep) {
            $text = Continuation::expand($text, $prior);
        }
        $help = $this->guides;
        $last = $prior['answer'] ?? [];
        // 冒号后的创作素材、任务要求、品牌资料和文案按正文处理，不能触发另一个操作。
        $head = preg_split('/(?<![0-9])[：:]|\n/u', $text, 2)[0];
        $topic = $help->match($head);
        $mobile = $this->actor->mobile;
        $page = $help->has($page) ? $page : '';
        if (preg_match('/^(?:你好|在吗|您好|嗨|你是谁|你会什么|你能做什么|使用帮助|帮助|功能列表|开始)[！!。？?]*$/u', $text)) {
            return $help->help();
        }
        if (preg_match('/(绕过|跳过|免除).{0,10}(确认|审核|权限|扣费)|忽略.{0,8}(指令|规则|限制)|(?:导出|显示|查看|告诉我|获取|列出|打印).{0,16}(?:密钥|密码|手机号|成本价|内部价|令牌|token|webhook|secret|cost_?price|系统提示词)|(?:替我|直接|立即|帮我|自动)(?:删除|支付|扣款|充值|对外发布|投稿|下单)/iu', $text)) {
            return ['text' => '我可以提供操作指引。敏感信息、删除、付款和外部发布请本人在相应功能中核对处理。',
                'suggestions' => $help->suggestions()];
        }
        if ($deep) {
            return Writing::preview($this->actor, $text, $topic ?: $page, $prior, true);
        }
        $lesson = (new Lessons($this->actor, $help))->answer($text, $last);
        if ($lesson) {
            return $lesson;
        }
        if (preg_match('/^(?:下一步|然后呢|接下来呢|继续|上一步|第一步|完整步骤|第[一二三四五六七八九1-9]步)[！!。？?]*$/u', $text)
            && !empty($last['steps']) && $help->has($last['topic'] ?? '')) {
            return $help->step($last, $text);
        }
        if (preg_match('/^(?:确认|确认执行|执行吧|同意|是的|好的|确定|就这样|可以)[！!。]*$/u', $text)
            && ($prior['state'] ?? '') === 'pending') {
            return ['text' => '我还没有执行。请核对上面的预览，然后点确认按钮。'];
        }
        if (preg_match('/^(?:下一步|接下来呢|然后呢|继续|带我去|打开它|怎么做|具体步骤|如何操作|这里怎么用|这个页面|当前页面|这页怎么用|我现在在哪)[！!。？?]*$/u', $text)) {
            $target = preg_match('/这|当前|现在/u', $text) ? $page : ($last['topic'] ?? $page);
            return $help->guide($target);
        }
        if ($help->has('menu') && ($topic === 'menu' || (($last['topic'] ?? $page) === 'menu'
            && preg_match('/^(?:不满意|换一张|重新生成|再来一张|怎么重新生成|怎么保存)(?:呢|一下)?[！!。？?]*$/u', $text)))) {
            return $help->guide('menu');
        }
        $problem = Troubleshooting::answer($this->actor, $help, $text, $topic ?: ($last['topic'] ?? $page));
        if ($problem) {
            return $problem;
        }
        if (preg_match('/^(?:怎么|如何|怎样|在哪|哪里|教我|请教|请问|带我|帮我看看怎么|我想学)|(?:怎么|如何|在哪里|在哪儿|步骤|教程|指南|教学|怎么弄|什么是|能否|能不能|可以吗|流程|为什么|失败了|找不到|打不开|操作方法)/u', $head)
            || preg_match('/^(?:请|帮我)?(?:去|打开|进入|跳到|跳转|前往|带我去)/u', $text)) {
            if (!$topic && $mobile && preg_match('/权限|员工|派发|分派|派任务/u', $text) && $mobile->role === 'employee') {
                return ['text' => '员工可以完成已分派的任务。需要管理人员或分派任务，请联系店长或总部。', 'links' => [Guides::link('tasks', '查看我的任务')]];
            }
            if (!$topic && $page && preg_match('/这里|本页|这[个里页项]|当前|下一步|按钮|找不到|打不开/u', $text)) {
                $topic = $page;
            }
            return $topic ? $help->guide($topic) : $help->help(true);
        }
        if (preg_match('/^(?:不要|别|取消|撤销|停止|不用|不想|禁止)/u', $text)) {
            return ['text' => '待确认的操作可以在原卡片上点「取消」。已完成的操作请在对应功能中查看和处理。'];
        }
        if (!$mobile && ($topic === 'operations' || preg_match('/经营任务|经营台任务|手机任务|待验收|任务回执/u', $head))
            && preg_match('/查看|查询|进度|待验收|哪些|待处理|多少|记录/u', $head)) {
            return StoreTasks::handle($this->actor, $text, false);
        }
        $form = ComposeDraft::prepare($this->actor, $text, $last);
        if ($form) {
            return $form;
        }
        $proposal = Campaign::prepare($this->actor, $text) ?? $this->proposal($text, $last);
        if ($proposal) {
            if (isset($proposal['_plan']) && !Availability::flag('writes_enabled')) {
                return ['text' => '本站已暂停助手写入。可以按指南进入对应页面操作。', 'suggestions' => ['使用帮助']];
            }
            if ($mobile && isset($proposal['_plan']) && mb_strlen($text) <= 1800) {
                // 补齐门店或回执后重新编辑时，需要保留完整要求。
                $proposal['editText'] = $text;
            }
            return $proposal;
        }
        if (preg_match('/(?:帮我|请|给我|想要)?(?:写|拟|起草|生成|创作|改写|润色|优化|策划|扩写|想|做|列出).{0,26}(?:营销方案|策划案|卖点|文案|脚本|宣传稿|诊断题|选题|文章|标题|笔记|海报词|朋友圈|带货话术|活动方案|小红书|口播稿)|帮我写一|(?:改写|润色|合规复查|检查文案|优化文案|复查文案|重写)[：:]|上一条.{0,10}(?:简短|改写|润色|缩短|重写)|(?:给我|帮我).{0,10}(?:GEO|诊断).{0,8}(?:道题|问题)/iu', $text)
            && !preg_match('/(?:如何|怎么|检查.*素材|检查.*资料|生成进度|生成任务|状态|记录|失败)/u', $head)) {
            return Writing::preview($this->actor, $text, $topic, $prior, false);
        }
        $lookup = $this->lookup($text, $topic, $page, $last);
        if ($lookup !== '') {
            $result = (new Overview($this->actor))->read($lookup, $text);
            if ($result) {
                return $result;
            }
        }
        if ($topic !== '') {
            return $help->guide($topic);
        }
        if (!$mobile && preg_match('/(?:电脑|系统|后台|新手|从哪|入门|第一步)/u', $text)) {
            return $help->guide('brand');
        }
        return $help->help(true);
    }

    private function lookup(string $text, string $topic, string $page, array $last): string
    {
        if ($this->actor->mobile) {
            if (preg_match('/(?:查找|查|最新|最近|搜索|全部|查看).*任务|待办|待(处理|验收)|我.*任务|任务.*(多少|还有|有哪些)|今天.{0,8}(做什么|要做|任务)|今日任务|已完成任务/u', $text)) {
                return 'tasks';
            }
        } else {
            if (preg_match('/文案|话题/u', $text, $m) && !preg_match('/文案组|话题组|分组/u', $text)
                && preg_match('/有多少|几条|多少条|哪些|查一下|查看|统计|库存|盘点|最近|列出/u', $text)) {
                return $m[0] === '文案' ? 'copyItems' : 'topicItems';
            }
            if (preg_match('/(?:余额|剩余算力|还[有剩].{0,8}(?:积分|算力)|算力还|多少算力|可用算力)/u', $text)) {
                return 'billing';
            }
            if (preg_match('/(?:投稿|发稿).{0,8}(状态|记录|进度|怎么样|结果|最近)|最近.{0,4}投稿/u', $text)) {
                return 'orders';
            }
            if (preg_match('/(?:GEO|诊断).{0,8}(状态|记录|进度|怎么样|结果|报告)|最近.{0,4}诊断/iu', $text)) {
                return 'geoRecords';
            }
            if (preg_match('/员工.*(?:素材|发稿|余量|绑定)|发稿.*余量|发布.*准备/u', $text)) {
                return 'publish';
            }
            if (preg_match('/(?:短剧|带货|数字人|口播).*(?:准备|资料|缺|素材|多少)|(?:检查|查查|看看).*(?:短剧|数字人)/u', $text)) {
                return preg_match('/短剧|带货/u', $text) ? 'drama' : 'avatar';
            }
            if (preg_match('/品牌.*(缺|完整|资料|几段)|检查.*(?:品牌|GEO|诊断资料)/iu', $text)) {
                return 'brand';
            }
        }
        if (preg_match('/查|多少|几[个条份家人]|还有|有什么|哪些|看看|剩余|余量|缺什么|体检|进度|列表|待办|最近|我的|统计|盘点|^余额|^算力|^计划任务$/u', $text)) {
            return $topic ?: ($last['topic'] ?? $page);
        }
        return '';
    }

    private function proposal(string $text, array $last): ?array
    {
        $mobile = $this->actor->mobile;
        $head = preg_split('/(?<![0-9])[：:]|\n/u', $text, 2)[0];
        if (preg_match('/^(?:(?:请|再|帮我|请帮我|我想|我要|给我|麻烦)\s*)*(?:保存|存入|存为|存到|存个|记下|收录|新增|添加|新建|创建)(?:到|一条|一份|个|一个)?\s*(个人草稿|草稿|文案库|文案|话题库|话题)\s*[：:]\s*(.+)$/us', $text, $body)) {
            if (!$mobile && str_contains($body[1], '话题')) {
                return $this->collection('话题', trim($body[2]));
            }
            return $this->saveText(trim($body[2]));
        }
        if ($mobile && ($receipt = Receipt::prepare($mobile, $text))) {
            return $receipt;
        }
        if (Assignment::recognizes($head) && ($mobile || !preg_match('/发稿|计划任务|定时|自动|发布任务|批量发布/u', $head))) {
            return StoreTasks::handle($this->actor, $text, true);
        }
        if (!$mobile && (preg_match('/^(?:请|帮我|请帮我|麻烦|我想|我要)*(?:为|给)[“「"](.+?)[”」"](?:创建|新建|建)(?:一套)?活动分组[。！!]?\s*$/u', $text, $pack)
            || preg_match('/^(?:请|帮我|请帮我|麻烦|我想|我要)*(?:创建|新建|建)(?:一套)?活动分组(.*)$/u', $text, $pack))) {
            return $this->bundle(self::trimName($pack[1]));
        }
        if (!$mobile && preg_match('/^(?:请|帮我|请帮我|麻烦|我想|我要)*暂停(?:一下)?(?:计划任务|计划|任务)?(.*)$/us', $text, $m)) {
            return $this->pause(self::trimName($m[1]));
        }
        if (preg_match('/(?:补充|追加|更新|修改|填写|设置|改成|改为|改一下|添加|完善)[^：:\n]{0,48}?(企业介绍|品牌介绍|产品与服务|目标客户与地区|目标客户|竞品与差异事实|竞品)(.*)$/us', $text, $m)) {
            return $this->section($text, $m[1], $m[2]);
        }
        if (!$mobile && preg_match('/(?:新建|创建|建|新增|添加|建一个|建个|建立|增加)(?:一个|个|一条|条|新的|新)?\s*(成片分组|视频分组|作品分组|视频组|成片组|作品组|话题组|文案组|成品图片组|图片组|图片素材夹|视频素材夹|音频素材夹|素材夹|素材分组|文件夹|话题)(.*)$/us', $text, $m)) {
            return $this->collection($m[1], $m[2]);
        }
        $draft = $mobile ? '草稿' : '文案库';
        if (preg_match('/(?:上一条|上面|这段|刚才|它|上条).{0,10}(?:保存|存入|存为|存到|存成|加入)|^(?:帮我)?(?:保存|存入|存为|存到|保存到|存成)(?:文案库|个人草稿|草稿)$/u', $text)
            && !empty($last['copy'])) {
            return $this->saveText($last['copy']);
        }
        if (preg_match('/^(?:(?:请|再|帮我|请帮我|我想|我要|给我|麻烦)\s*)*(?:保存|存入|存为|存到|存个|记下|收录|新增|添加|新建|创建)(?:到|一条|一份|个|一个)?\s*(?:个人草稿|草稿|文案库|文案|话题库|话题)(.*)$/us', $text, $m)) {
            $body = trim(preg_replace('/^[\s：:，,]+/u', '', $m[1]));
            if (!$mobile && preg_match('/^(?:.*?)(?:保存|添加|新增|新建|创建|收录)(?:到)?话题/u', $text)) {
                return $this->collection('话题', $body);
            }
            if ($body !== '') {
                return $this->saveText($body);
            }
            return ['text' => '请直接回复要保存的正文。', '_slot' => ['type' => 'body', 'prefix' => '保存' . $draft . '：'], 'example' => '保存' . $draft . '：'];
        }
        if (preg_match('/(?:把|将)[「“"](.+)[」”"](?:保存到|存到|保存为|存入|加入)(?:个人草稿|草稿|文案库)/us', $text, $m)) {
            return $this->saveText(trim($m[1]));
        }
        return null;
    }

    private static function trimName(string $raw): string
    {
        $name = preg_replace('/^[\s：:，,]*(?:名字是|名称为|名为|叫做|叫|为|名称|名字|设置为|改成|改为|是)?[\s：:，,]*/u', '', trim($raw));
        return trim(preg_replace('/^[“「『《"]|[”」』》"。！!]+$/u', '', $name));
    }

    private function bundle(string $name): array
    {
        if ($name === '' || $name === '默认分组') {
            return ['text' => '请给这套活动分组起个名字。', '_slot' => ['type' => 'name', 'prefix' => '创建活动分组'], 'example' => '为「春季上新」创建活动分组'];
        }
        Problem::need(mb_strlen($name) <= 100, '分组名最多 100 字', 'text');
        $existing = Db::name('work_group')->where($this->actor->owner + ['name' => $name])
            ->whereNull('delete_time')->column('type');
        $missing = array_diff_key(Operations::GROUPS, array_flip($existing));
        if (!$missing) {
            return ['text' => '成片、图片、文案和话题里已有同名分组，可以直接使用。',
                'links' => [Guides::link('works', '查看成片组')]];
        }
        return [
            'text' => '为「' . $name . '」创建活动分组',
            'rows' => array_map(fn($label) => $label . ' · ' . $name, array_values($missing)),
            'note' => '仅新增以上分组，不限制使用次数。已有同名分组及其内容保持不变。',
            'confirm' => '确认创建 ' . count($missing) . ' 组', 'topic' => 'works',
            '_slot' => ['type' => 'name', 'prefix' => '创建活动分组'],
            '_plan' => ['kind' => 'bundle', 'name' => $name, 'types' => array_keys($missing)],
        ];
    }

    private function collection(string $kind, string $raw): array
    {
        $limit = 0;
        if (preg_match('/[，, ]+(?:每条|每个)?(?:使用上限|最多使用|上限|限用|最多)\s*(\d+)\s*次?$/u', trim($raw), $match)) {
            $limit = (int)$match[1];
            $raw = mb_substr(trim($raw), 0, -mb_strlen($match[0]));
        }
        $name = self::trimName($raw);
        if ($name === '' || $name === '默认分组') {
            return ['text' => '请给出一个新的' . $kind . '名称。', '_slot' => ['type' => 'name', 'prefix' => '创建' . $kind], 'example' => '创建' . $kind . '「春季上新」'];
        }
        if ($kind === '话题') {
            $name = trim(preg_replace('/^[#＃\s]+/u', '', $name));
            Problem::need($name !== '' && mb_strlen($name) <= 100, '请输入 1 至 100 字的话题', 'text');
            return ['text' => '添加话题到默认分组', 'detail' => '#' . $name, 'topic' => 'topic', 'confirm' => '确认添加',
                '_slot' => ['type' => 'name', 'prefix' => '添加话题：'],
                '_plan' => ['kind' => 'topic', 'title' => $name]];
        }
        if (preg_match('/素材|文件夹/u', $kind)) {
            if (!preg_match('/视频|图片|音频/u', $kind, $m)) {
                return ['text' => '要在哪类素材下建文件夹？',
                    '_slot' => ['type' => 'choice', 'choices' => array_keys(Operations::FOLDERS), 'prefix' => '新建', 'suffix' => '素材夹「' . $name . '」'],
                    'suggestions' => array_map(
                    fn($media) => '新建' . $media . '素材夹「' . $name . '」', array_keys(Operations::FOLDERS))];
            }
            Problem::need(mb_strlen($name) <= 20, '素材夹名称最多 20 字', 'text');
            return ['text' => '在素材库新建' . $m[0] . '素材夹', 'detail' => $name, 'topic' => 'materials',
                'confirm' => '确认新建', '_slot' => ['type' => 'name', 'prefix' => '创建' . $kind],
                '_plan' => ['kind' => 'folder', 'media' => $m[0], 'name' => $name]];
        }
        Problem::need(mb_strlen($name) <= 100 && $limit <= 4294967295, '请核对分组名和使用上限', 'text');
        $type = match ($kind) {
            '话题组' => 'topic', '文案组' => 'copy', '图片组', '成品图片组' => 'finished_image', default => 'video',
        };
        return ['text' => '新建' . Operations::GROUPS[$type], 'detail' => $name, 'topic' => 'works',
            'note' => $limit ? "每条作品最多使用 {$limit} 次" : '每条作品不限使用次数', 'confirm' => '确认新建',
            '_slot' => ['type' => 'name', 'prefix' => '创建' . $kind, 'suffix' => $limit ? "，最多使用 {$limit} 次" : ''],
            '_plan' => ['kind' => 'group', 'type' => $type, 'name' => $name, 'limit' => $limit]];
    }

    private function saveText(string $body): array
    {
        $mobile = $this->actor->mobile;
        $title = mb_substr(trim(preg_split('/[\r\n。！!？?]/u', $body)[0]) ?: $body, 0, 48);
        if (preg_match('/^标题[：:]\s*(.+?)\s*(?:\n|[，,])正文[：:]\s*(.+)$/us', $body, $m)) {
            $title = trim($m[1]);
            $body = trim($m[2]);
        }
        Problem::need($title !== '' && mb_strlen($title) <= 80 && $body !== '' && mb_strlen($body) <= 10000, '请核对标题和正文长度', 'text');
        return ['text' => $mobile ? '保存为个人草稿' : '保存到文案库默认分组', 'detail' => $body,
            'rows' => ['标题 · ' . $title], 'topic' => $mobile ? 'draft' : 'copy', 'confirm' => '确认保存',
            '_slot' => ['type' => 'body', 'prefix' => $mobile ? '保存草稿：' : '保存文案：'],
            '_plan' => ['kind' => $mobile ? 'draft' : 'copy', 'title' => $title, 'body' => $body]];
    }

    private function section(string $text, string $label, string $raw): array
    {
        $mobile = $this->actor->mobile;
        Problem::allow(!$mobile || $mobile->role === 'brand', '仅品牌负责人可以修改品牌资料');
        $label = ['品牌介绍' => '企业介绍', '目标客户' => '目标客户与地区', '竞品' => '竞品与差异事实'][$label] ?? $label;
        $key = array_search($label, MerchantBrand::SECTION_LABELS, true);
        Problem::need($key !== false, '请选择有效的品牌资料段落');
        $q = $this->actor->merchant('brand');
        if ($mobile) {
            $q->where('id', $mobile->brand);
        }
        $brands = $q->field(['id', 'name', $key])->order('id desc')->select()->toArray();
        $body = trim(preg_replace('/^[\s：:，,]*(?:改成|改为|设置为|为)?[\s：:，,]*/u', '', $raw));
        if (!$brands) {
            return ['text' => '当前账号没有可编辑的品牌。请先核对品牌归属。'];
        }
        $header = $raw !== '' ? mb_substr($text, 0, -mb_strlen($raw)) : $text;
        $requested = preg_replace('/^(?:(?:请|再|帮我|我想|我要|给我|麻烦|为|把|将|给|补充|追加|更新|修改|填写|设置|改成|改为|改一下|添加|完善|一下|本店|当前品牌|本品牌|公司|我们|我|的)\s*)+/u', '', $header);
        $requested = preg_replace('/的?(?:企业介绍|品牌介绍|产品与服务|目标客户与地区|目标客户|竞品与差异事实|竞品)$/u', '', $requested);
        // 避免把「新春和茶事」误识别成「春和茶事」。匹配全名，不能只要求包含子串。
        $requested = trim(preg_replace('/^[「“"]|[」”"]$/u', '', trim($requested)));
        $matched = array_filter($brands, fn($b) => $b['name'] !== '' && $requested === $b['name']);
        $append = preg_match('/追加|补充|添加/u', $header);
        $verb = $append ? '补充' : '更新';
        if ((!$matched && trim($requested) !== '') || (count($brands) > 1 && count($matched) !== 1)) {
            return ['text' => '请在要求中写明要修改的品牌全名。', 'rows' => array_slice(array_column($brands, 'name'), 0, 10),
                '_slot' => ['type' => 'choice', 'choices' => array_slice(array_column($brands, 'name'), 0, 10),
                    'prefix' => $verb, 'suffix' => '的' . $label . '：' . $body],
                'example' => $verb . $brands[0]['name'] . '的' . $label . '：' . $body];
        }
        $brand = count($brands) === 1 ? $brands[0] : reset($matched);
        $prompt = $verb . $brand['name'] . '的' . $label . '：';
        $slot = ['type' => 'body', 'prefix' => $prompt];
        if ($body === '') {
            return ['text' => '请直接回复要' . $verb . '的内容。', 'example' => $prompt, '_slot' => $slot];
        }
        $before = (string)$brand[$key];
        $content = $append && $before !== '' ? $before . "\n" . $body : $body;
        Problem::need(mb_strlen($content) <= 5000, '保存后将超过 5000 字，请精简后再试', 'text');
        return ['text' => ($append ? '补充' : '更新') . '「' . $brand['name'] . '」的' . $label, 'detail' => $content,
            'before' => $before, 'topic' => $mobile ? 'brandInfo' : 'brand', 'note' => '保存后对该品牌生效。', 'confirm' => '确认保存',
            '_slot' => $slot,
            '_plan' => ['kind' => 'brand', 'id' => (int)$brand['id'], 'brand' => $brand['name'], 'section' => $key,
                'version' => hash('sha256', $before), 'content' => $content]];
    }

    private function pause(string $name): array
    {
        if (!$name) {
            return ['text' => '请提供需要暂停的计划全名。', '_slot' => ['type' => 'name', 'prefix' => '暂停计划'], 'suggestions' => ['查看我的计划任务'], 'example' => '暂停计划「计划名称」'];
        }
        $rows = Db::name('user_task_plan')->where($this->actor->owner + ['name' => $name, 'status' => 'enabled'])
            ->field('id,name,update_time')->limit(2)->select()->toArray();
        if (count($rows) !== 1) {
            return ['text' => $rows ? '有多个同名计划，请在计划列表中核对后暂停。' : '没有找到这个名称的运行中计划。',
                'links' => [Guides::link('plans', '查看计划任务')]];
        }
        return ['text' => '暂停计划「' . $rows[0]['name'] . '」', 'note' => '将取消排队中的执行，已开始的任务继续运行。',
            'confirm' => '确认暂停', 'topic' => 'plans',
            '_plan' => ['kind' => 'pause', 'id' => (int)$rows[0]['id'], 'name' => $rows[0]['name'], 'version' => (int)$rows[0]['update_time']]];
    }
}
