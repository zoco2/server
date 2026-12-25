# 视频剪辑接口

使用普通用户登录态。接口遵循 Server 的约定路由，无需短剧项目或分镜 ID。

## 提交剪辑

`POST /api/v1.video_edit/submit`

```json
{
  "videos": ["https://media.example.com/one.mp4", "https://media.example.com/two.mp4"],
  "subtitle_mode": "AI_ASR",
  "subtitle_y_percent": 82,
  "subtitle_font_size": 42,
  "subtitle_font": "SimSun",
  "reference_id": "minidrama:123",
  "aspect_ratio": "9:16"
}
```

- `videos` 必填，接收 1–20 个 IMS 能读取的公网 HTTPS 视频地址，按数组顺序拼接。可以使用带查询签名的地址。签名须在排队及合成期间有效。
- 需要截取时，可将该项写成 `{"url":"https://media.example.com/one.mp4","in":0,"out":12.5}`。起止时间单位为秒，省略 `in` 从头开始，省略 `out` 或传 `0` 保留到结尾。
- `subtitle_mode` 可省略。填 `AI_ASR` 时由阿里云 IMS 逐段识别视频原声，字幕直接压入成片。
- 选择 `AI_FONT_TEMPLATE` 时需传入 `subtitle_template_id`。单段原片直接套用模板时还需传入 `video_duration`（秒）。
- `subtitle_template_show_title` 为可选布尔值，仅对 AI 字体模板生效。所有 `canvas:` 来源的模板均关闭画面标题，其他来源可显式设为 `false` 关闭。成片名称和对白字幕保留。
- `GET /api/smart_edit.task/price` 返回 `supports_template_title_control: true` 表示剪辑服务支持此开关。发布时须同步更新负责提交模板的 Workerman 进程。
- 开启 AI_ASR 时可选填字幕样式。subtitle_y_percent 为距画面顶部的百分比（0–100），subtitle_font_size 为成片高度 1080 时的字号（12–120 整数，随高度缩放），subtitle_font 支持 AlibabaPuHuiTi、Microsoft YaHei、SimSun、KaiTi、Source Han Sans CN。
- `reference_id` 可选，接收 160 字以内的非空字符串，例如 `minidrama:123`。接口保存并原样返回该值，由调用方据此关联成片。
- `aspect_ratio` 可选，默认 `9:16`。可传 `9:16`、`16:9`、`1:1`、`4:3`、`3:4`。
- `title` 可选，最多 100 字。可用 `GET /api/smart_edit.task/price` 获取当前单价，提交时用可选的整数 `expected_unit_points` 确认费用。

请求成功后在 `data` 里返回任务 `id` 和 `reference_id`。提交时沿用智能剪辑成片单价预占，成片成功结算，失败释放。

## 查询结果

`GET /api/v1.video_edit/status?id=任务ID`

`data.status` 可能为 `pending`、`submitting`、`processing`、`success`、`failed`、`canceled`。成功后 `data.video_url` 返回成片地址，同时可读取 `data.reference_id`。私有 OSS 输出返回有有效期的签名地址，可重新查询。失败时查看 `error_code` 和 `error_message`。单价和实扣分别为 `unit_points` 和 `charged_points`。
