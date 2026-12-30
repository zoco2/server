# 精准复刻后台任务

## 使用流程

新导入的原片超过 45 秒时，默认使用精准复刻。已有草稿保留原来的分段和参考设置。先反推全片分镜，再给人物和商品各选一次素材。检查全片设置后点击「一键生成全片」。浏览器准备并上传引用片段期间需要保持页面打开。核对逐段报价和合计费用，确认提交，看到已排队或后台处理中后即可离开。

新项目默认使用「分段生成音」，按生成片段的实际时长拼接，保留各段已有的声音。选「原片整轨」时，按原片切点校准画面并使用完整原声。选「全片静音」时，按原片时间轴对齐画面并去除声音。这些选项在拼接全片时生效。旧项目沿用已保存的选择。

勾选「全片字幕」后可打开「字幕设置」预览并调整字体、字号、位置、颜色和描边。合成时按完整音轨识别一次，使用确认报价时的样式。无声成片跳过字幕。仅更改字幕样式时，已确认的分段可以直接复用。

勾选或取消「参考本段原片」沿用同一份详细提示词。关闭视频参考时，已替换的主体使用用户选择的素材，其余主体优先使用可靠定位的原片截图。无法定位或参考图名额不足时，界面会提示该主体仅参考文字。

单段需要重做时，点击该段的「取消确认」或修改提示词，再点击「一键生成全片」。报价单会列明重新生成和复用的段落。合成失败或仅调整音轨时，保留全部选用状态并点击「拼接成片」。要让已生成的段落使用新的绑定素材，先在素材绑定面板点击「应用到全部段落」并核对变更。

## 长视频切点

新导入的长视频先在浏览器中每秒抽取 5 帧，比较画面差异、颜色分布和运动量，找出疑似切镜和长镜头内需要分段的位置。服务端通过 Model Hub 将原片和候选点交给 Seed 2.0 Lite，判断是否换镜、动作或语句是否结束，以及是否出现闪光、甩镜等干扰。语义判断由平台承担费用，不扣个人算力。

浏览器在候选转场附近逐帧比较画面，按原片实际帧时间校准切点。长镜头需要拆开时，优先选择动作停顿附近的平稳帧。模型不可用、未返回某个候选点或建议无效时，浏览器仍可按本地检测结果分镜。已有草稿保留原时间范围。

缩略图标记原片中的镜头起点，一个生成段可以包含多个镜头。反推提示词时使用已选定的时间范围。准备参考片段时浏览器才按生成段裁剪原片。

## 分镜反推和个人钱包

Seed 2.0 Lite 通过 Model Hub 的视频理解接口反推。每批最多 4 个镜头，覆盖的时间范围最多 45 秒。服务端为每个时间窗指定单独的必填字段，按原片起止毫秒匹配后再交给编辑器。旧格式的返回按唯一镜头编号匹配。重复编号、含原始定位指令的正文和空提示词均不能直接写入脚本。

如果 Seed 正常结束并返回了可解析的对象，但漏掉镜头或部分内容无效，服务端先保存有效镜头，再对每个缺失的时间窗单独请求一次。补镜仍使用整条原片，以保持主体编号一致。整批共用 180 秒请求预算。补镜的模型用量由平台承担，不切换到 LAS。整批通过校验后才发布脚本，避免只更新一部分提示词。

若仍缺镜，重新确认相同原片、时间窗和模型的请求时会复用已保存的镜头。旧版本已经失败且未保留有效提示词的批次需重新反推。遇到超时或网关受理状态不明时停止后续调用，先核对原请求。可在反推任务的 `result_summary.calls` 中按 `shot_ids` 和 `model_hub_request_id` 核对各次请求，`missing_ids` 为本批尚未完成的编号，`partial_items` 只保存通过校验的结果。用 `php tests/viral-remix-seed-prompt.php` 和 `php tests/viral-remix-seed-storyboard.php` 可离线验证。

**轻量版提示词（Seed 2.0 Lite）**每次反推扣 1 算力。整条原片按同一份分镜计划计一次，全部复用时不扣费。首次提交需要新反推的批次时，服务端同时预占用户和租户各 1 算力。该批脚本交付时结算，未交付则释放预占。已交付后即使中断或后续批次失败，继续同一计划及补镜均不再扣费。更改分镜计划后仍会复用已有结果，如需新增反推则重新报价。单独的语义切点判断、全片语义整理不扣个人算力。

