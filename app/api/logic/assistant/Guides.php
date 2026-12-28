<?php
declare(strict_types=1);

namespace app\api\logic\assistant;

/** 仅下发经核对的业务目标编号。设备端维护自己的路由与可定位控件。 */
final class Guides
{
    private array $items;

    public function __construct(private Actor $actor)
    {
        $this->items = $actor->mobile ? $this->phone() : $this->desktop();
        $readOnly = $actor->mobile && !$actor->mobile->ai;
        $this->items['menu'] = [
            $readOnly ? '查看门店报价图' : '用 AI 菜单生成门店报价图',
            'AI 菜单|AI菜单|价目表|报价图|价格表|门店菜单|菜单图|菜单报价|菜单海报|做菜单|生成菜单',
            $readOnly ? [
                '打开 AI 菜单，核对当前门店，向下查看生成记录。',
                '选择已保存的版本，查看大图或保存原图。需要生成新图请联系品牌负责人开通 AI 权限。',
            ] : [
                '打开 AI 菜单，选择门店，填写菜单标题。',
                '逐项填写名称、价格和单位。也可以点「批量粘贴」，每行一项，例如「招牌拿铁 25元/杯」。',
                '选择风格和图片比例，点「生成报价图」。核对每项价格和本次预计算力后，点「确认生成」。',
                '在生成记录中查看或保存原图。不满意可修改画面要求，点「重新生成」。每次单独确认算力，旧版会保留。',
            ],
            '打开 AI 菜单',
        ];
        if ($actor->mobile) {
            // 手机已发布入口不包含菜单模块。保留桌面客户端现有的使用指引。
            unset($this->items['menu']);
        }
        if (!$actor->mobile && !StoreTasks::enabled()) {
            unset($this->items['operations']);
        }
    }

    public function menu(): array
    {
        $items = [];
        foreach ($this->items as $id => [$title]) {
            $items[] = ['id' => $id, 'title' => $title];
        }
        return $items;
    }

    public function suggestions(): array
    {
        $write = Availability::flag('writes_enabled');
        if (!$this->actor->mobile) {
            return ['第一次用，从哪里开始？', '教我制作短剧带货视频', '检查 GEO 诊断资料',
                $write ? '创建成片组「春季上新」' : '我的算力余额'];
        }
        $list = ['第一次用，从哪里开始？', '我有哪些待处理任务', '如何一键成片'];
        if ($write && isset($this->items['assign'])) {
            $list[] = '帮我派任务';
        } else {
            $list[] = '如何提交回执';
        }
        return $list;
    }

    public function has(string $id): bool
    {
        return isset($this->items[$id]);
    }

    public function guide(string $id): array
    {
        if (!$this->has($id)) {
            return $this->help();
        }
        [$title, , $steps, $button] = $this->items[$id];
        $answer = ['topic' => $id, 'text' => $title, 'steps' => $steps, 'links' => [self::link($id, $button)]];
        if ($id === 'operations') {
            $answer['links'] = [];
            $answer['suggestions'] = ['查看手机经营任务'];
            if (Availability::flag('writes_enabled')) {
                $answer['example'] = '给员工姓名派经营任务，明天 17:00 前：拍三张新品照片';
                $answer['suggestions'][] = '帮我派经营任务';
            }
        } elseif ($id === 'geo') {
            $answer['links'][] = self::link('geoRecords', '看诊断记录');
            $answer['suggestions'] = ['检查 GEO 诊断资料', '教我写宣传稿'];
        } elseif ($id === 'article') {
            $answer['links'][] = self::link('articles', '管理稿件');
            $answer['suggestions'] = ['如何向媒体投稿'];
        } elseif ($id === 'works' && Availability::flag('writes_enabled')) {
            $answer['example'] = Campaign::SAMPLE;
        } elseif ($id === 'publish') {
            $answer['suggestions'] = ['检查员工发稿准备情况'];
        } elseif ($id === 'assign' && Availability::flag('writes_enabled')) {
            $answer['suggestions'] = ['帮我派任务'];
        } elseif ($id === 'return' && Availability::flag('writes_enabled')) {
            $answer['suggestions'] = ['提交回执'];
        } elseif (!$this->actor->mobile && in_array($id, ['avatar', 'drama'], true)) {
            $answer['suggestions'] = [$id === 'drama' ? '检查短剧素材' : '检查数字人素材'];
        }
        return $answer;
    }

