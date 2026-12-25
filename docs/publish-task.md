# 任务发布接口

使用用户登录态。任务归属从登录态取租户 ID 和用户 ID。可以给自己或所属商家的员工安排服务号通知。

`POST /api/publish_task/create` 创建任务。每天定时推送的请求示例：

```json
{
  "content": "门店线上推广任务",
  "platforms": ["douyin", "xiaohongshu", "kuaishou"],
  "push_mode": "scheduled",
  "schedule_type": "daily",
  "push_time": "20:13"
}
```

- `content` 必填，最多 500 个字符。`platforms` 至少选择一个，分别对应抖音、小红书、快手。执行时通过服务号发送模板通知。
- `push_mode: immediate` 创建时即到期，仅执行一轮，无需填写定时字段。
- `push_mode: scheduled` 时，`push_time` 使用北京时间 `HH:mm`。`schedule_type: daily` 每天推送；`weekly` 还需 `weekday`（周一为 1，周日为 7）；`date_range` 还需 `start_date`、`end_date`（`YYYY-MM-DD`），含首尾最多 30 天，每天在指定时刻推送。
- 日期范围内没有未来执行时间时，任务直接返回 `ended`。消息迟到但仍在范围内，可执行当前轮次；已过结束日则跳过并结束。每次执行完成只安排下一次未来的轮次。
- 从员工列表发布时传入 `staff_ids`，它是包含 1 至 50 个正整数的数组。员工必须属于当前租户和商家，且已绑定服务号。去重后把员工 ID 存在同一条任务上。接口返回 `ids` 和 `count`，其中 `ids` 包含这条任务的 ID，`count` 是员工人数。省略 `staff_ids` 时通知当前用户，接口返回任务详情。

`GET /api/publish_task/lists?page_no=1&page_size=20` 查询当前用户创建的任务。任务详情包含 `status`（`scheduled`、`paused`、`ended`、`failed`）、`staff_ids`、`staff`、`next_run_at`、`last_run_at`（最近处理的计划时刻）、`last_run_status` 和 `last_error`。时间戳单位为秒。有后续轮次时继续排期。MNS 重试耗尽且没有后续轮次时，任务可以进入 `failed`。

`GET /api/publish_task/runs?task_id=1&page_no=1&page_size=20` 查询当前用户指定计划的执行记录，按执行记录 ID 倒序返回。每条记录包含 `tasksn`、`scheduled_at`、`status`、`create_time`、`update_time`、`staff` 和 `recipient_results`。`staff` 包含可查到的员工 ID、姓名和所属门店。发送结果以员工 ID 为键，键 `0` 表示计划创建人。

`POST /api/publish_task/pause` 和 `POST /api/publish_task/resume` 接收 `task_id`。暂停会跳过已入队但尚未开始的轮次，已开始的轮次处理完后再暂停。恢复时重新计算下一次时间，原周期已结束的计划变为 `ended`。

任务和执行记录分别存放在共用表 `publish_task` 和 `publish_task_run`，模型按 `tenant_id` 隔离数据。建表定义见 `upgrade/20261112_publish_task.sql`。

创建计划时保存首轮的 `next_run_at` 和 `tasksn`。生产环境启动 `php think workerman` 后，调度器查询到期计划，在事务内用 `lock(true)` 锁住对应计划行。已有相同 `tasksn` 的执行记录就跳过，否则创建 `pending` 记录并立即投递到 `mns.default_queue`。Job 消费时锁住同一行，同一用户的不同计划可以分别处理。

Job 开始处理时将记录改为 `running`，逐个发送并把每个人的结果写入 `recipient_results`。发送进度由独立连接提交，发送中断且无法确认结果时，该接收人标为 `unknown`，重试继续处理没有发送记录的人。本轮处理完记为 `completed`，超过结束日期记为 `skipped`，MNS 重试耗尽记为 `failed`。同时更新计划的 `next_run_at` 和 `tasksn`，没有下一轮时清空这两个字段。

任务通知复用员工列表「测试发送」的服务号模板。员工点击通知进入 `/page/publish-task/{token}`，链接使用租户二级域名。页面用 `GET /api/publish_task/detail?token=…` 读取任务内容、平台和可查询到的品牌名称。链接根据本轮执行编号和员工当前绑定校验。仅通知创建人时，消息不带员工任务链接。

## 员工领取成片

新员工任务通过 `work_group_ids` 保存成片组，可用键为 `video`（视频）、`finished_image`（图片）、`copy`（文案）、`topic`（发布话题）。组 ID 0 表示默认分组。`platform_materials` 为平台到素材类型数组的映射，例如 `{"douyin":["video","copy","topic"],"xiaohongshu":["finished_image"]}`。每个平台选择一种媒体。勾选文案或话题时，需配置对应成片组。员工领取时仅抽取该平台指定的类型，媒体组缺料时提示不足。文案和话题组选填，缺料时可继续发布媒体。

员工页面打开后只读取详情。点击发布平台时，页面发送 `POST /api/publish_task/assignMaterial`，请求包含员工通知的 `token` 和 `platform`。成功返回 `data.materials`。没有必需媒体时返回 `data.missing_groups`，列出类型和组名，供页面提示「可用素材不足」。