长视频每次询价和提交均传相同的 `seed_batches`，外层按时间顺序列出所有批次，每批为与 `shots` 相同的毫秒区间数组。单批可省略。服务端校验批次顺序、范围和归属，按当前租户、账号、原片和完整计划判定是否已付费。`ready` 报价返回 `seed_wallet_version: 1`，只有首个需付费批次的 `reserved_fen` 为 1。按顺序提交时携带该批的 `quote_key` 和数字 `wallet_version: 1`。旧版免费页面需刷新后重新确认。缓存结果中的 `charged_fen` 是原任务结算值，复用不再扣款。

**高级版提示词（LAS Pro）**按实际用量计费。服务端按每批的实际分镜数 `segment_count` 向 Model Hub 询价。确认页只合计新批次的预占算力，已完成和正在处理的批次可复用，升级前的任务不追扣。每批提交前同时校验并预占用户和租户余额，余额不足会停止后续提交，之前已受理的批次继续执行。生成视频另行报价。

脚本首次完成时查询一次账单，后续由 Workerman 补查。`token_usage` 报价的 `estimated_tokens` 只用于估算。LAS 逆推通常只返回总量，按分项销售时须在 Model Hub 核对分项或实际账单。最终以账单 `charged_amount_nano` 为准，1 元折算 100 算力，按 0.01 算力四舍五入并多退少补，不重复加价。`usage.total_tokens` 记录在调用单的 `actual_units`，缺失时留空。明确未受理或最终账单已释放时退回预占。请求超时时仅用原幂等键查询回执，不重发付费请求。

## 部署

1. 用应用所在的 MySQL 实例执行 `upgrade/20261229_viral_remix_batch.sql`。默认表名为 `la_viral_remix_batch`，自定义表前缀的环境需同步替换。
2. Web 与常驻进程使用同一套数据库、运行环境、Model Hub 和智能剪辑设置。检查视频模型已配置销售价格、素材存储可读写、智能剪辑的阿里云 IMS 与 OSS 已开通。生产环境还需按 `config/mns.php` 配置 MNS 队列与消费者。
3. 后台机需允许 PHP 使用 `proc_open`，安装 FFmpeg 和 FFprobe，支持 H.264、AAC 编码。可通过进程环境变量 `MICRO_VIDEO_FFMPEG`、`MICRO_VIDEO_FFPROBE` 指定可执行文件的绝对路径。临时目录要能容纳原片、各段下载、转码中间文件和最终视频。
4. 同步部署支持 `GET /v1/video-prompts/by-key`、分镜数报价和 Token 账单的 Model Hub、服务端及新版个人钱包确认页。更新 `las-video-prompt-reverse-pro` 默认销售 SKU 的 Token 售价及上游成本。旧预占 SKU 沿用原核账流程。旧版页面提交 LAS 时会提示刷新并重新确认报价。
5. 在服务目录执行 `php think workerman start -d`。已有进程更新代码后使用 `php think workerman restart -d`，如由进程管理器托管则由管理器重启。通过 `php think workerman status` 检查 `viral-remix-batch`、`viral-remix-las-billing` 和 `mns-consumer`。生产环境的合成提交由 MNS 消费者处理。

语义判断复用 `ai_app_task` 和现有的 Seed 反推配置，无需新增表或启动额外进程。检查 Model Hub 的 Ark 渠道能否通过 `/v1/chat/completions` 调用 `doubao-seed-2-0-lite-260428`，并确认该渠道可访问服务端签名的原片 HTTPS 地址。服务端单次请求超时为 45 秒。

### 切点接口和排查

