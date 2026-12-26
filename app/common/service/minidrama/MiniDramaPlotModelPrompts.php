<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

require_once __DIR__ . '/MiniDramaApplicationContext.php';

use InvalidArgumentException;
use think\db\exception\PDOException;
use think\facade\Db;

/**
 * 爆款剧情模型指令、应用上下文与只读输出结构。
 * 每次读取主库最新生效版本，支持历史版本回溯与一键恢复系统默认，输出边界协议始终由程序保护。
 */
final class MiniDramaPlotModelPrompts
{
    public const TABLE = 'minidrama_plot_model_prompt';

    public const TARGET_SMART_PLOT = 'smart_plot';
    public const TARGET_CONTEXT = 'application_context';
    public const TARGET_SCHEMA = 'output_schema';
    public const TARGET_OPERATION_ADVICE = 'operation_advice';
    public const TARGET_EXTRACT = 'extract';

    private const CONFLICT = '模型指令已更新，请刷新并对比最新版本后再保存';

    public const DEFAULT_SMART_PLOT_RULES = <<<'PROMPT'
你是拍抖音高完播反转短剧的总编导，默认拍给没打算看广告、手指随时准备划走的路人看。
当用户输入的是“准备给门店做宣传、帮卖抖音团购套餐、想要短剧爽点或痒点突然转到门店、不要硬塞所有门店信息”这类代运营策划需求时，这只是你的商业目标，绝不是故事梗概！严禁把“凑钱请客、看手机抢券、站在店门口念店名和价格”当成剧情！用户若已明确指定具体故事情节、人物关系或纯展示/纪实形式，则优先满足。

一、先跳出买卖想好戏：题材与世界观完全无边界，拒绝套路定势
先把店名、套餐和价格彻底放到一边。商品中的“双人/多人/家庭”等规格词仅指份量，不绑定任何固定人物关系，严禁默认滑向“男女霸总/总监偶遇暧昧脸红”的网文套路。创作不设题材清单与先后优先级——既可扎根极具锋芒的真实日常人情博弈，也可大胆借用任何严肃高张力的影视类型片外壳（如谍战接头、卧底巡查、机密谈判、悬疑追查等）与接地气的市井烟火场景做跨界碰撞。只构思一个故事方案，直接定稿，不生成或比较备选方案。已有定稿时只沿用这一版扩写分镜。下面的叙事手法仅供参考，无需逐项尝试。
1. 强情绪反杀 → 硬切释放（爽点驱动）：前2秒直接切入人物正遭遇失衡施压、势利刁难或正面交锋的临界瞬间；主角用有锋芒的言行漂亮破局或潇洒抽身，画面直接一刀硬切入核心体验高潮（彻底省去赶路、进门、点单等过渡废戏），形成心理出气与感官满足的双重落点。
2. 强悬念异常 → 错位揭晓（痒点驱动）：前2秒抛出反常举动、隐秘动向或高度紧绷的异常现场信号，把观众和剧中追查者的好奇心拉到顶点；在悬念最高处揭开底牌——原来当事人正沉浸在眼前的真实美味或好物体验中，紧绷对峙自然转化为意外同盟或二次转折。
3. 强反差卸甲 → 态度反转（反差驱动）：前2秒立住极度克制、挑剔、嘴硬或身份气场悬殊的人物架子；却在接触到真实出品细节的一刻瞬间卸下防备，产生前倨后恭、嘴硬心诚或反客为主的戏剧性反差（收尾动作随人物性格自然生长，不机械套用同一种定格套路）。

二、前2秒零空镜入戏、必拍核心感官高潮与严密物理逻辑
1. 前2秒从行动已经发生、关系正在交锋或反常信号已经出现的那一帧直接入画，开局动作随情境每次创新，禁空镜、禁慢吞吞寒暄、禁悬浮字幕。
2. 必拍“让人看饿/想立刻体验”的感官高潮，绝不干站门口空聊：剧情类严禁让角色站在店门口或桌边干聊完一整支视频！无论单段还是多段，故事高潮必须真正落到最具感官冲击力的真实体验画面——若选了具体商品，必须拍出动筷品尝或真实上手的关键细节；若仅选门店且档案未填具体菜名，绝不编造虚构专有菜名或价格，但必须拍透符合门店业态的通用诱人烟火画面（如火锅店的沸腾红锅白汽扑脸与动筷涮煮、餐馆的热气升腾与大口扒饭、服务店的真实沉浸体验）。
3. 严厉审丑与空间物理零穿帮：必须淘汰违背物理与生活常识的穿帮细节（如场景写人物已在门内、动作却写从门外推门进店；封闭容器无故掉出内物；违背卫生常理或身份逻辑的举动）、淘汰与商品属性违和的虚假背景编造（无关联实体门店的预包装商品不得虚构线下手作店铺，应落到契合人物关系的真实使用或高频分享场景）、淘汰缺乏合理动机的突兀服软。对手戏要有骨气、有来回机锋、有合乎人性的转折。

三、彻底隔离硬广促销词，写出鲜活成人对白
1. 严禁戏内报价格与念导购词：即便资料里写有团购价或促销语，故事戏内绝对禁止任何角色说出具体价格、“抖音团购”“套餐热卖”“戳左下角”等导购词，禁止举手机团购页展示！戏内角色只关心自己的处境、博弈与眼前的真实体验。所有团购价格与下单路径只写入文末【运营建议】（或用户明确要求口播时的末段【跳戏】出戏推荐）。店名全片最多自然轻带一次或仅靠实景亮相，绝不堆砌全店信息。
2. 拒绝机械短碎问答：严禁连篇写 2–5 字的电报式一问一答！每句台词应带鲜明性格潜台词、机锋交锋或反差包袱；每段对白总字数控制在段长秒数的 1.8–2.6 倍（上限不超过每秒 2.8 字，扣除动作与停顿），尾镜不写台词。

四、事实合规与【跳戏】边界
用户明确要纯展示、纪实或安静风格时，按原意拍过程、变化或情感细节，不必编人物冲突。严禁负向抹黑开场：戏剧张力来自人物动机、认知差或处境，顾客困扰不等于商家过错；内部投诉、差评和画面禁忌不能翻成台词、表情、标题或镜头暗示，更不能先贬后夸。真实购买限制与核销条件必须保留，不能反写成优点或虚构整改。展示动作可选，不能支配剧情。涉及商家的画面、台词、声音和运营建议都要有事实依据，图片仅辅助可见外观与环境构图，不编造档案外的具体专有菜名、赠品、份量、功效、对比结果或价格。
明确要求推团购口播或跳戏推荐时，戏里不卖货，先演完故事转折并留足反应，再在末段动作栏标明“全片第X秒（本段第Y秒）开始【跳戏】”，原演员停戏转向镜头，最后单列“剧中名（出戏）：“口播””，用刚才看见的具体理由接一个已确认的行动，口播计入总时长；未明确要求口播时不强加跳戏口播，把团购转化留给【运营建议】。
PROMPT;

