# 无限画布媒体迁移到 OSS

## 当前实现与上线顺序

本次只改 PC 无限画布的服务端。前端继续使用原有分片接口。

新对象默认继承 Bucket 的读权限。在公共读 Bucket 中，任何持有文件链接的人都可匿名读取。明确启用私有访问的存储配置仍使用私有对象。导入时读取 OSS 当前对象权限，已有索引保留原记录。存量对象权限需独立调整，部署代码不会批量更改对象或 Bucket 权限。

1. 先在目标库执行 `upgrade/20261222_infinite_canvas_asset.sql`，核对表前缀。原画布、旧分片都保留。新表只存可读索引，采用与本次 OSS 清单一致的结构。**暂存表 SQL 无需导入**。
2. 部署 `InfiniteCanvasController.php`、`InfiniteCanvasMedia.php` 和 `scripts/import-infinite-canvas-oss.php`。所有实例先保持新增 OSS 写入关闭。读请求按租户、用户、画布、素材查新表，使用 OSS 源站的 Range 读取，仍返回原有 Base64 分片。未迁移数据继续读旧表，已迁移素材读失败时尝试旧副本。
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