    public function step(array $last, string $question): array
    {
        $answer = $this->guide($last['topic']);
        if (str_contains($question, '完整步骤')) {
            return $answer;
        }
        $pos = $last['step'] ?? 1;
        $count = count($answer['steps']);
        if (preg_match('/第([一二三四五六七八九1-9])步/u', $question, $m)) {
            $pos = is_numeric($m[1]) ? (int)$m[1] : mb_strpos('〇一二三四五六七八九', $m[1]) + 0;
        } else {
            $pos += str_contains($question, '上一步') ? -1 : 1;
        }
        $pos = min(max(1, $pos), $count);
        $answer['text'] .= " · 第 {$pos}/{$count} 步";
        $answer['steps'] = [$answer['steps'][$pos - 1]];
        $answer['step'] = $pos;
        $answer['suggestions'] = array_values(array_filter([
            $pos > 1 ? '上一步' : null, $pos < $count ? '下一步' : null, '完整步骤',
        ]));
        return $answer;
    }

    public static function link(string $target, string $label, int $id = 0): array
    {
        return compact('target', 'label', 'id');
    }

    public function help(bool $unknown = false): array
    {
        return [
            'text' => $unknown
                ? '还需要一点信息。请说出要操作的功能和目标，例如「教我做数字人口播」。也可以在使用指南里选一个功能。'
                : '我可以带你找到功能、查看当前数据，也能先拟好操作，等你确认后执行。你想做什么？',
            'suggestions' => $this->suggestions(),
            'canAskModel' => $unknown && Writing::available($this->actor),
        ];
    }

    public function match(string $text): string
    {
        if ($this->has('menu') && preg_match('/AI\s*菜单|门店菜单|菜单(?:海报|图|报价)|(?:做|制作|生成|设计)菜单|报价图|价目表|价格表/iu', $text)) {
            return 'menu';
        }
        if ($this->has('avatar') && preg_match('/(?:照片|人像|图片|头像).{0,12}(开口|说话|口播|念稿|动起来|配音|对口型)|(?:口播|说话).{0,10}(照片|图片)/u', $text)) {
            return 'avatar';
        }
        if (preg_match('/(做|生成|制作).{0,8}(视频|短片|成片)|图生视频/u', $text)
            && preg_match('/只有|照片|图片|图生视频/u', $text) && !preg_match('/批量|混剪|数字人|仿拍|复刻/u', $text)) {
            return $this->actor->mobile ? 'quick' : 'drama';
        }
        if ($this->has('operations') && preg_match('/经营台任务|手机经营任务|经营任务|手机任务|任务回执/u', $text)) {
            return 'operations';
        }
        $result = '';
        $best = 0;
        foreach ($this->items as $id => [$title, $keywords]) {
            if ($text === '教我' . $title || $text === $title) {
                return $id;
            }
            foreach (explode('|', $title . '|' . $keywords) as $word) {
                if (mb_strlen($word) > $best && mb_stripos($text, $word) !== false) {
                    $result = $id;
                    $best = mb_strlen($word);
                }
            }
        }
        return $result;
    }

    /** 给模型的上下文仅含本角色可见的静态指引，不含业务接口响应。 */
    public function grounding(string $id): string
    {
        $rows = [];
        if ($this->has($id)) {
            $rows[] = implode('。', $this->items[$id][2]);
        }
        foreach ($this->items as [$title, , $steps]) {
            $rows[] = $title . '：' . $steps[0];
        }
        return implode("\n", $rows);
    }