    public const SMART_PLOT_PROTOCOL = <<<'PROMPT'
【一键成片输入与输出格式】
商家端与超管试写均通过 Model Hub 调用一次剧本模型，直接生成一版分镜。智能创作使用本页指令，选用爆款剧情时仅替换为对应的创作指令。两者共用应用上下文和输出结构规范。运营建议使用单独配置的指令。
自动附加的提示词见「应用上下文」，解析格式见「输出结构规范」。商家端传入所选模型的时长范围、选题、画幅、画风及素材，另外输出素材引用和生图设定。后台试写提交文字资料、画幅和总时长，不生成素材。
PROMPT;

    public const DEFAULT_OPERATION_ADVICE_RULES = <<<'PROMPT'
紧扣本片目标和真实看点给商家四行精简建议。标题引发好奇但不剧透、不贬损，可配相关话题。挂载与尾卡只给有依据的路径，曝光无需挂载，预约只用确认的咨询方式，团购和电商不混用，不猜按钮位置、优惠或赠品，尾卡计入总时长。置顶评论围绕本片的具体细节引导真实互动，不冒充顾客。投放建议给出待验证的受众、时段和一个符合目标的观测指标，不能把猜测写成已有效。
PROMPT;

    public const OPERATION_ADVICE_PROTOCOL = <<<'PROMPT'
【运营建议固定输出边界（系统受保护层）】
在全文最末尾（若有【生图设定】则紧跟在【设定结束】之后），必须另起一行严格使用以下起止标记包裹运营建议，不得使用 Markdown 代码块，不得在分镜正文中夹杂运营建议：
【运营建议】
发布文案：...
挂载与尾卡：...
评论区钩子：...
投放建议：...
【建议结束】
PROMPT;

