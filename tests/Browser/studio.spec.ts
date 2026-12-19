import { test, expect } from '@playwright/test';
import { readFile } from 'node:fs/promises';

test('six independent mock runs, human review and two private downloads', async ({ page }) => {
    const issues: string[] = [];
    page.on('pageerror', (e) => issues.push(e.message));
    page.on('request', (r) => {
        if (!r.url().startsWith('http://127.0.0.1:8797/') && !r.url().startsWith('blob:'))
            issues.push('external request');
    });
    page.on('response', (r) => {
        if (r.status() >= 400 && r.status() !== 409) issues.push(r.status() + ' ' + r.url());
    });
    await page.goto('/login');
    await page.getByLabel('邮箱').fill('studio@example.test');
    await page.getByLabel('口令').fill(process.env.REVIEW_TEST_PASS!);
    await page.getByText('进入工作台').click();
    await page.getByText('开始合成演练').click();
    const start = page.getByText('开始本轮演练');
    await expect(start).toBeEnabled();
    const quick = !process.env.REAL_TIME;
    if (quick) await page.clock.install();
    for (const [i, seconds] of [12, 48, 24, 48, 48, 24].entries()) {
        await page.locator('.rounds button').nth(i).click();
        await expect(page.locator('.transcript')).toHaveCount(0);
        if (i === 5) {
            await page.getByPlaceholder('逐项写下假设', { exact: false }).fill('作者的问题');
            await page.getByText('确认仅向 P4 提供上述假设').click();
        }
        await start.click();
        await expect(page.getByRole('status')).toContainText('播放中');
        await expect(page.getByRole('slider')).toBeDisabled();
        await page.getByText('标记 M').click();
        if (quick) for (let j = 0; j < seconds; j++) await page.clock.fastForward(1000);
        await expect(page.getByText('首答已封存')).toBeVisible({
            timeout: (quick ? 12 : seconds + 10) * 1000,
        });
        await expect(page.locator('.transcript')).toContainText('MOCK');
        await expect(page.locator('aside')).toContainText('有效 · 已完成');
        if (i !== 4) await expect(page.locator('.transcript')).not.toContainText('实时');
        const quote = page.getByLabel('首答原话');
        await quote.selectOption({ index: 1 });
        const at = page.getByLabel('素材候选');
        if (i === 4) {
            expect(Number(await at.inputValue())).toBeGreaterThan(0);
            await at.fill('18.75');
            await expect(page.getByText(/候选源帧 1137/)).toBeVisible();
            await page.getByLabel('原片入点').fill('23.6875');
            await page.getByLabel('原片出点').fill('23.75');
            await page.getByLabel('首答判断').selectOption('主动指出');
            await page.getByLabel('复核意见').selectOption('保留风格');
            await page.getByLabel('画面证据').fill('已人工回查');
            await page.getByText('保存复核').click();
            await expect(page.getByText('保存修正')).toBeVisible();
            await page.getByLabel('原片出点').fill('23.8');
            await page.getByLabel('复核意见').selectOption('确认需改');
            await page.getByText('保存修正').click();
            await expect(page.locator('.finding')).toContainText('确认需改');
        } else await expect(at).toHaveValue('');
        if (i === 5) await expect(page.getByText('P4 · 作者的问题')).toBeVisible();
    }
    await page.getByText('对照三轮 P1 首答').click();
    await expect(page.locator('.answers article')).toHaveCount(3);
    for (const [fmt, name] of [
        ['html', 'HTML'],
        ['md', 'MD'],
    ]) {
        const download = page.waitForEvent('download');
        await page.getByRole('link', { name }).click();
        const result = await download;
        expect(result.suggestedFilename()).toMatch(new RegExp('\\.' + fmt + '$'));
        const body = await readFile(await result.path(), 'utf8');
        expect(body).toContain('MOCK');
        expect(body).toContain('独立有效样本 6');
        expect(body).toContain('已人工回查');
        expect(body).toContain('23687500, 23800000');
        expect(body).not.toContain('session_id');
    }
    await page.getByTitle('增加版本').click();
    await page.getByText('保存版本').click();
    await expect(page.locator('dialog')).not.toBeVisible();
    await page.getByText('载入合成演练').click();
    await expect(start).toBeEnabled();
    await page.locator('.rounds button').nth(4).click();
    await start.click();
    await expect(page.getByRole('status')).toContainText('播放中');
    if (quick) for (let j = 0; j < 48; j++) await page.clock.fastForward(1000);
    await expect(page.getByText('首答已封存')).toBeVisible({ timeout: 56000 });
    await page.getByLabel('按镜头手动配对').selectOption({ index: 1 });
    await page.getByLabel('配对镜头与动作').fill('同一镜头');
    await expect(page.locator('.comparison')).toContainText('已人工回查');
    await page.getByText('保存复核').click();
    await expect(page.locator('.finding')).toContainText('同一镜头');
    await page.setViewportSize({ width: 390, height: 844 });
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(390);
    expect(issues).toEqual([]);
});
test('local-only playback, re-selection and an interrupted run', async ({ page }) => {
    const sent: string[] = [];
    page.on('request', (r) => {
        if (r.method() === 'POST') sent.push(r.postData() ?? '');
    });
    await page.goto('/login');
    await page.getByLabel('邮箱').fill('studio@example.test');
    await page.getByLabel('口令').fill(process.env.REVIEW_TEST_PASS!);
    await page.getByText('进入工作台').click();
    await page.locator('main').getByRole('button', { name: '新建作品' }).click();
    await page.getByLabel('作品名').fill('本地试片');
    await page.getByText('原片为 48 fps').click();
    await page.getByText('保存版本').click();
    await page.getByText('本地 SHA-256 校验').click();
    // A changing, silent test movie exists in memory only.
    const bytes = await page.evaluate(async () => {
        const c = document.createElement('canvas'),
            ctx = c.getContext('2d')!;
        const stream = c.captureStream(20),
            recorder = new MediaRecorder(stream, { mimeType: 'video/webm' });
        const chunks: Blob[] = [];
        const done = new Promise<void>((resolve) => (recorder.onstop = () => resolve()));
        recorder.ondataavailable = (e) => chunks.push(e.data);
        recorder.start();
        for (let i = 0; i < 28; i++) {
            ctx.fillStyle = i < 14 ? 'red' : 'blue';
            ctx.fillRect(0, 0, 300, 150);
            ctx.fillStyle = 'white';
            ctx.fillRect(i * 10, 70, 12, 12);
            await new Promise((resolve) => setTimeout(resolve, 60));
        }
        recorder.stop();
        await done;
        stream.getTracks().forEach((t) => t.stop());
        return Array.from(new Uint8Array(await new Blob(chunks).arrayBuffer()));
    });
    const file = { name: 'never-send-this-name.webm', mimeType: 'video/webm', buffer: Buffer.from(bytes) };
    await page.getByLabel('选择素材').setInputFiles(file);
    await expect(page.getByText('300 × 150 · 静音')).toBeVisible({ timeout: 10000 });
    await page.reload();
    await expect(page.getByText('请重新选择本机素材')).toBeVisible();
    await page.getByLabel('重新校对').setInputFiles(file);
    await expect(page.getByText('300 × 150 · 静音')).toBeVisible();
    await page.getByText('开始本轮演练').click();
    await expect(page.getByRole('status')).toContainText('播放中');
    await page.getByRole('button', { name: '停止' }).click();
    await expect(page.locator('aside')).toContainText('技术无效 · 手动停止');
    // Interrupt only the final save. Retry must preserve the original result.
    await page.route('**/runs/*/finish', (route) => route.abort(), { times: 1 });
    await page.getByText('开始本轮演练').click();
    await page.getByRole('button', { name: '重试保存' }).click({ timeout: 10000 });
    await expect(page.locator('aside')).toContainText('有效 · 已完成');
    await expect(page.locator('header')).toContainText('自定义素材');
    // No SHA selected after reload: even identical metadata cannot silently
    // relink the earlier, sealed evidence to a replacement file.
    await page.getByLabel('本地 SHA-256 校验').uncheck();
    await page.getByLabel('更换素材').setInputFiles(file);
    await expect(page.getByText('开始本轮演练')).toBeEnabled();
    const firstSave = page.waitForResponse((r) => r.url().endsWith('/finish'));
    await page.getByText('开始本轮演练').click();
    const firstRun = (await (await firstSave).json()).run;
    await expect(page.getByText('首答已封存')).toBeVisible();
    const nextClip = page.waitForResponse(
        (r) => r.url().endsWith('/clips') && r.request().method() === 'POST',
    );
    await page.getByLabel('更换素材').setInputFiles({ ...file, name: 'replacement.webm' });
    expect((await (await nextClip).json()).id).not.toBe(firstRun.clip_id);
    await expect(page.getByText('首答已封存')).not.toBeVisible();
    await expect(page.getByText('开始本轮演练')).toBeEnabled();
    await page.getByLabel('本轮历史').selectOption(String(firstRun.id));
    await expect(page.getByText('请重新选择本机素材')).toBeVisible();
    expect(sent.join('')).not.toContain('replacement.webm');
    expect(sent.join('')).not.toContain(file.name);
    expect(sent.join('')).not.toContain('blob:');
    expect(sent.join('')).not.toContain(file.buffer.toString('base64').slice(0, 64));
});

test('stop while drafting prevents late startup', async ({ page }) => {
    await page.goto('/login');
    await page.getByLabel('邮箱').fill('studio@example.test');
    await page.getByLabel('口令').fill(process.env.REVIEW_TEST_PASS!);
    await page.getByText('进入工作台').click();
    await page.getByText('载入合成演练').click();
    const started: string[] = [];
    page.on('request', (request) => {
        if (/\/(start|connect)$/.test(request.url())) started.push(request.url());
    });
    let resume!: () => void;
    const ready = new Promise<void>((resolve) => {
        resume = resolve;
    });
    await page.route('**/clips/*/runs', async (route) => {
        await ready;
        await route.continue();
    });
    await page.getByText('开始本轮演练').click();
    await expect(page.getByRole('status')).toContainText('准备中');
    await page.getByRole('button', { name: '停止' }).click();
    const finish = page.waitForResponse((r) => r.url().endsWith('/finish'));
    resume();
    expect((await (await finish).json()).run.valid).toBe(false);
    await expect(page.getByText('开始本轮演练')).toBeEnabled();
    expect(started).toEqual([]);
});