- `POST /api/viral_remix/remixCutReview` 需要登录。提交 `tenant_id`、`owner_id`、`file_id`、`duration_ms` 和 `candidates`。时长最多 360000 毫秒。每次提交 1 至 80 个候选点，每项包含原片内严格递增的整数毫秒 `time` 和类型 `kind`。疑似切镜用 `scene`，长镜头拆分用 `split`。服务端只读取当前用户已上传的原片。
- `status=done` 时读取 `decisions`。每项包含原候选点 `time`、建议位置 `suggested` 及判断 `kind`。建议位置限定在原切点前后 2000 毫秒内。四种判断分别为真实切镜 `scene`、自然停顿 `pause`、动作或语句连续 `continuous` 和疑似误切 `flash`。空数组或缺项时使用本地判断。
- 同一租户、用户和原片最多派单一次。并发查询可能返回 `status=pending`，改动候选列表仅复用匹配项。超时或响应无效时不会自动重发。排查时按 `action_code=remix_cut_review` 和原片 `business_id` 检查 `ai_app_task`，通过 `result_summary.model_hub_request_id` 关联上游回执。状态 `needs_review` 表示尚不能确认上游是否受理。
- 运行 `php -d extension=pdo_sqlite tests/viral-remix-subject.php`，通过本地 SQLite 和模拟网关检验接口权限、候选点校验、并发去重、降级及个人余额不变。

## Windows 本地联调

Windows 单个入口只支持一个 Worker。使用 `php think workerman start --remix-only` 启动专用进程，同时轮询复刻任务、轻量版超时预占和 LAS 账单。已提交的智能剪辑任务通过成片状态查询更新，查询由后台主动执行。

本机无 MNS 时，启动前设置进程环境变量 `REMIX_WORKER_INLINE=1`，同时保证 `[MNS]` 下的 `REMIX_INLINE=true`、当前环境队列 Endpoint 为空，Model Hub 地址为 `http://127.0.0.1:18090`。这些条件同时满足时，复刻合成任务由专用进程直接向 IMS 提交。仍需要有效的云服务配置，真实生成和合成都可能产生费用。

## 运行和排查

- 轻量版首个付费批次的 `request_summary.model_hub_call_id` 对应 `capability=remix_seed` 的调用单，`actual_units` 按计划计，模型 Token 另存于任务回执。未确认网关受理状态时退回本次预占并标记任务为 `needs_review`，核实前不重发。若同步请求进程意外退出，Workerman 会在预占超过 5 分钟后按同一规则释放。上线时同步更新并重启复刻 Worker。
- LAS 反推任务的 `request_summary.model_hub_call_id` 对应 `model_hub_call`。当状态为 `needs_review` 时，`receipt_missing` 表示暂未查到回执，后台仍会继续查询，长期未找到时需人工核对网关账户及受理记录。`billing_pending` 表示待核对最终账单。`settlement_failed` 表示本地结算未成功，应检查余额及账务日志，补足后后台会重试。核对时不要手动重发反推。
- 用 `php -d extension=pdo_sqlite tests/viral-remix-las-wallet.php` 离线验证轻量版整片单次扣费、失败退回与续批复用，以及高级版预占、退补、丢失回执、重试及重复结算保护。
- `POST /api/viral_remix/remixBatchQuote` 只校验材料并报价，报价有效期 30 分钟。未确认的报价到期清理。
- `remixBatchSubmit` 接收原计划、报价凭证和小写 UUID。只有提交成功的批次会进入后台。每批同时最多 3 笔视频生成。连续段先取前段成片尾帧并复核报价。价格上调时本段停止并保留其余结果。
- `remixBatchStatus` 使用原 `request_id` 查询。请求超时时先查询，未查到再用同一请求号和报价重试。Model Hub 受理状态未知时保留预占，等待原调用核对。明确失败后，重新报价可传已完成的 `task_id` 复用成功段。
- 排查时在 `runtime/log/workerman/workerman.log` 查看进程状态，在批次表按环境、租户、用户、请求号核对 `status`、`next_tick` 和 `update_time`。任务执行期间关闭网页不影响工作进程。分镜派单过程意外中断后，通常在 6 分钟认领期结束后继续，合成的认领期为 30 分钟。
- 本地离线验证可运行 `php -d extension=pdo_sqlite tests/viral-remix-batch.php`。若已加载 pdo_sqlite，可省去扩展参数。
- 安装 FFmpeg 和 FFprobe 后运行 `php -d extension=pdo_sqlite tests/viral-remix-batch-media.php`，检查实际尾帧提取、非整秒切点、整轨音频和无声回退。该测试使用本地生成的样片和模拟的云端服务。