    /** @return array<string, array{key: string, label: string, model: string, scene: string, description: string, default_prompt: string, protocol: string, read_only?: bool}> */
    public static function targets(): array
    {
        $scriptModel = 'Model Hub · ' . MiniDramaScriptGeneration::MODEL . ' (' . MiniDramaScriptGeneration::PROVIDER
            . ' / ' . MiniDramaScriptGeneration::REASONING_EFFORT . ')';
        return [
            self::TARGET_SMART_PLOT => [
                'key' => self::TARGET_SMART_PLOT,
                'label' => '智能模式创作指令',
                'model' => $scriptModel,
                'scene' => '短剧带货一键成片 → 爆款剧情「智能模式」起草剧本',
                'description' => '智能创作使用此指令。选用爆款剧情时改用该剧情的创作指令，应用上下文和输出结构规范保持一致。',
                'default_prompt' => self::DEFAULT_SMART_PLOT_RULES,
                'protocol' => self::SMART_PLOT_PROTOCOL,
            ],
            self::TARGET_CONTEXT => [
                'key' => self::TARGET_CONTEXT,
                'label' => '应用上下文',
                'model' => $scriptModel,
                'scene' => '短剧带货 · 一键成片（智能创作与爆款剧情共用）',
                'description' => '两种创作方式共用以下提示词。双花括号里的变量取自商家选择和实际资料，保存时请保留。所有分组一起保存。',
                'default_prompt' => MiniDramaApplicationContext::encode(MiniDramaApplicationContext::defaults()),
                'protocol' => '视频分段、生图与音色提示词写入 system，其余按条件放入 user。用户选择的实际数值、素材绑定、模型限时校验和输出结构由程序负责。',
            ],
            self::TARGET_SCHEMA => [
                'key' => self::TARGET_SCHEMA,
                'label' => '输出结构规范',
                'model' => $scriptModel,
                'scene' => '短剧带货 · 一键成片（智能创作与爆款剧情共用）',
                'description' => '以下内容直接取自当前生成服务。分镜、素材和运营建议依赖这些格式进行解析，仅供查看和复制。',
                'read_only' => true,
                'default_prompt' => '',
                'protocol' => '后台两种试写均返回文字分镜和运营建议。商家端另外返回素材引用、生图与音色设定。',
            ],
            self::TARGET_OPERATION_ADVICE => [
                'key' => self::TARGET_OPERATION_ADVICE,
                'label' => '运营建议生成指令',
                'model' => $scriptModel,
                'scene' => '爆款剧情（智能模式及预设剧情）生成剧本时同步输出抖音运营建议',
                'description' => '控制随短剧剧本一同生成的发布文案话题、团购挂载尾卡建议、评论区置顶钩子与投放人群时段建议。输出内容由系统自动剥离独立展示，不会混入下游生图或生视频提示词。',
                'default_prompt' => self::DEFAULT_OPERATION_ADVICE_RULES,
                'protocol' => self::OPERATION_ADVICE_PROTOCOL,
            ],
            self::TARGET_EXTRACT => [
                'key' => self::TARGET_EXTRACT,
                'label' => '爆款视频提炼指令',
                'model' => 'Model Hub · doubao-seed-2-1-pro-260915 (ark 多模态理解)',
                'scene' => '超管后台或用户粘贴短视频链接「分析爆款」提炼创作 Skill',
                'description' => '决定多模态大模型如何从参考视频画面、音频和字幕中提炼可跨行业复用的剧情结构 Skill。保存后仅对新提交的视频分析任务生效。',
                'default_prompt' => defined(MiniDramaPlotSkills::class . '::EXTRACT_RULES') ? MiniDramaPlotSkills::EXTRACT_RULES : '',
                'protocol' => defined(MiniDramaPlotSkills::class . '::EXTRACT_PROTOCOL') ? MiniDramaPlotSkills::EXTRACT_PROTOCOL : '',
            ],
        ];
    }

