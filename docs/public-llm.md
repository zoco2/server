# 公开文本生成

`POST /api/llm/generate` 接收 JSON，无需登录或 API Key。

```json
{"prompt":"写一句欢迎语"}
```

成功返回 HTTP 200 和 `{"text":"欢迎光临！"}`。输入无效返回 400，服务端配置无效返回 503，ModelHub 推理失败返回 502。

在 Server 的 `.env` 中设置 ModelHub 服务根地址、服务端调用密钥和已上架的模型名。

```ini
[MODEL_HUB]
BASE_URL = https://model-hub.example.com
API_KEY = your-model-hub-api-key
MODEL = your-public-model-name
```

Server 调用 ModelHub 的 `POST /v1/chat/completions`。单次输入最多 24000 字节，输出最多 1024 token。