升级脚本为 `upgrade/20261125_publish_task_material_assignment.sql`。执行记录表继续管理通知。新增的 `publish_task_material_assignment` 表按租户、执行轮次、员工和平台唯一保存分配结果，四类作品以稳定标识记录。分配记录提交后计为使用一次，同平台重试读取已有记录。抖音签名接口 `POST /api/publish_task/douyinShare` 读取该平台已分配的作品，使用平台配置的抖音应用凭据签名并返回 `data.schema`。已分配的文案与标签分别填入 `title` 和 `hashtag_list`，图文投稿中的文字是否带入以抖音客户端的表现为准。

`POST /api/publish_task/materialUsage` 需要登录，接收 `type` 和当页作品的 `refs`，返回以作品标识为键的 `counts` 和 `limits`。使用次数来自分配明细，上限取作品当前分组的 `max_uses`，0 表示不限。达到上限的作品退出后续随机池。

## 快手网站应用发布

快手视频任务复用平台的快手应用配置。员工在任务页领取素材后授权快手账号，回到任务页核对账号、视频和文案，勾选确认同步后提交。快手受理后异步处理，最终状态可在快手作品列表查看。图片任务继续使用系统分享。

部署时执行 `upgrade/20261205_kuaishou_task_publish.sql` 并部署配套的 PC 任务页。快手网站应用需开通 `user_info` 和 `user_video_publish`。授权直接返回发起授权的租户域名下的 HTTPS `/page/publish-task/{token}`。该域名须获快手网站应用允许。原 `[KUAISHOU] OAUTH_CALLBACK_ORIGIN` 仅用于完成升级前已经发起、尚未过期的授权。多实例部署需要共用授权缓存。服务器需提供 FFmpeg 以从视频提取封面。

同一员工同一轮任务只允许一次已受理的提交。遇到快手未返回明确结果的情况，先到快手作品列表核对，避免重复发布。相关文档见 [网站应用授权](https://open.kuaishou.com/platformDocs/develop/web-app) 和 [创建视频](https://open.kuaishou.com/platformDocs/openAbility/contentManagement/createAVideo)。

## 公开门店投稿

装修配置 `storefront.publish_group_ids` 按入口保存素材组，支持 `video_douyin`、`video_xiaohongshu` 和 `video_kuaishou`。各入口选择视频或成品图片，可加选标题／文案组和话题标签组。组 ID 0 代表默认组。旧配置沿用 `video_group_ids`，未选组时使用默认视频组。

抖音与小红书通过 `POST /api/merchant.storeDesign/videoShare` 领取素材，并在 `data.materials` 中返回预览所用的媒体、文案和话题。签名过期时，提交同一个 `share_session` 可重新签名并沿用该份素材。多实例部署使用共用缓存。抖音按任务发布的规则填入标题和话题。小红书 SDK 接收媒体，文案和话题由顾客复制后在 App 内填写。

部署时执行 `upgrade/20261205_storefront_kuaishou_session.sql`，并部署配套 PC。门店沿用上述快手网站应用、权限和 FFmpeg。授权直接返回发起授权的租户域名下的 HTTPS `/pc/storefront/{store_id}?tenant_id={tenant_id}`。该域名须获快手网站应用允许。

快手视频沿用网页登录授权。用户核对已选视频、标题和话题并确认后，Server 提交同一份素材。发布会话与员工任务分开，绑定租户、门店、成片组和固定素材，快手受理后保留作品 ID 供同一会话重试查询。快手图片与任务页一致，使用系统分享或打开素材后在 App 内发布。

## 开发环境的 MNS

在 Server 本机的 `.env` 文件中，将现有 `[APP]` 段的 `ENV` 设为 `local`。使用 [.example.env](../.example.env) 中的 `[DEV_MNS]` 配置项，填写开发专用的队列名、HTTPS Endpoint 和仅授权该队列的凭据。不要提交或分发真实配置文件。

- 地址与两项凭据全部留空时，可以先填好队列名。Workerman 保留数据库任务和智能剪辑轮询，暂停 MNS 消费。开始填写连接信息后，配置缺项或队列名冲突会阻止启动。
- 本地收发与删除只能操作指定的开发队列。系统拒绝 `zoco`、已配置的生产队列和不匹配的 `--queue` 参数。开发环境不读取存储服务的密钥。
- 本地不调度历史发布计划。即使队列收到发布任务，消费端也会阻止发送员工微信通知。生成、剪辑等任务仍可能调用已配置的外部服务。
- 配置后运行 `php think mns:check development`。通过后重启本项目的 Workerman，使用 `php think workerman status` 确认进程状态。检查命令只核对配置和 SDK，不会操作云端队列。
- 生产环境使用 `[MNS]`，未声明环境时沿用生产配置。生产发布前执行 [MNS 检查](system-release-checklist.md#mns-preflight)。两种环境均无本地模拟队列，也不会在消息服务异常时切换到另一环境。