    private function desktop(): array
    {
        return [
            'brand' => ['完善品牌资料', '品牌与门店|品牌资料|品牌介绍|企业介绍|产品与服务|目标客户|竞品|新建品牌|添加品牌|品牌', [
                '进入「品牌与门店」的「品牌资料」，核对当前账号已分配的品牌。分配异常时请联系上级。',
                '分别补全企业介绍、产品与服务、目标客户与地区、竞品与差异事实。',
                '保存后再进入创作或诊断，核对实际关联的品牌。你也可以让我检查还缺哪一段。',
            ], '打开品牌与门店'],
            'store' => ['添加和管理门店', '门店|开店|店铺|分店|店面', [
                '在「品牌与门店」切到「门店管理」，先确认所属品牌。',
                '新增门店或选择已有门店，填写名称、地址、营业时间并保存。',
                '在门店详情核对信息，需要对外展示时再进入装修并预览。',
            ], '查看门店'],
            'knowledge' => ['维护品牌知识库', '知识库|知识文章|知识文件|导入资料', [
                '在「品牌与门店」的「品牌资料」页签，向下找到品牌知识库。',
                '按用途建文件夹，补充事实资料或文章，保存后重新打开核对正文。',
                '创作时按需选择资料，避免把其他品牌的信息混进稿件。',
            ], '打开品牌资料'],
            'geo' => ['做 GEO 品牌诊断', 'GEO|品牌诊断|排名诊断|诊断|监测|提及率|品牌在AI|AI推荐|AI搜索|大模型推荐|扩题|拓展问题', [
                '在「GEO诊断」选择品牌和要检测的平台，按需要选择设备。',
                '点「提交诊断」，填写核心产品和用户会问的问题，检查题目、采集量和预计消耗。',
                '确认提交后去诊断记录查看进度和报告。根据缺失的关键词写稿、投稿，稍后用相同问题复测。',
            ], '开始诊断'],
            'geoRecords' => ['查看诊断记录与复测', '诊断报告|诊断记录|复测|诊断结果|诊断历史', [
                '在「诊断记录」按品牌、关键词或状态筛选。',
                '打开已完成的报告，查看提及、引用和具体回答。',
                '需要比较变化时点「复测」，核对平台与原问题，再确认费用。',
            ], '看诊断记录'],
            'article' => ['用 AI 写宣传稿', 'AI宣传稿|宣传稿|写稿|拓展标题|生成稿件|扩写标题|撰写文章', [
                '在「批量写稿」选择品牌，填入主题并拓展标题。',
                '勾选合适的标题，设置文章风格和数量，核对预估用量后生成稿件。',
                '到「写稿任务」跟进进度，完成后在「稿件管理」预览、编辑和选稿。',
            ], '打开批量写稿'],
            'articles' => ['查看与修改稿件', '稿件管理|文章库|手动写稿|稿件预览|写稿任务', [
                '在「稿件管理」搜索标题或按组筛选，点预览核对全文。',
                '需要修改时进入编辑并保存。手头已有完整文章可以切到「手动写稿」。',
                '确认最终版本后再选择投稿媒体并核对价格。',
            ], '查看稿件'],
            'media' => ['选择媒体并投稿', '媒体发稿|媒体投稿|投稿|发稿|网站媒体|自媒体|发文章|发新闻|投放媒体|投放稿件|媒体资源', [
                '在「媒体发稿」选择网站媒体或自媒体，筛选行业、地区和价格。',
                '查看媒体要求，选择准备好的稿件，核对媒体、正文和报价后提交。',
                '在「投稿记录」跟进审核结果，退稿时根据原因修改后重新提交。',
            ], '选择媒体'],
            'orders' => ['跟进投稿记录', '投稿记录|投稿进度|发稿记录|退稿|拒稿|投稿状态', [
                '进入「投稿记录」，按状态或关键词找到对应稿件。',
                '核对媒体和进度，已发布时查看结果链接，失败时查看原因后调整。',
            ], '看投稿记录'],
            'drama' => ['制作短剧带货视频', '短剧带货|短剧|一键成片|带货短片|图文转视频|商品视频|故事短片|做视频|角色库|商品库|分镜|故事模板|带货视频|剧本', [
                '进入「短剧带货」，选模板或从一键成片开始，确认商品、门店和角色资料。',
                '补充图片、卖点和剧情要求，核对角色、台词、分镜和画幅。',
                '查看模型与预计算力，确认后生成。在生成任务中检查各片段，再检查最终成片。',
            ], '去做短剧'],
            'dramaRecords' => ['查找短剧生成任务', '短剧记录|短剧生成任务|短剧进度|短剧失败', [
                '打开短剧生成任务，找到对应项目，先看整条任务状态。',
                '展开查看失败镜头和原因，核对素材与费用后再决定是否重试。',
            ], '查看生成任务'],
            'avatar' => ['制作数字人口播', '数字人|口播|对口型|音色|克隆|形象库|让照片说话|形象说话|数字分身|虚拟主播|AI主播', [
                '在「数字人视频」选择形象，按需要选择文字或音频驱动。',
                '文字驱动时填入口播文案、选择音色并试听。音频驱动时选择对应录音。',
                '核对成片组、画面和预计费用，确认生成后到成片库查看结果。',
            ], '去做数字人视频'],
            'clip' => ['批量混剪视频', '批量混剪|智能剪辑|混剪|镜头组|批量剪辑', [
                '进入「智能剪辑」，准备至少两个镜头组，给每组放入视频片段。',
                '补齐标题、音乐和音色，检查每组素材及播放顺序。',
                '先看生成前检查，按实际参与的镜头组核对成片数和算力，再开始批量混剪。',
            ], '打开智能剪辑'],
            'editing' => ['使用 AI 视频剪辑', 'AI视频剪辑|视频剪辑|剪视频|剪辑视频|智能成片', [
                '选择剪辑模板和视频素材，检查顺序与画面比例。',
                '按需填写文案、选择声音与字幕，核对任务设置和用量后再提交。',
                '到任务记录查看状态，完成后在成片库核对视频。',
            ], '打开 AI 视频剪辑'],
            'remix' => ['复刻爆款视频', '爆款|复刻|参考视频|仿拍', [
                '在「爆款复刻」新建项目，提供有权使用的原片。',
                '分析后核对镜头和主体，替换自己的商品、人物与文案。',
                '对照原片检查分镜，核对生成设置和用量再提交。',
            ], '打开爆款复刻'],
            'materials' => ['上传并管理素材', '素材库|上传素材|上传视频|上传图片|素材夹|素材分组|上传文件|上传照片|上传音频|管理图片|素材', [
                '在「素材库」先选视频、图片或音频等类型。',
                '进入目标分组并上传文件，等待上传完成，核对缩略图和文件名。',
                '回到创作页面，从素材库选取相应素材。',
            ], '打开素材库'],
            'works' => ['查找和整理成片', '成片组|作品组|视频组|视频分组|成片库|作品库|下载视频|成片分组|成片|作品|分组', [
                '进入「成片库」，按作品类型、关键词或状态筛选。',
                '打开作品查看详情，生成成功后再预览或下载。',
                '要分开管理时新建分组，再将目标作品移入。也可以直接告诉我「创建成片组」和名称。',
            ], '打开成片库'],
            'copy' => ['保存营销文案', '文案库|文案组|添加文案|营销文案|文案', [
                '在「成片库」选择「文案」，选择目标组。',
                '点「新增文案」，填写标题和正文，检查后保存。',
                '也可以直接输入「保存文案：」并附上正文，我会先让你核对。',
            ], '打开文案库'],
            'topic' => ['添加营销话题', '话题库|话题组|话题|标签库', [
                '在「成片库」切到「话题」，选择目标分组。',
                '点「新增话题」，填写话题名称后保存。也可以让我直接添加，例如「添加话题：周末探店」。',
            ], '查看话题'],
            'publish' => ['给员工发布任务', '员工发稿|任务发布|发布任务|员工任务|派任务|员工|矩阵|批量发布|发抖音|发布计划', [
                '进入「任务发布」，筛选门店，检查员工与消息绑定状态。',
                '选择执行人后点批量发布入口，选择平台、成片组和时间。',
                '核对人员、素材余量与发送范围后确认。到「任务列表」跟进，任务送达和员工实际发布分别核对。',
            ], '查看员工与任务'],
            'operations' => ['给手机端派经营任务', '手机任务|手机经营任务|手机端派|经营台任务|经营任务|任务回执|员工回执|给店员派|派店员|待验收', [
                '告诉我门店或已开通经营台的员工全名、截止时间和具体要求。重名时请写明门店。',
                '核对品牌、接收人、验收要求和时间，再点确认创建任务。门店任务需店长分派，员工任务直接进入本人待办。',
                '可以在这里查询经营任务进度，或到手机经营台核对回执。这项操作不会代员工发布内容。',
            ], '查看经营任务'],
            'plans' => ['管理计划任务', '计划任务|定时任务|自动计划|自动执行|计划|定时|任务进度', [
                '在「计划任务」查看执行时间、状态和历史记录。',
                '配置任务时核对执行频率和有效期，预览下一次运行时间。',
                '暂停前检查待执行项；恢复前重新核对时间及后续业务消耗。',
            ], '查看计划任务'],
            'seed' => ['创建门店种草卡', '种草卡|到店打卡|扫码领券|码牌|碰一碰|NFC|抽奖|门店装修|门店主页|二维码', [
                '先在「品牌与门店」核对门店，进入「种草卡」选择对应门店。',
                '检查展示内容、引导方式和平台资料，预览顾客看到的页面。',
                '保存后用手机核对入口和实际展示的门店。',
            ], '打开种草卡'],
            'tools' => ['查找 AI 创作工具', 'AI工具|创作工具|生图|生成图片|工具箱|抠图', [
                '打开「AI创作工具」，按用途选择工具。',
                '根据页面提示选择素材、填写要求，检查尺寸和预计用量，再确认生成。',
            ], '查看工具'],
            'canvas' => ['使用无限画布', '画布|节点|连线', [
                '在「无限画布」打开项目，添加素材或创建节点。',
                '连接输入和目标节点，核对引用、模型与用量后再生成。',
            ], '打开画布'],
            'home' => ['使用工作台首页', '工作台|首页|主页|中控台|控制台', [
                '左上方显示剩余算力和近期趋势。点卡片上的箭头，可以查看用量明细。',
                '检查成片任务、GEO 推广和员工发布计划。点对应入口看明细，再按需处理。',
                '从常用工具打开创作功能，或在最新作品中查看已经生成的内容。',
            ], '打开工作台'],
            'dashboard' => ['查看营销工作总览', '概览|工作总览|数据看板|看板', [
                '在营销工作总览查看算力、推广、员工计划和成片指标。',
                '打开对应明细核对日期和数值。加载失败时刷新，注意上次成功更新时间。',
            ], '打开工作总览'],
            'billing' => ['查询算力与明细', '余额|算力|扣费|充值|账单|费用', [
                '先查看工作台显示的可用算力，在账户明细核对消耗记录。',
                '生成前确认预估用量。遇到结果待核对时，保留请求记录并查看结算状态。',
            ], '查看账单'],
        ];
    }

    private function phone(): array
    {
        return MobileGuides::items($this->actor->mobile);
    }
}
