# AI 审片工作台

在本机登录、选片、封存首答，再回原片核实。默认 **MOCK 演练** 不需要 OpenAI 账号、密钥或影片。安装依赖及构建完成后，演练只访问本机 Laravel。合成画面与模拟台词仅用于验证流程。

基于 [Laravel 官方 Vue 起步套件](https://github.com/laravel/vue-starter-kit/tree/2ef8fbdbaea42d5a297acf398f5b44b188833a2b)，保留 Laravel 13、Vue 3、Inertia、TypeScript、Vite 和 SQLite。登录使用 Laravel 会话与唯一的本地所有者，未引入注册、重设密码、第三方登录、远程字体或自动发布流程。

## Mac 首次运行

建议使用 PHP 8.5、Composer 2、Node 24 和 Chrome。确认 PHP 启用 PDO SQLite、mbstring、OpenSSL、cURL 和 XML。使用 Homebrew 时可运行 `brew install php@8.5 composer node@24`，确保终端中 `php -v` 与 `node -v` 指向上述版本。

在仓库根目录执行以下命令。仅首次创建本机环境时生成应用密钥，已有环境保留原值。

```sh
composer install
if [ ! -f .env ]; then
  cp .env.example .env
  php artisan key:generate
fi
test -e database/database.sqlite || touch database/database.sqlite
php artisan migrate
php artisan review:owner
npm ci
npm run build
php artisan serve --host=127.0.0.1 --port=8787
```

打开 [本地工作台](http://127.0.0.1:8787)。所有者命令交互询问邮箱与两次隐藏口令，口令至少 12 个字符、最多 72 字节。已有所有者时命令会退出。修改前端可另开终端执行 `npm run dev`，停止开发服务器后重新构建。应用仅接受 localhost、回环地址或 HTTPS。

## 第一遍演练

1. 点击「开始合成演练」。没有作品时会创建无标题演练与 V1。也可「新建作品」填写版本、原片时长与自己预登记的假设。播放器上的 MOCK 水印在画面外，模拟结果与 Live 分开保存、统计和导出。
2. 下方选择一轮并点击「开始本轮演练」。可只测单轮，重复会新增记录。正式播放锁定 1×、从头到尾一次。用 M 标记，停止、切换标签、卡顿或断开会中断实验。刷新后可在该轮历史里打开未封存记录，按中断封存。异常退出时末尾还未送达的事件可能丢失。
3. 封存后查看首答，选择原话查看素材候选点。P3 片中提醒与片后汇总分开。片尾评语没有默认候选。先记首答判断，再填人工复核、证据和建议。原片入点与出点以秒填写，按「保存复核」或「保存修正」。在左侧「原片回查」选择原片，按证据区间回放。
4. 前三轮封存后可对照各自最近一次首答。用版本旁的加号创建下一版，完成同一轮后人工配对镜头。两个版本各自填写证据区间，再分别选取原片并排回放。不得照抄旧时间。右上角可下载独立 HTML 或 Markdown。报告只包含已封存轮次，使用者应自行保护报告中的作者意见与转写。

| 轮次 | 素材 | 任务 |
| --- | --- | --- |
| 01 / 02 / 03 | A 原速 12 秒 / B 已慢放四倍 48 秒 / C 每张定格 2 秒共 24 秒 | 同一份 P1，独立盲评 |
| 04 | B | P2 上肢专项 |
| 05 | B | P3 实时提醒及片后汇总 |
| 06 | C | P4 仅使用本轮另填、明确确认的假设 |

本地影片在对应轮次通过「选择素材」载入。A/B/C 是已经处理好的独立静音素材，播放器不会再次慢放。刷新后「重新校对」检查时长，允许 50 ms 封装差异。选片前可启用 SHA-256，本机计算时会把文件读进内存。未启用摘要时，同一时长不保证是同一份影片。更换剪辑请新建版本。不能解码的文件需要更换。

预览用空格播放暂停、方向键微调 0.1 秒、M 标记，输入时快捷键停用。素材映射只适用于任务书指定的 48 fps、19–31 秒左闭右开预设。原速按 19+t，慢放按 19+t/4，定格按预设 12 帧表。其他素材取消映射，仅看素材时间。播放锚点优先使用 requestVideoFrameCallback 的 mediaTime，缺失时以定时采样降级。会话毫秒、素材微秒和人工确认的原片微秒互相独立。定位和短区间停止均为近似值。

## Live 开关与预算

**日常使用和测试保持关闭。** 将来由所有者决定是否实测。仅在后端本机环境配置 `OPENAI_API_KEY`，将 `FILM_REVIEW_LIVE_ENABLED` 改为 `true`，保留 `APP_DEBUG=false`，运行 `php artisan config:clear` 后重启。不要在聊天、前端、提交或终端参数中放入密钥。不要启用记录请求体的调试代理。关闭时恢复 `false`、清除本地凭据并重启。

- 模型白名单只有 `FILM_REVIEW_MODEL=gpt-live-1.2`。先选「色块诊断」，再选 Live。每轮都要主动点击「开始付费审片」并确认估价。缺能力、无 ICE 或连接失败时保留本地复核，不会自动重试或生成模拟答案。
- 经同源 Laravel 交换信令，连接固定为 `POST https://api.openai.com/v1/live/sessions`。Live 会将画布像素与本轮指令送到 OpenAI。片源静音，默认协商合成静音轨。不会捕获摄像头或桌面。只有片尾主动授权语音口令才会申请麦克风，使用后请关闭。远端声音单独播放，浏览器可能阻止自动播放。
- `FILM_REVIEW_BUDGET_USD=5` 是本地账户累计预算，`FILM_REVIEW_SESSION_SECONDS=180` 从协商开始计时。默认按全视频预留 0.21 美元，超时开始关闭。片尾等候最多 45 秒，关闭后再等最终用量最多 15 秒。关页或浏览器后台节流可能影响计时。
- 每分钟微美元配置 `FILM_REVIEW_VIDEO_MICRO=70000`、`FILM_REVIEW_AUDIO_MICRO=50000`、`FILM_REVIEW_STANDBY_MICRO=20000`。累计秒取最大值，服务关闭事件确认待机时长，视频时长取播放锚点估算，其余计入语音。三段互斥，每轮最后统一舍入。六轮画面 204 秒估计 0.238 美元，另有 360 秒语音则约 0.538 美元。收尾、平台费率及其他模型费用可能改变账单。浏览器上报不可信，本地预留无法保证平台费用上限。
- 停止键立即停送画面。未收到有效 `session.closed`、上游超时或状态不明时保留预留并阻止下一次付费建连。核对供应商平台，确认会话已经结束并取得实际金额后，运行 `php artisan review:reconcile 轮次ID`，按提示输入整数微美元。这个命令只更新本地账本，不会远程关停会话。

## 数据与清理

默认数据库在 `database/database.sqlite`，含口令哈希、会话、项目元数据、原始转写、复核与本地账本。另有 `storage/` 日志、缓存以及独立测试库。浏览器持有 File 与临时对象 URL，Laravel 不接收影片或本地路径。不要在标题、自由文本或假设里粘贴凭据与路径。定期保护或备份数据库及本地应用密钥。

按垃圾桶按钮确认后会级联删除该作品及版本、素材记录、轮次、事件和复核。未结会话会阻止删除。已用预算、已下载报告和本机原片各自保留。退出账号后关闭页面，服务终端按 Ctrl+C。无需 Redis、队列进程、FFmpeg 或其他媒体服务。

## 离线检查

```sh
php artisan test
npm test
npm run types:check
npm run build
npm run test:browser
```

Playwright 使用独立临时 SQLite 文件与随机测试口令，绑定 127.0.0.1 的 8797 端口。首次可用 `npx playwright install chromium` 安装浏览器，或用 `CHROMIUM_PATH` 指向现有 Chromium。默认用虚拟时钟缩短合成画面等待。用 `REAL_TIME=1 npm run test:browser` 实时播放。测试结束后可清理 `storage/framework/testing/browser-*.sqlite` 和 `test-results/`。后端使用内存库、Http::fake 和禁止意外外连的配置。浏览器测试强制关闭 Live，双端测试的信令与答复只在页内模拟。

详见 [验证记录和真机清单](docs/film-review/VERIFICATION.md)、[任务书](docs/film-review/CODEX_TASK.md) 与 [实验方案](docs/film-review/FILM_REVIEW_PLAN.md)。
