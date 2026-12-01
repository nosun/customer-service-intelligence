# Laravel SQLite → MySQL 迁移与回退

2026-11-27，Ubuntu 主实例 `/opt/customer-service-intelligence` 从 SQLite 迁往本机 MySQL 8.4。只涉及本项目 Laravel 数据库，不连接远程 SW/HLD 业务数据库；n8n 与 WeKnora 数据库保持各自部署。

## 运行配置

- MySQL：`127.0.0.1:3306`，库 `csi_intelligence`，专用用户 `csi_app`，权限限本项目数据库。
- 字符集 `utf8mb4`，排序规则 `utf8mb4_bin`，减少外部标识大小写被合并的风险。
- `.env` 保存运行凭据，不得输出、提交或写入文档。
- session、cache、queue 继续使用 database driver，随业务数据一起迁移。
- 隔离测试继续默认 SQLite `:memory:`。MySQL 测试必须使用独立数据库，不能对运行库运行 RefreshDatabase 或 migrate:fresh。

## 迁移方式与证据

先在独立 `csi_migration_stage` 重建结构并导入一致性 SQLite 快照，完成预演。随后暂停原先活动的 CSI timers、开启 Laravel maintenance mode、停止 CSI worker 与业务 oneshot，确认无 Artisan 写进程后制作最终 SQLite backup API 快照。

以 `ops/database/mysql-migration.php` 通过现有 Laravel migrations 建立 MySQL 结构；保留原主键、迁移历史、管理员、会话、队列及所有业务记录。MySQL JSON 使用语义校验：对象键排序、列表顺序及标量类型保留；double/decimal 按数值校验；其他字段逐值验证。每张表统计行数并生成 SHA-256 摘要，单独检查所有外键，恢复 SQLite 自增历史高水位。

私有证据目录：`/var/backups/csi-sqlite-to-mysql-20261127-185115`，仅管理员访问。包含切换前 `.env`、原备份脚本、运行单元状态、预演与最终 SQLite 快照、导入校验报告、MySQL 首次备份与恢复验收记录。包含客户数据与凭据，不得外发。首次 MySQL dump 已导入隔离库 `csi_restore_check`；90 张表结构与非易变业务表行数通过验收。`sessions`、`cache`、`cache_locks`、`admin_operation_log` 等在服务恢复后会自然变化，不以全库 checksum 作为恢复判定。

## MySQL 兼容修复

- JSON 默认值使用表达式，以支持 MySQL 8.4，同时兼容 SQLite。
- 显式缩短超出 MySQL 64 字符限制的索引与外键名称。
- 更换 benchmark 复合唯一索引前先增加外键所需普通索引。
- Gmail attachment ID 扩至 1024 字符；现有值最长 426 字符。
- ChatBot score 使用 double，避免将 SQLite 中原始高精度分数截断至 4 位小数。
- QA 同一问题仅一个 queued/running 的约束，MySQL 用 nullable generated column + unique index 实现；SQLite 保留 partial unique index。
- 持久化 JSON 对象比较忽略键顺序，同时严格保留列表顺序、标量类型、空值与缺失字段的区别；覆盖 QA guidance、Ticket Agent runtime 及 n8n execution plan。

## 日常备份

`csi-backup.timer` 调用 `/opt/customer-service-intelligence-ops/csi-backup.sh`：

- Laravel：`mysqldump --single-transaction --quick` → `laravel.mysql.sql.gz`；服务器 root socket 认证，不在命令行传密码。
- n8n：SQLite backup API → `n8n.sqlite`，执行 integrity_check。
- 应用文件及配置：`files.tar.gz`，按现有规则排除依赖、日志、缓存及运行期 SQLite 文件。
- 全部成功才写 `COMPLETE`，仍保留七天已完成备份。

迁移专项目录不参加七日轮换。恢复 MySQL 时，先停止写入，将 dump 导入独立空库验收，再切换应用连接；不要在服务运行时覆盖数据库。

## 回退

切换后的新写入只在 MySQL。**原 SQLite 快照只代表停机迁移时点**，不能直接回退后丢弃新增记录。

1. 停止 CSI timers，`runuser -u csi -- php artisan down --retry=60`，停止 worker 和其他 CSI 业务进程。
2. 先做 MySQL 一致性备份并保存服务状态。
3. 若确认自切换后无业务写入，可从专项目录恢复 `env.before`，恢复原 SQLite（或最终快照），确保所有者 `csi:www-data`、权限正确。
4. 如果已有新写入，先执行并验证 MySQL → SQLite 反向迁移或修复 MySQL；不能直接恢复旧 SQLite。
5. 恢复与当前数据库对应的备份脚本，清理配置缓存，重新加载 PHP-FPM，验证连接及后台页面。
6. 最后 `artisan up`，仅恢复原先活动的 worker/timers。原来停用的自动业务任务不启用。

不要删除 MySQL 库、旧 SQLite 或专项备份，直到明确完成验收与保留期决策。
