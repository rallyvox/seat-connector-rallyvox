**[English](README.md)**

# RallyVox Connector for SeAT

把 [RallyVox](https://rallyvox.app) 语音接进 SeAT 5 的 [SeAT Connector](https://github.com/zenobio93/seat-connector) 驱动。它不影响 SeAT 里的其他连接器驱动,可以先给一个小队开通,再逐步扩大范围。

- **一键免密进语音**:团员在 SeAT 里点一下就进语音,不用记密码,不用装客户端。
- **权限组与马甲**:把军团、联盟、头衔、小队或 SeAT 角色映射到 RallyVox 的横向权限组(可叠加)与马甲。
- **退团秒踢**:离开军团的成员按你选的方式降为游客、踢出或拉黑。
- **黑名单联动**:把敌对实体映射到「黑名单」集合,命中即拉黑,且不会被定时任务拉回来。
- **总监工具**:语音活跃度报表、频道点名(PAP,可导出 CSV)、同设备多号复核、作战集结通知。

## 当前状态:Beta

本插件处于 Beta 阶段。已经测试过的:对真实的 `eveseat/web 5.0.35` 与 `warlof/seat-connector 3.1.2` 依赖包跑 PHPUnit(含连接器自己的策略代码与队列任务、20% 移出熔断与失效频道 / 权限组映射自动过滤),以及对真实 RallyVox v0.7.0 与 v0.8.x 服务端的端到端联调(测试连接、集合、登录链接、批量策略同步、踢出与拉黑、点名与报表、128 字昵称与自填外号)。

还没有完整测试的:在正式运行的 SeAT 5 站点上安装(Docker 与裸机)、6 个插件页面在真实站点上的显示、Horizon 队列。遇到问题请[提交 Issue](https://github.com/rallyvox/seat-connector-rallyvox/issues),附上 SeAT 版本和 **Connector → Logs** 里的记录,我们会优先修复。

**招募早期试用者。** Beta 期间我们在找 2–3 个愿意试用的军团或社区,[开 Issue](https://github.com/rallyvox/seat-connector-rallyvox/issues) 联系即可:作者一对一协助安装与配置,你们遇到的问题优先修复。

## 前置要求

| | 版本 |
| --- | --- |
| SeAT | 5.x(`eveseat/web ^5.0`,PHP 8.2+) |
| SeAT Connector | `warlof/seat-connector ^3.0`(自动安装) |
| RallyVox | 0.7.0 及以上 |

不支持 SeAT 4。RallyVox 一侧:基础同步 0.5.4 起即可用,128 字昵称与自填外号需要 0.6.1 及以上,完整的外部接管保护(锁定外部身份与昵称、孤儿账号自动接回)需要 0.7.0 及以上。

## 一、在 RallyVox 创建外部接口令牌

以频道所有者或站长身份登录 RallyVox,打开 **社区设置 → 外部对接与推送 → 外部接口令牌**,创建一个勾选以下权限范围的令牌:

| 权限范围 | 用途 |
| --- | --- |
| `members:read` | 测试连接、集合、活跃度报表、频道点名 |
| `members:write` | 建号、更新、踢出、拉黑成员,签发登录链接 |
| `alerts:write` | 作战集结通知 |
| `audit:read` | 同设备多号页面(可选) |

令牌只显示一次。建议在 RallyVox 的 **EVE 集成** 里把权限来源设为 **外部系统接管**,让 SeAT 成为马甲的唯一来源。

## 二、安装

Beta 期间本插件还没上架 Packagist,`SEAT_PLUGINS=rallyvox/seat-connector-rallyvox` 和直接 `composer require rallyvox/seat-connector-rallyvox` 都找不到包,请按下面的方式从 GitHub 安装。完成实站测试并上架 Packagist 后,这里会第一时间恢复 `SEAT_PLUGINS` 一行安装。

### 裸机

以 SeAT 所属用户在 SeAT 目录下执行。第一条 `composer` 命令把本插件的 GitHub 仓库注册为包来源,第二条安装最新的 Beta 版:

```bash
php artisan down
composer config repositories.rallyvox vcs https://github.com/rallyvox/seat-connector-rallyvox
composer require rallyvox/seat-connector-rallyvox:^0.1@beta
php artisan vendor:publish --force --all
php artisan migrate
php artisan seat:cache:clear
php artisan config:cache
php artisan route:cache
php artisan up
```

### Docker

官方 SeAT Docker 镜像在容器启动时按包名安装 `SEAT_PLUGINS` 里列出的插件,只能拉取 Packagist 上已发布的包。Beta 期间可以:

- 以 `eveseat/seat` 为基础自建镜像,在构建时执行上面那两条 `composer` 命令。这条路我们还没实测,需要的话请[开 Issue](https://github.com/rallyvox/seat-connector-rallyvox/issues),作者协助你配置;
- 或者等上架 Packagist 后,在 `.env` 的 `SEAT_PLUGINS` 里加上 `rallyvox/seat-connector-rallyvox`(已有其他插件时用逗号分隔),再重启整套容器。

## 三、配置

1. **RallyVox → 配置**(仅 SeAT 管理员):填写社区地址与令牌,点 **保存并测试**。页面会回显社区名称、频道数、权限组数,以及令牌实际拥有的权限范围。
2. **Connector → Settings**:选择 `rallyvox` 驱动,点 **Update Sets**。
3. **Connector → Access Management**:把军团、联盟、头衔、小队、角色或单个用户映射到集合。
4. 团员打开 **Connector → Identities**,在 RallyVox 卡片上点 **Join Server**。

### 配置项

| 配置项 | 默认 | 含义 |
| --- | --- | --- |
| 社区地址 | – | RallyVox 社区的地址,如 `https://voice.example.com` |
| 外部接口令牌 | – | 加密保存在 SeAT 数据库里,保存后界面只显示前 12 位 |
| 昵称格式 | `[%corp_ticker%] %main_name%` | 还可用 `%corp_name%`、`%alliance_ticker%`、`%alliance_name%`、`%alias%`;最长 128 个字。典型写法 `【%corp_name%】%main_name%/%alias%`:模板里用了 `%alias%` 后,激活页会多出一个选填的外号输入框(最长 32 个字),成员自己填,保存后语音昵称立即更新;没填外号的人,外号连同前面的分隔符一起省略 |
| 同步小号 | 开 | 把该 SeAT 账号下的全部角色一并同步(主号在前,最多 20 个) |
| 失去权限时 | 踢出社区 | 已关联的成员不再命中任何集合时:降为游客、踢出社区,或踢出并拉黑 |
| 联动黑名单 | 关 | 多出一个 **黑名单** 集合,见下文 |
| 移出熔断 | 20% | 一轮策略同步里要失去权限的人超过已关联成员的这个比例(且多于 5 人)时,多半是 ESI 故障或准入规则被误删:这一轮不降级、不踢出、不拉黑任何人,并在 **Connector → Logs** 记一条错误;其余成员照常同步。只按已关联 SeAT 的成员计算。填 `0` 关闭 |

**Connector → Settings** 里的驱动卡片显示同样的字段,保存到同一处,但它只能渲染文本框和复选框。下拉选择、脱敏令牌和测试连接请用 **RallyVox → 配置**。

### 集合

| 集合 | 含义 |
| --- | --- |
| `group:<id>` | 横向权限组。命中的 **全部** 保留,一个人可以同时持有多个 |
| `role:member` | 普通成员 |
| `role:vip` | VIP |
| `role:ca:<频道>` | 顶级子频道的子频道管理员 |
| `role:ca2:<频道>` | 二级频道的二级子频道管理员 |
| `blacklist` | 开启「联动黑名单」后才有 |

同时命中多个 `role:*` 时取最高(`ca` > `ca2` > `vip` > `member`);只命中 `group:*` 的成员默认是普通成员。

每次同步前,驱动会对照当前频道核对 `role:ca:*` 与 `role:ca2:*`:频道已删除,或 `ca` 集合指向了二级频道(`ca2` 集合指向了顶级频道)时,这条集合按 `role:member` 计并记一条警告——成员保留准入,其余资料照常同步。`group:*` 集合同样对照当前权限组核对:已删除的组跳过(只命中这个组的人仍是普通成员)。请到 Access Management 改正或删掉这条规则,再点一次 **Update Sets**。

频道所有者与高阶管理受 RallyVox 保护:驱动只刷新他们的昵称、角色归属与权限组,不改马甲、不代登录、不移出。

### 黑名单

开启「联动黑名单」后重新点一次 **Update Sets**,把敌对的用户、角色、军团或联盟映射到 **黑名单** 集合。已关联的成员命中后,下一轮同步时被踢出并拉黑;还没进过语音的人在尝试进入时,名下每个角色都会被预先拉黑。RallyVox 拒绝再次同步已拉黑的角色,定时任务不会把人拉回来。

### 调度

SeAT Connector 每天执行一次 `seat-connector:sync:sets`,每小时执行一次 `seat-connector:apply:policies`。每轮策略同步把全部已关联成员按最多 100 人一批提交(小号多时每批会少一些),500 人大约 5 次请求,另加 1 次核对频道与权限组。军团、小队、角色的变动在 SeAT 得知后立即生效,不用等整点。

## 总监工具

持有以下任一 SeAT 权限的人能看到 **RallyVox** 菜单(在 **Settings → Access Management** 里授予):

| 权限 | 页面 |
| --- | --- |
| `rallyvox.reports` | **语音活跃度**:累计与近 7 天语音时长、是否活跃、等级、当前所在频道,可筛选「近 7 天未上语音」。**频道点名(PAP)**:此刻频道内成员的实时快照,可复制名单、导出 CSV |
| `rallyvox.audit` | **同设备多号**:用过同一台设备的语音账号分组,需要带 `audit:read` 的令牌 |
| `rallyvox.alerts` | **作战集结通知**:标题、备注、集合频道、开始时间、级别、通知对象,可同时推送到外部渠道 |

这些页面的数据都不保存在 SeAT 里。

## 逐步启用

SeAT Connector 按驱动分别管理:其他驱动的身份、集合和准入规则都不受本插件影响。推荐的低风险步骤:

1. **安装并连通。** 其他一切照旧。
2. **试点。** 把「失去权限时」设为 *降为游客*,只把一个小队或几位志愿者映射到 `role:member`,试用一周。
3. **扩大。** 映射全军团,为受限频道加上权限组,在 RallyVox 上带几次舰队并用点名功能。
4. **正式执行。** 公告日期,把「失去权限时」改为 *踢出社区*,需要的话开启「联动黑名单」。

任何阶段想回退:删掉 RallyVox 的准入规则,或在 **Connector → Settings** 选中 `rallyvox` 驱动点 **Reset Everybody**。在 *降为游客* 模式下不会删除任何账号,恢复规则即恢复权限。这两种做法都会一次收回所有人的权限,请先把「移出熔断」设为 `0`,否则整轮会被熔断拦下。

## 常见问题

| 现象 | 原因 |
| --- | --- |
| 提示令牌缺失、无效或已吊销 | 令牌被吊销或没有复制完整,重新创建一个 |
| 提示令牌没有所需的权限范围 | 按上表重新创建令牌;权限范围创建后不能修改 |
| 团员看到「没有命中任何 RallyVox 准入规则」 | Access Management 里没有规则命中他,或开了严格模式而他有角色的 ESI 授权已失效 |
| 团员看到「受保护」提示 | 他的语音账号是频道所有者或高阶管理,请直接登录 RallyVox |
| 新建的权限组或频道没有出现 | 点一次 **Update Sets** |
| 日志出现 *Removal guard: … would lose access in this run* | 一轮里失去全部集合的人太多。先查 ESI 与准入规则;确属有意调整,就调高或关闭「移出熔断」后点 **Sync. Users** |
| 日志出现 *Set role:ca:… no longer matches a RallyVox channel* | 这条规则对应的频道已删除或层级不符,改正或删掉规则后点 **Update Sets** |
| 日志出现 *Set group:… no longer matches a RallyVox access group* | 这个权限组已在 RallyVox 里删除,删掉规则后点 **Update Sets** |

驱动的运行记录在 **Connector → Logs**。

## 开发

```bash
composer install
vendor/bin/phpunit
```

测试用 Guzzle 的 Mock Handler 充当 HTTP Transport,并直接用 SeAT Connector 自己的策略代码驱动本驱动。

## 开源协议

GPL-2.0-or-later,见 [LICENSE](LICENSE)。
