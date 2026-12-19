# 审片工作台验证记录

## 环境与边界

从独立仓库 `e29denghy/ai-film-review` 的 `origin/main`（`847b6939d134634cf553c6ab6d82829cae133d66`）创建本地分支 `codex/film-review-m0-m2`。原任务书、方案与 JSON 夹具保持不变。使用 Linux、PHP 8.5.14、Composer 2.11.4、Laravel 13.48.0、Node 24.22.3、Vue 3.5.48、Vite 8.4.4 和 Chromium 156。开发环境的 PHP 与 Composer 放在仓库外，未写入系统路径。

默认 MOCK。所有浏览器用例只用本地应用及生成画面。服务端测试使用 Laravel HTTP 假响应与禁止意外外连的设置。未向 OpenAI 创建会话，未使用真实密钥，未申请摄像头或麦克风权限。没有提交影片、账号、运行库或导出物。

## 已执行

| 检查 | 观察结果 |
| --- | --- |
| `composer validate --strict`、`composer install`、`npm ci` | 锁文件可用，安装成功 |
| `php artisan migrate`、`php artisan migrate:status` | 新 SQLite 库完成 3 项迁移，再次执行无待迁移项 |
| `vendor/bin/pint --test` | 通过 |
| `php artisan test` | 16 项通过，209 个断言 |
| `npm test` | Vitest 24 项通过 |
| `npm run types:check`、`npm run build` | 类型检查、生产构建成功 |
| `CHROMIUM_PATH=/usr/bin/chromium npm run test:browser` | 3 项通过，1 项因无本地 ICE 候选跳过 |

### M0

- 无密钥登录，创建无标题演练，按 01–06 运行独立 Mock。初版六轮浏览器流程还用真实时钟跑过一次，素材合计 204 秒，含封存和两种下载，耗时约 3.5 分钟。最终回归使用 Playwright 虚拟时钟加速合成画面。
- 核对全部 16 个 JSON 帧例及负数、无映射、非整数与越界。A 4.6875 秒、B 18.75 秒、C 第 5 张指向源帧 1137。C 20 秒为 1374，24 秒无映射。费用夹具分别为 238000 与 538000 微美元，12 → 15 → 15 按 15 秒计。
- 在浏览器内存生成无声 WebM。选取后启用摘要校验，刷新重新选择，停止一轮再完整播放。检查请求中没有文件名、对象 URL 和影片的 Base64 前缀。后端拒绝上传及未声明字段。

### M1

- 验证登录、所有权、CSRF、模型与授权限制、无效 SDP、预算不足、重复请求、存在活动会话时拒绝第二轮。检查 201、401、429、503、连接失败、异常 201 响应、断线、未结算保留和人工核账。重复完成不会重复记账。并发覆盖采用同一所有者已有活动预留的场景，未做多进程压测。
- 验证视频方向、H.264 支持、字节与帧增长、指令确认关联、拒绝客户端委派、迟到事件、15 秒关闭超时和资源清理。实际浏览器执行无 ICE 分支，确认对信令端点的请求数为 0。
- 双端 H.264 回环尝试在等待信令时超时，两端收集到的 ICE 候选数均为 0。受管 Chromium 配有 `WebRtcIPHandling=disable_non_proxied_udp`。未改动环境策略。测试现先检查候选，可用时使用同页两个端点验证红蓝像素、片尾及关闭事件。本次没有证明真实出站视频、模型视觉识别、静音轨触发回答或供应商结算。

### M2

- 服务端检查三轮 P1 指令与哈希一致，P4 明确确认，拒绝客户端自带指令。输入与输出分开，保留空格、重复词和接收顺序。重复 ID 不会新增数据，越序、封存后追加与跨轮引用被拒绝。
- 浏览器验证 P3 实时提醒定位到相邻播放锚点，修正到 18.75 秒后显示源帧 1137。保存并修改原片区间为 [23.6875, 23.8) 秒，确认 HTML、Markdown 均含对应微秒值。其他轮次片尾引用没有默认时间。
- 验证三轮首答并排对照、第二版本相同轮次人工配对、390 像素窄屏无横向溢出。检查报告转义、路径及敏感文本过滤、越权下载和作品级联删除。双原片同步回放未用真实影片验收。

## 官方契约核对

公开文档站在本环境中返回 403，未直接核实最新页面。参照任务书，并对照 [OpenAI 官方 Node SDK 的 Live 资源定义](https://github.com/openai/openai-node/blob/14f7cab3fe334f86df42d1ff18e53a4b822efa5e/src/resources/live/live.ts) 核对 `/live/sessions`、视频协商、`session.instructions.append` 的 `content` 与可空 `delegation_id`、确认事件的 `client_event_id`、转写时间和累计用量。SDK 还支持数据通道事件白名单和可选的 `usage.paused_seconds`，应用使用这两项。费率取自任务书，未以平台账单核对。

## 真机验收清单（均未执行）

以下涉及真实用量的步骤只供将来由所有者明确授权后手动验收。开发、CI 和演练不自动执行。

- [ ] 在 Mac Chrome 的 localhost 或 HTTPS 页检查本地文件解码、重选与预览。再用 Safari 检查 WebRTC、Web Audio、Canvas、H.264、ICE 和帧回调缺失时的提示及降级。
- [ ] 先核对 [Live 创建接口](https://developers.openai.com/api/reference/resources/live/methods/create)、[WebRTC](https://developers.openai.com/api/docs/guides/voice-webrtc?api=live)、[会话事件](https://developers.openai.com/api/docs/guides/live-conversations) 与 [模型及费率](https://developers.openai.com/api/docs/models/gpt-live-1.2)，确认独立项目的模型权限、费率和平台消费限制。
- [ ] 仅在所有者确认费用后开启一次色块诊断。先记录 H.264 answer、就绪事件与出站字节和帧数增长是否通过。不要保存完整信令、网络候选或凭据。
- [ ] 独立核实模型是否按顺序说出移动的红色方块、蓝色圆形。记录人工判断，不能由出站统计推出模型看清。
- [ ] 检查片尾停画，确认事件能关联本轮指令，分别记录有没有实质总结、结束语和提前发言。静音无回答时，仅在本人授权后试固定语音口令，单列人工干预。
- [ ] 收到关闭原因和最终用量后检查本地估算、待机与语音时段和平台账单。未确认时检查预留未释放，避免重复点击。确认真实会话已结束后再人工核账。
- [ ] 诊断通过后另行确认授权，仅用允许离开本机的真实无声片试一轮。复核映射、标记与原片区间，核对两个版本的回放与导出。用完关闭 Live 并清除本机凭据。
