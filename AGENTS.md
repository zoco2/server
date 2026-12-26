# 美拓 AI 营销中台后端 · 架构与开发总规范

更新日期：2026-12-23。适用于后端服务、接口、模型网关接入与异步后台任务开发。

## 1. AI 模型接入规范（Model Hub 优先）

- **自研主链路（唯一推荐）**：本项目自研模型与计费网关为 **`Model Hub`**（见 `app/common/service/model_hub/`）。
  - 统一计费预占、幂等重放与实报结算：`ModelHubRuntimeService`、`ModelHubMediaSettlement`、`ModelHubCall`（`la_model_hub_call`）。
  - 对话与多模态理解：`ModelHubChatClient`。
  - 图像生成：`ModelHubImageClient`、`ModelHubCatalogService`。
  - 视频生成：`ModelHubVideoClient`、`ModelHubVideoService`。
  - 语音合成与角色试音：`ModelHubAudioClient`、`ModelHubAudioService`。
  - 异步媒体回调验签与分发：`ModelHubMediaWebhook`（`/api/v1.model_hub/notify`）。
- **历史遗留链路（逐步迁移退役）**：`aigc_*` 应用与算力超市（`power_market`、`app/common/service/power/Market*`、`app/apps/aigc_*`）属于早期接入的第三方应用历史遗留实现，后续将逐步向 `Model Hub` 迁移。
- **新需求硬性规则**：
  1. 凡新增需求、新业务模块或重构 AI 生成能力（文本/剧本、生图、生视频、配音/音频理解等），**必须优先使用自研 `Model Hub`**。
  2. 除非目标能力为尚未迁入 `Model Hub` 的纯工具型应用 API，否则**严禁在新需求中新增对第三方 `aigc_*` / 算力超市模型接口的依赖**。
  3. 改造存量模块从 `aigc_*` 迁移至 `Model Hub` 时，坚持**最小修改原则**，保留原接口语义与历史任务数据的向后兼容。

## 2. 后台异步任务规范（Workerman 常驻长进程优先）

- **自研常驻任务基座**：后台异步队列消费、定时状态对账与长耗时任务统一依托 **`Workerman` 常驻长进程**（`app/common/command/Workerman.php` + `app/common/service/mq/LightMqService.php`）。
  - 消息队列任务通过 `LightMqService` 投递继承 `app/common/job/Job` 的任务类，由 `Workerman` 常驻进程消费，严格执行开发与生产队列隔离（`LightMqService::assertQueue`）。
  - 周期性状态对账、结果转存与兜底轮询统一通过 `Workerman::registerTaskWorker()` 注册独立子进程定时器，具备数据库断线自动重连与异常退避。
- **禁止新增第三方临时任务依赖**：第三方 `aigc_*` 中基于 ThinkPHP 短命令或文件临时状态的任务机制仅用于存量兼容与临时测试，**所有新后台任务及 `Model Hub` 异步对账必须接入 `Workerman` 长进程体系**。
- **幂等与账务安全**：先在同一数据库事务内完成业务单/调用单落库与算力预占，事务提交后再向外部网关派单；查询与回调对账必须加行锁防并发重复结算或重复入库。