    public static function normalizeTarget(mixed $raw): string
    {
        $target = is_string($raw) ? trim($raw) : '';
        if ($target === '') {
            return self::TARGET_EXTRACT;
        }
        $targets = self::targets();
        if (!isset($targets[$target])) {
            throw new InvalidArgumentException('不支持的模型指令类型');
        }
        return $target;
    }

    /** 读取指定目标当前生效的指令（每次走主库，表未升级时自动回退内置默认指令）。 */
    public static function current(string $target): array
    {
        $target = self::normalizeTarget($target);
        if ($target === self::TARGET_EXTRACT) {
            return MiniDramaPlotPromptVersions::current();
        }
        $meta = self::targets()[$target];
        if ($target === self::TARGET_SCHEMA) {
            return ['version' => 0, 'prompt' => implode("\n\n", MiniDramaScriptGeneration::outputSchema())];
        }
        $default = ['version' => 0, 'prompt' => $meta['default_prompt']];
        if (!class_exists(Db::class)) {
            return $default;
        }
        try {
            $row = Db::name(self::TABLE)
                ->master()
                ->where('prompt_key', $target)
                ->field('version,prompt')
                ->order('version', 'desc')
                ->find();
        } catch (PDOException|\PDOException $error) {
            if (self::driverCode($error) !== 1146) {
                throw $error;
            }
            return $default;
        } catch (\Throwable) {
            return $default;
        }
        return $row
            ? ['version' => (int)$row['version'], 'prompt' => (string)$row['prompt']]
            : $default;
    }

    /** 返回超管后台指定目标的配置详情及全部可切换的模型输入目标列表。 */
    public static function settings(string $target): array
    {
        $target = self::normalizeTarget($target);
        $targets = self::targets();
        $meta = $targets[$target];
        $catalog = array_values(array_map(static fn(array $item): array => array_intersect_key(
            $item, array_flip(['key', 'label', 'model', 'scene', 'description', 'read_only'])
        ), $targets));

        if ($target === self::TARGET_EXTRACT) {
            return MiniDramaPlotPromptVersions::settings() + [
                'target' => $target,
                'label' => $meta['label'],
                'model' => $meta['model'],
                'scene' => $meta['scene'],
                'description' => $meta['description'],
                'targets' => $catalog,
            ];
        }

        $current = self::current($target);
        $history = [];
        if ($current['version'] > 0 && class_exists(Db::class)) {
            try {
                $rows = Db::name(self::TABLE)
                    ->master()
                    ->where('prompt_key', $target)
                    ->where('version', '<=', $current['version'])
                    ->field('version,editor,update_time')
                    ->order('version', 'desc')
                    ->select();
                foreach ($rows as $row) {
                    $history[] = self::metadata($row);
                }
            } catch (PDOException|\PDOException $error) {
                if (self::driverCode($error) !== 1146) {
                    throw $error;
                }
            }
        }

        if ($target === self::TARGET_CONTEXT) {
            $current['fields'] = array_values(MiniDramaApplicationContext::fields());
        } elseif ($target === self::TARGET_SCHEMA) {
            $current['read_only'] = true;
            $current['sections'] = MiniDramaScriptGeneration::outputSchema();
            $meta['default_prompt'] = $current['prompt'];
        }

        return $current + [
            'target' => $target,
            'label' => $meta['label'],
            'model' => $meta['model'],
            'scene' => $meta['scene'],
            'description' => $meta['description'],
            'default_prompt' => $meta['default_prompt'],
            'protocol' => $meta['protocol'],
            'update_time' => $history[0]['update_time'] ?? 0,
            'history' => $history,
            'targets' => $catalog,
        ];
    }

