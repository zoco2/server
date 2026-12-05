# 公开文本生成

`POST /api/llm/generate` 接收 JSON，无需登录或 API Key。

```json
{"prompt":"写一句欢迎语"}
```

成功返回 HTTP 200 和 `{"text":"欢迎光临！"}`。输入无效返回 400，服务端配置无效返回 503，ModelHub 推理失败返回 502。

公开门店的点评和图文使用同一个接口。可按门店地址传入 `tenant_id` 查询参数。租户域名由现有租户中间件识别。

```json
{"store_id":42,"feature":"review_dianping","previous_draft":"可选的上一稿"}
```

支持 `review_dianping`、`review_meituan`、`review_douyin`、`notes_xiaohongshu`、`notes_dianping`。Server 校验当前租户的营业门店已发布并启用了所选卡片，再按该平台口吻使用门店资料和卡片文案。门店或卡片不可用返回 404。普通 `prompt` 请求与门店文案请求分别提交。上一稿只用于避免重复，最多 6000 字节。

每次请求直接生成完整文案。资料较少时只写已有事实，篇幅相应缩短。

Server 通过现有 ModelHub 聊天客户端直连 `/v1/chat/completions`，沿用 Server 已配置的 ModelHub 地址和服务端凭证，并使用与文案和种草卡相同的百炼模型 `qwen3.8-flash`。

```ini
[MODEL_HUB]
BASE_URL = https://model-hub.example.com
API_KEY = your-model-hub-api-key
```

客户端可发送 `Accept: application/x-ndjson` 接收增量文本。单次输入最多 24000 字节，输出最多 1024 token。聊天客户端发送 `enable_thinking: false`。
