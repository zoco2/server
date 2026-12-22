# 无限画布媒体迁移到 OSS

## 本机验证直链

如果开发环境仍连接旧版 API，可按 PC 的 `.env.development.example` 设置 `PC_CANVAS_DEV_*` 并重启开发服务。使用 PHP CLI 和本地 server 源码，安装 Composer 依赖并启用 PDO SQLite、mbstring。清单须与目标环境的桶和域名对应，每行包含 `uri`、`acl`、`origin`、`cdn`。只有源站和 CDN 匿名 Range 检查均为 206 且 ACL 为 default 或 public-read 的记录会进入本地索引。

开发代理只处理回环地址的画布详情 GET。上游鉴权成功且缺少 `media_urls` 字段时，代理将该画布交给 `scripts/dev-infinite-canvas-detail.php`，在内存 SQLite 中运行详情控制器并只取回直链。响应头 `X-Canvas-Dev-Index: local-php` 表明本次使用了本机索引。保存仍走原接口。移除配置并重启即可关闭。该流程不导入线上索引，也不能验证线上索引是否完整。

## 当前实现与上线顺序

先部署服务端，再发布配套 PC 端。已有索引和公开对象的环境无需重复导入。画布项目文档仍由鉴权后的 `detail` 返回。响应中的 `board.media_urls` 按素材 ID 提供当前节点及历史版本的 HTTPS 直链，不签名，不写入画布文档。传 `include_media=0` 可跳过地址查询。

直链取自对应存储的 `domain` 和该画布的 OSS 对象路径。域名需支持匿名 GET、Range 和 PC 站点的跨域读取。已迁移的旧索引可能仍标记为私有，存储显式关闭私有访问时客户端会尝试直链。对象的实际读权限由 OSS 和 CDN 决定。验收时打开仅含公开素材的画布，确认浏览器从 CDN 直接读取文件，预览不请求 `mediaDetail`。缺少直链或直链读取失败时，PC 可按素材回退到原接口。

新对象默认继承 Bucket 的读权限。在公共读 Bucket 中，任何持有文件链接的人都可匿名读取。明确启用私有访问的存储配置仍使用私有对象。导入时读取 OSS 当前对象权限，已有索引保留原记录。存量对象权限需独立调整，部署代码不会批量更改对象或 Bucket 权限。

1. 先在目标库执行 `upgrade/20261222_infinite_canvas_asset.sql`，核对表前缀。原画布、旧分片都保留。新表只存可读索引，采用与本次 OSS 清单一致的结构。**暂存表 SQL 无需导入**。
2. 部署 `InfiniteCanvasController.php`、`InfiniteCanvasMedia.php` 和 `scripts/import-infinite-canvas-oss.php`。所有实例先保持新增 OSS 写入关闭。兼容接口 `mediaDetail` 按租户、用户、画布、素材查新表，使用 OSS 源站的 Range 读取，仍返回原有 Base64 分片。未迁移数据继续读旧表，已迁移素材读失败时尝试旧副本。
3. 将本次导出的 `verified.jsonl` 放到站点公开目录之外。校验清单文件的 SHA-256 与迁移结果中的 `SHA256SUMS.txt` 一致。在 server 目录执行下列命令。首次为只读，第二次在校验后逐条新增索引，不覆盖、不删除。每轮均会逐片比对线上库和 OSS，建议低峰在同地域执行。已有相同索引会跳过，失败项按行号报告，修复后可重跑。

```sh
php scripts/import-infinite-canvas-oss.php /private/verified.jsonl
php scripts/import-infinite-canvas-oss.php /private/verified.jsonl --apply
```

4. 核对 `inserted + existing` 等于清单记录数且 `failed = 0`。备份之后的新增、变更和缺片记录继续走原表。验收打开、历史版切换、下载、复制和保存。确认平台及使用独立存储的租户均已配置阿里云 OSS，具备读取 Bucket 地域、对象读写和查询对象 ACL 权限。
5. 在所有实例的 ThinkPHP `.env` 配置以下内容并让进程重新加载。单机可省略 `spool`，默认使用 `runtime_path('canvas-media')`。多实例须指向同一支持文件锁的私有共享目录。上传时原接口分片写入临时文件，收齐后合并上传至 OSS，校验成功再写索引。失败可重传。监控磁盘与超时，最后一片请求需要等待完整文件上传至 OSS。成功后清除临时文件，中断遗留的临时文件暂未自动回收。

```ini
[CANVAS]
oss_write = true
spool = /private/shared/canvas-media
```

回退时将 `oss_write` 设为 `false` 并重新加载，保留新表和兼容读取代码。已在旧表开始的上传继续用旧表完成。切换前等待新上传结束，避免中断中的素材需要从首片重传。此版本不包含旧分片清理或线上库自动切换。