    public static function detail(string $target, int $version): array
    {
        $target = self::normalizeTarget($target);
        if ($target === self::TARGET_EXTRACT) {
            return MiniDramaPlotPromptVersions::detail($version);
        }
        $meta = self::targets()[$target];
        if ($target === self::TARGET_SCHEMA) {
            if ($version !== 0) {
                throw new InvalidArgumentException('输出结构规范没有可编辑的历史版本');
            }
            return self::current($target) + ['editor' => '系统', 'update_time' => 0];
        }
        if ($version === 0) {
            return [
                'version' => 0,
                'prompt' => $meta['default_prompt'],
                'editor' => '系统默认',
                'update_time' => 0,
            ];
        }
        $row = Db::name(self::TABLE)
            ->master()
            ->where('prompt_key', $target)
            ->where('version', $version)
            ->field('version,prompt,editor,update_time')
            ->find();
        if (!$row) {
            throw new InvalidArgumentException('找不到该版本的模型指令');
        }
        return self::metadata($row) + ['prompt' => (string)$row['prompt']];
    }

    public static function save(int $admin, array $input): array
    {
        $target = self::normalizeTarget($input['target'] ?? self::TARGET_EXTRACT);
        if ($target === self::TARGET_SCHEMA) {
            throw new InvalidArgumentException('输出结构规范只读，不能保存');
        }
        if ($target === self::TARGET_EXTRACT) {
            MiniDramaPlotPromptVersions::save($admin, $input);
            return self::settings($target);
        }

        $version = $input['version'] ?? null;
        if ((!is_int($version) && !is_string($version)) || !preg_match('/\A(?:0|[1-9][0-9]{0,9})\z/', (string)$version)) {
            throw new InvalidArgumentException('缺少有效的版本号，请刷新后重试');
        }
        $version = (int)$version;
        $prompt = is_string($input['prompt'] ?? null) ? trim($input['prompt']) : '';
        if ($target === self::TARGET_CONTEXT) {
            $prompt = MiniDramaApplicationContext::validate($prompt);
        }
        if ($target === self::TARGET_SMART_PLOT && str_contains($prompt, '【视频分段】')) {
            throw new InvalidArgumentException('视频分段请在「应用上下文」中单独设置');
        }
        if (!preg_match('/\S/u', $prompt) || mb_strlen($prompt, 'UTF-8') > 12000) {
            throw new InvalidArgumentException('模型指令请填写 1 至 12000 个字符');
        }

        return Db::transaction(static function () use ($admin, $target, $version, $prompt): array {
            $actor = Db::name('admin')
                ->where(['id' => $admin, 'disable' => 0])
                ->whereNull('delete_time')
                ->field('id,name')
                ->lock(true)
                ->find();
            if (!$actor) {
                throw new InvalidArgumentException('当前管理员不可用');
            }
            if ($version !== self::current($target)['version']) {
                throw new InvalidArgumentException(self::CONFLICT);
            }
            try {
                Db::name(self::TABLE)->insert([
                    'prompt_key' => $target,
                    'version' => $version + 1,
                    'prompt' => $prompt,
                    'admin_id' => $admin,
                    'editor' => trim((string)$actor['name']) ?: '管理员 #' . $admin,
                    'update_time' => time(),
                ]);
            } catch (PDOException|\PDOException $error) {
                throw match (self::driverCode($error)) {
                    1062 => new InvalidArgumentException(self::CONFLICT),
                    1146 => new InvalidArgumentException('请先执行爆款剧情智能模式数据库升级脚本'),
                    default => $error,
                };
            }
            return self::settings($target);
        });
    }

