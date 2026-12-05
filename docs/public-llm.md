# 公开文本生成

`POST /api/llm/generate` 接收 JSON，无需登录或 API Key。

```json
{"prompt":"写一句欢迎语"}
```

成功返回 HTTP 200 和 `{"text":"欢迎光临！"}`。输入无效返回 400，服务端配置无效返回 503，ModelHub 推理失败返回 502。

Server 通过现有 ModelHub 聊天客户端直连 `/v1/chat/completions`，沿用 Server 已配置的 ModelHub 地址和服务端凭证。`MODEL` 可选，默认使用百炼的 `qwen3.8-flash`。

```ini
[MODEL_HUB]
BASE_URL = https://model-hub.example.com
API_KEY = your-model-hub-api-key
MODEL = qwen3.8-flash
```

客户端可发送 `Accept: application/x-ndjson` 接收增量文本。单次输入最多 24000 字节，输出最多 1024 token。聊天客户端发送 `enable_thinking: false`。
