import {test,expect} from '@playwright/test'
import {readFile} from 'node:fs/promises'

test('six independent mock runs, human review and two private downloads',async({page})=>{
 const issues:string[]=[]
 page.on('pageerror',e=>issues.push(e.message))
 page.on('request',r=>{if(!r.url().startsWith('http://127.0.0.1:8796/')&&!r.url().startsWith('blob:'))issues.push('external request')})
 page.on('response',r=>{if(r.status()>=400&&r.status()!==409)issues.push(r.status()+' '+r.url())})
 await page.goto('/login')
 await page.getByLabel('邮箱').fill('studio@example.test')
 await page.getByLabel('口令').fill(process.env.REVIEW_TEST_PASS!)
 await page.getByText('进入工作台').click()
 await page.getByText('开始合成演练').click()
 const start=page.getByText('开始本轮演练')
 await expect(start).toBeEnabled()
 const quick=!process.env.REAL_TIME
 if(quick)await page.clock.install()
 for(const [i,seconds] of [12,48,24,48,48,24].entries()){
   await page.locator('.rounds button').nth(i).click()
   await expect(page.locator('.transcript')).toHaveCount(0)
   if(i===5){
     await page.getByPlaceholder('逐项写下假设',{exact:false}).fill('作者的问题')
     await page.getByText('确认仅向 P4 提供上述假设').click()
   }
   await start.click()
   await expect(page.getByRole('status')).toContainText('播放中')
   await expect(page.getByRole('slider')).toBeDisabled()
   await page.getByText('标记 M').click()
   if(quick)for(let j=0;j<seconds;j++)await page.clock.fastForward(1000)
   await expect(page.getByText('首答已封存')).toBeVisible({timeout:(quick?12:seconds+10)*1000})
   await expect(page.locator('.transcript')).toContainText('MOCK')
   await expect(page.locator('aside')).toContainText('有效 · complete')
   if(i!==4)await expect(page.locator('.transcript')).not.toContainText('实时')
 }
 for(const [fmt,name] of [['html','HTML'],['md','MD']]){
   const download=page.waitForEvent('download')
   await page.getByRole('link',{name}).click()
   const result=await download
   expect(result.suggestedFilename()).toMatch(new RegExp('\\.'+fmt+'$'))
   const body=await readFile(await result.path(),'utf8')
   expect(body).toContain('MOCK')
   expect(body).toContain('独立有效样本 6')
 }
 expect(issues).toEqual([])
})