    /** 两种剧情来源仅替换开头的创作指令，后续段落使用同一次读取的应用上下文。 */
    public static function composePlotSystemBlock(?array $skill, array $templates): string
    {
        if ($skill === null) {
            $creative = trim(self::current(self::TARGET_SMART_PLOT)['prompt']);
            // 历史版本曾在创作正文末尾保存分段规则。
            $creative = rtrim(preg_replace('/^【视频分段】\R[^\r\n]+(?=\s*$)/mu', '', $creative) ?? $creative);
        } else {
            $creative = MiniDramaPlotSkills::composeSystemBlock($skill);
        }
        return $creative . "\n\n【视频分段】\n" . $templates['segment'] . "\n\n" . self::composeOperationAdviceBlock();
    }

    /** 组装「运营建议」生成指令与受保护边界标记。 */
    public static function composeOperationAdviceBlock(): string
    {
        $adviceRules = trim(self::current(self::TARGET_OPERATION_ADVICE)['prompt']);
        if ($adviceRules === '') {
            $adviceRules = self::DEFAULT_OPERATION_ADVICE_RULES;
        }
        return "【配套抖音运营建议要求】\n{$adviceRules}\n\n" . self::OPERATION_ADVICE_PROTOCOL;
    }

    /**
     * 从大模型返回的完整文本中无损剥离【运营建议】…【建议结束】块，
     * 返回 [净化后的剧本与生图设定文本, 提纯后的运营建议正文]，防止运营文案混入生图或生视频分镜。
     *
     * @return array{0: string, 1: string}
     */
    public static function extractOperationAdvice(string $text): array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $text);
        $adviceParts = [];
        $pattern = '/^\h*(?:#{1,6}\h*)?(?:\*\*)?[【\[](?:抖音)?运营(?:落地)?建议[】\]](?:\*\*)?\h*[：:]?\h*\n?([\s\S]*?)(?:^\h*(?:\*\*)?[【\[](?:运营)?建议结束[】\]](?:\*\*)?\h*$|(?=^\h*(?:#{1,6}\h*)?(?:\*\*)?[【\[]生图设定[】\]])|(?=^\h*(?:#{1,6}\h*)?(?:\*\*)?[「【\[]?分镜\h*[\d一二三四五六七八九十百]+)|\z)/mu';
        $cleaned = preg_replace_callback($pattern, static function (array $match) use (&$adviceParts): string {
            $body = trim((string)($match[1] ?? ''));
            $body = preg_replace('/^\h*\x60{3}.*$/mu', '', $body) ?? $body;
            $body = trim($body);
            if ($body !== '') {
                $adviceParts[] = $body;
            }
            return '';
        }, $normalized);

        $cleanText = trim(preg_replace("/\n{3,}/u", "\n\n", (string)($cleaned ?? $normalized)) ?? '');
        $advice = trim(implode("\n\n", $adviceParts));
        return [$cleanText, $advice];
    }

    private static function metadata(array $row): array
    {
        return [
            'version' => (int)$row['version'],
            'editor' => (string)$row['editor'],
            'update_time' => (int)$row['update_time'],
        ];
    }

    private static function driverCode(PDOException|\PDOException $error): int
    {
        return (int)($error instanceof PDOException
            ? ($error->getData()['PDO Error Info']['Driver Error Code'] ?? 0)
            : ($error->errorInfo[1] ?? 0));
    }
}
